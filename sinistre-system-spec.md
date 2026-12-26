# DriveFlow — Sinistre (Accidents & Assurance) : spec complète

**Auteur** : coordination  
**Cible** : agent d'implémentation (Claude Code)  
**Branche** : `deployment-driveflow-20260507`  
**Produit** : DriveFlow (Laravel 11 / React / Flutter) — Malysia Car Pro, Maroc

Ce document est à la fois **spec métier** et **prompt d'implémentation**. Il part de ce qui existe déjà dans le code pour éviter la duplication, puis déroule, slice par slice, ce qu'il faut ajouter. L'agent doit suivre l'ordre des sections : chaque slice est commitable séparément et déployable sans casser la précédente.

Toutes les conventions **AGENTS.md** s'appliquent (UUIDs, French UI / English DB, `dd/MM/yyyy`, AuditLogger sur chaque écriture, permission middleware, pas de worktree, push + deploy block). À chaque commit, footer d'attribution obligatoire.

---

## 0. Ce qui existe déjà — ne pas refaire

| Brique | Fichier | État |
|---|---|---|
| Table | `vehicle_accidents` | OK, étendre (migrations additives) |
| Table | `accident_documents` | OK, étendre type enum |
| Table | `insurance_claims` | OK mais non rattachée aux paiements |
| Modèle | `VehicleAccident`, `AccidentDocument`, `InsuranceClaim` | OK |
| Service | `AccidentService::declare/transition/attachDocument` | Refactor léger (voir §6) |
| Contrôleur | `VehicleAccidentController` | Étendre |
| Routes | `routes/api.php` ~l.393-410 | Ajouter de nouvelles routes |
| Web | onglet *Accidents* dans `FleetVehicleDetailPage.tsx` | Déplacer vers un module dédié `modules/sinistres/` |
| Mobile | rien | À créer intégralement |
| Permissions | `accidents.view / manage / transition` | Étendre (voir §7) |

Ce qui manque (le vrai travail de cette spec) :
1. Polices d'assurance structurées
2. Rattachement financier franchise ↔ caution, indemnité ↔ paiement, recouvrement tiers
3. Workflow 6 états au lieu de 4, avec historique dateTimed
4. Audit : `AccidentService` ne passe pas par `AuditLogger` → correction obligatoire
5. Documents typés (photo, constat, PV, devis, facture réparateur, PV expertise)
6. Scheduled commands (délais assureur, expertise en retard)
7. Pages web dédiées (liste globale, détail, finance)
8. Flow mobile "déclarer sur le parking"
9. KPIs & export assureur

---

## 1. Workflow & états

Remplacer le workflow court actuel par **6 états linéaires** avec rollback autorisé à l'étape précédente uniquement (admin seulement).

```
declared → documented → quoted → under_repair → repaired → closed
                                                ↘
                                                 invoiced_insurer → closed
```

- `declared` : fiche créée, aucune pièce
- `documented` : au moins PV ou constat amiable attaché, photos ≥ 4
- `quoted` : devis réparateur uploadé, `estimated_damage_cost` saisi
- `under_repair` : véhicule chez le garage (bloque le véhicule en `REPAIR`)
- `repaired` : facture réparateur uploadée, `final_cost` saisi
- `invoiced_insurer` : état parallèle si `responsible_party ∈ {third_party, insurance}` et indemnité en attente
- `closed` : tous les flux financiers soldés (franchise retenue OU indemnité perçue OU les deux)

### Garde-fous métier à faire respecter par `AccidentService::transition()`
| Depuis → Vers | Condition |
|---|---|
| declared → documented | ≥ 1 document type `police_report` **ou** `amicable_report` ET ≥ 4 photos |
| documented → quoted | `estimated_damage_cost > 0` ET document type `repair_quote` |
| quoted → under_repair | véhicule bascule `status = REPAIR` automatiquement |
| under_repair → repaired | document type `repair_invoice` ET `final_cost > 0` |
| repaired → invoiced_insurer | `responsible_party` ≠ `client` ET `insurance_claim_number` renseigné |
| repaired → closed | `responsible_party = client` ET franchise retenue OU remboursée |
| invoiced_insurer → closed | indemnité enregistrée ET réconciliation OK (voir §5) |

### Historique
Nouvelle table `accident_history` (migration additive, UUID, pattern identique à `contract_history`) : colonnes `id`, `accident_id`, `from_status`, `to_status`, `at`, `actor_id`, `note`.

---

## 2. Data model — migrations (additives, idempotentes)

Toutes les migrations suivantes sont **additives** (ne cassent aucune ligne existante) et portent la date du jour.

### 2.1 `accident_history` (nouvelle table)
```php
Schema::create('accident_history', function (Blueprint $t) {
  $t->uuid('id')->primary();
  $t->foreignUuid('accident_id')->constrained('vehicle_accidents')->cascadeOnDelete();
  $t->string('from_status', 30);
  $t->string('to_status', 30);
  $t->timestamp('at');
  $t->foreignUuid('actor_id')->nullable()->constrained('users');
  $t->string('note', 500)->nullable();
  $t->index(['accident_id', 'at']);
});
```

### 2.2 Extensions `vehicle_accidents`
Ajouter (migration `alter`) :
- `third_party_name` string(200) nullable
- `third_party_cin` string(50) nullable
- `third_party_insurer` string(100) nullable
- `third_party_policy_number` string(100) nullable
- `third_party_license_plate` string(30) nullable
- `declared_to_insurer_at` timestamp nullable  — démarre le compteur 5 jours
- `expert_appointed_at` timestamp nullable
- `expert_report_received_at` timestamp nullable
- `insurer_decision` enum('pending','approved','rejected','partial') default 'pending'
- `deductible_withheld_mad` decimal(12,2) default 0 — franchise retenue au client
- `reimbursement_received_mad` decimal(12,2) default 0 — indemnité reçue
- `location_lat` decimal(9,6) nullable
- `location_lng` decimal(9,6) nullable

### 2.3 Extension `accident_documents.type` enum
Valeurs à supporter (string libre dans l'API, mais frontend n'affiche que la liste) :
`photo`, `amicable_report`, `police_report`, `expert_report`, `repair_quote`, `repair_invoice`, `insurer_decision`, `other`.

Ajouter `captured_at` timestamp nullable, `latitude`, `longitude` decimal pour les photos mobiles.

### 2.4 `vehicle_insurance_policies` (nouvelle table — brique qui manquait)
```php
Schema::create('vehicle_insurance_policies', function (Blueprint $t) {
  $t->uuid('id')->primary();
  $t->foreignUuid('vehicle_id')->constrained('vehicles')->cascadeOnDelete();
  $t->string('insurer_name', 150);
  $t->string('policy_number', 100);
  $t->date('start_date');
  $t->date('end_date');
  $t->decimal('contractual_deductible_mad', 12, 2)->default(0); // franchise contractuelle
  $t->json('coverages')->nullable(); // ['rc','bris_glace','dta','vol','vat']
  $t->decimal('annual_premium_mad', 12, 2)->nullable();
  $t->string('broker_name', 150)->nullable();
  $t->string('document_path', 500)->nullable();
  $t->softDeletes();
  $t->timestamps();
  $t->index(['vehicle_id', 'end_date']);
});
```

Backfill : pour chaque véhicule avec `insurance_expiry`, créer une ligne policy avec start = end − 1 an, insurer_name = 'À compléter'. Script dans `BackfillInsurancePoliciesCommand`.

### 2.5 `payments.accident_id` (nullable UUID) + `payments.payment_type` enum extension
Valeurs à ajouter à l'enum existant : `deductible_withholding` (franchise retenue), `insurer_reimbursement` (indemnité), `third_party_recovery` (recouvrement tiers).

### 2.6 `invoices.invoice_kind` string(30) default 'standard'
Nouvelles valeurs : `standard`, `recovery_third_party`, `recovery_client_deductible`.

---

## 3. Permissions

Ajouter au `RbacSeeder` + migration idempotente (template : `2026_10_13_140000_grant_payments_create_to_agent_commercial.php`) :

| Permission | Qui | Routes |
|---|---|---|
| `accidents.view` | AGENT_COMMERCIAL, GESTIONNAIRE_FLOTTE, DIRECTEUR, ADMIN, COMPTABLE | GET list/detail |
| `accidents.manage` | GESTIONNAIRE_FLOTTE, DIRECTEUR, ADMIN | POST/PUT/PATCH + docs |
| `accidents.transition` | GESTIONNAIRE_FLOTTE, DIRECTEUR, ADMIN | transition |
| `accidents.finance` | COMPTABLE, DIRECTEUR, ADMIN | **nouveau** — franchise / indemnité / recouvrement |
| `insurance_policies.view` | tous sauf AGENT_COMMERCIAL | GET |
| `insurance_policies.manage` | GESTIONNAIRE_FLOTTE, DIRECTEUR, ADMIN | POST/PUT/DELETE |

L'agent mobile sur le parking a besoin de `accidents.manage` : donner la permission au rôle `AGENT_COMMERCIAL` **uniquement en création** (voir §6.2).

---

## 4. API — endpoints

Toutes les routes sous `/v1/`, envelope `ApiResponse::success`.

### 4.1 Accidents
```
GET    /v1/accidents                            index global, filtres: status, severity, vehicle_id, customer_id, from, to
GET    /v1/accidents/{accident}                 detail avec history + documents + claim + payments
POST   /v1/vehicles/{vehicle}/accidents         create (existant, étendre payload)
PATCH  /v1/accidents/{accident}                 update champs non workflow
POST   /v1/accidents/{accident}/transition      {to_status, note?}
POST   /v1/accidents/{accident}/documents       multipart: type, file, captured_at?, lat?, lng?
DELETE /v1/accidents/{accident}/documents/{doc} admin seulement
POST   /v1/accidents/{accident}/photos          multipart bulk (10 max) — raccourci mobile
GET    /v1/accidents/{accident}/pdf             génère + stream la déclaration PDF (voir §10)
```

### 4.2 Finance sinistre
```
POST   /v1/accidents/{accident}/deductible-withholding
       body: { payment_id?: existing caution, amount_mad, note? }
       — retient tout ou partie d'une caution comme franchise
POST   /v1/accidents/{accident}/insurer-reimbursement
       body: { amount_mad, received_on, payment_method, reference? }
       — enregistre l'indemnité assureur (crée Payment payment_type=insurer_reimbursement)
POST   /v1/accidents/{accident}/third-party-invoice
       body: { tax_rate?, due_date? }
       — génère une facture type invoice_kind=recovery_third_party au nom du tiers
GET    /v1/accidents/{accident}/finance-summary
       — retourne { estimated, final, deductible_withheld, reimbursement_received, net_cost, open_balance }
```

### 4.3 Polices d'assurance
```
GET    /v1/vehicles/{vehicle}/insurance-policies
POST   /v1/vehicles/{vehicle}/insurance-policies
GET    /v1/insurance-policies/{policy}
PATCH  /v1/insurance-policies/{policy}
DELETE /v1/insurance-policies/{policy}
POST   /v1/insurance-policies/{policy}/document    upload scan police
```

### 4.4 Rapports
```
GET    /v1/reports/sinistres/monthly?month=YYYY-MM   — PDF ou CSV paramétrable (?format=)
GET    /v1/reports/sinistres/by-vehicle?from=&to=    — sinistralité par véhicule / modèle
GET    /v1/reports/sinistres/by-driver?from=&to=     — ⚠ données personnelles, perm `reports.sensitive`
```

---

## 5. Règles financières

### 5.1 Franchise retenue
Scénario : le client avait payé une caution ('caution' = `Payment.payment_type` existant). Après sinistre responsable client, on en retient tout ou partie.

Comportement :
1. Vérifier qu'il existe un Payment `payment_type=caution` actif sur `contract_id` du sinistre.
2. Créer un nouveau Payment `payment_type=deductible_withholding`, `amount_mad = montant retenu`, `accident_id = …`, `contract_id = …`, `status=completed`.
3. Décrémenter `caution` : stratégie = créer un `refund` partiel si retenue < caution initiale, OU marquer la caution `forfeited` si retenue = caution.
4. MAJ `vehicle_accidents.deductible_withheld_mad`.
5. `AuditLogger::financialAction('deductible_withholding', ...)`.

### 5.2 Indemnité assureur
1. Créer Payment `payment_type=insurer_reimbursement`, `accident_id = …`, `contract_id` null, `customer_id` null, `received_from = insurer_name` (champ libre), `status=completed`.
2. MAJ `vehicle_accidents.reimbursement_received_mad` cumulatif.
3. MAJ `insurance_claims.reimbursed_amount` cumulatif.
4. Si `reimbursement_received_mad + deductible_withheld_mad >= final_cost` → transition `invoiced_insurer → closed` **automatique**.
5. `AuditLogger::financialAction('insurer_reimbursement', ...)`.

### 5.3 Facture de recouvrement au tiers
Génère une Invoice :
- `invoice_kind = recovery_third_party`
- `customer_id = null`, `third_party_name/cin/insurer` copiés depuis `vehicle_accidents`
- lignes : réparation (du `final_cost`) + franchise contractuelle le cas échéant
- TVA : `invoicing.default_tva_pct` par défaut
- Due date : `issue_date + invoicing.default_net_days`
- PDF layout : variante du blade `pdf.invoice.blade.php` avec entête "Facture de recouvrement" et bloc tiers responsable.

### 5.4 Marge nette sinistre
Formule stockée dans `AccidentFinanceService::summary()` :
```
net_cost = final_cost − reimbursement_received_mad − deductible_withheld_mad − third_party_recovery_paid
```
Négatif = sur-encaissé (erreur ou bonus).

---

## 6. Services

### 6.1 `AccidentService` — refactor obligatoire
- Toutes les écritures passent par `AuditLogger` :
  - `created` sur declare()
  - `statusChanged` sur transition()
  - `record('document_uploaded')` sur attachDocument()
- Valider les transitions contre la matrice §1 ; message d'erreur FR.
- Écrire une ligne `accident_history` à chaque transition.
- Si `severity in {major, total_loss}` → tenter de créer un swap wizard pour la réservation active (voir §8.4), sinon warn log.

### 6.2 `AccidentCreationPolicy` (nouvelle)
Gate custom pour permettre `AGENT_COMMERCIAL` à **créer** mais pas à `transition` ni finance. Utilisé par `/v1/vehicles/{v}/accidents` POST. L'agent mobile (voir §9) utilise cette porte.

### 6.3 `AccidentFinanceService` (nouvelle)
Méthodes : `withholdDeductible()`, `recordInsurerReimbursement()`, `generateThirdPartyInvoice()`, `summary()`. Transactionnelles. AuditLogger::financialAction sur chaque.

### 6.4 `InsurancePolicyService` (nouvelle)
Méthodes : `createForVehicle()`, `update()`, `delete()` (soft), `activePolicyForDate()` — utilisé par `AccidentService::declare` pour auto-renseigner `insurer_name` et `contractual_deductible_mad`.

---

## 7. Configuration métier — nouvelles clés

Étendre `CompanySettingsController::defaults()` groupe `accidents` (nouveau) :

```
accidents.declaration_deadline_days      défaut 5    (délai légal Maroc)
accidents.expert_report_deadline_days    défaut 15   (alerte si pas de rapport)
accidents.auto_block_vehicle             défaut '1'  (basculer véhicule en REPAIR/MAINTENANCE)
accidents.auto_swap_on_major             défaut '1'  (créer swap wizard si major/total_loss)
accidents.require_photos_min             défaut '4'  (min photos pour transition documented)
accidents.deductible_applies_to_client   défaut '1'  (si client responsable, franchise appliquée)
accidents.recovery_invoice_prefix        défaut 'REC-'
accidents.recovery_invoice_padding       défaut '6'
```

Toutes doivent être consommées par `AccidentService` et `AccidentFinanceService` via `CompanyDefaults::get()`.

---

## 8. Scheduled commands (ajouts `routes/console.php`)

Pattern existant : `driveflow:check-*`.

```
driveflow:check-accident-deadlines  — hourly
  - Pour chaque accident où déclaré > today − 1j et pas de doc police/amicable → notifier
  - Pour chaque accident déclaré > deadline − declaration_deadline_days et declared_to_insurer_at null → alerte critique
  - Pour chaque accident `quoted/under_repair` > expert_report_deadline_days sans rapport expert → notifier directeur

driveflow:close-settled-accidents  — dailyAt('02:45')
  - Pour chaque accident en invoiced_insurer dont le solde net = 0 → transition closed (idempotent, via AccidentService)
```

Registrer dans `routes/console.php`.

---

## 9. Web ERP — nouveau module `frontend/modules/sinistres/`

Structure :
```
modules/sinistres/
  SinistresPage.tsx           liste globale, filtres, badges statut
  SinistreDetailPage.tsx      onglets: Résumé / Documents / Finance / Historique / Tiers
  SinistreCreationDrawer.tsx  depuis fiche véhicule OU réservation OU bouton liste
  SinistreFinancePanel.tsx    franchise retenue / indemnité reçue / recouvrement tiers
  SinistreTimeline.tsx        rendu de accident_history
  components/
    StatusBadge.tsx
    ThirdPartyForm.tsx
    PolicyPicker.tsx
```

### 9.1 Routes AppRoutes.tsx
```
/sinistres                    SinistresPage (perm accidents.view)
/sinistres/:id                SinistreDetailPage
/sinistres/new                SinistreCreationDrawer (modal + deep-link ?vehicle_id=&contract_id=)
```

### 9.2 Nav
Ajouter l'item dans la sidebar après **Flotte** : libellé "Sinistres", icône `shield-alert`.

### 9.3 Onglet véhicule (déjà existant)
Garder l'onglet *Accidents* dans `FleetVehicleDetailPage.tsx`, mais faire pointer le bouton "Déclarer" vers le drawer centralisé pour éviter la divergence UI.

### 9.4 Onglet réservation
Ajouter un onglet *Sinistre* sur la fiche réservation qui liste les accidents liés au `contract_id` courant. Ne s'affiche que si `accidents.length > 0`.

### 9.5 Dashboard
Nouveau widget *Sinistres en cours* : count par état, 3 derniers déclarés. Lecture seule.

### 9.6 Composants partagés
- Utiliser `DateField` (jamais `<input type=date>`) — règle AGENTS.md §5.6.
- Tous les montants en MAD, format `fr-MA`, 2 décimales, séparateur espace.

### 9.7 Shape DTO
`frontend/services/sinistresApi.ts` à créer, calqué sur `contractsApi.ts` : `list()`, `get(id)`, `create()`, `update()`, `transition()`, `uploadDocument()`, `uploadPhotos()`, `withholdDeductible()`, `recordReimbursement()`, `generateRecoveryInvoice()`, `financeSummary()`, `pdf()`.

---

## 10. PDFs

Trois nouveaux blades dans `backend/resources/views/pdf/` :

### 10.1 `pdf.sinistre_declaration.blade.php`
Équivalent de la déclaration de sinistre à envoyer à l'assureur. Inclut :
- Entête agence (depuis `CompanyDefaults` branding.*)
- Identité véhicule + police d'assurance active
- Identité conducteur + CIN + permis (depuis `ReservationDriver`)
- Identité tiers responsable
- Lieu, date, heure, description
- Pièces jointes listées (types & nombres)

### 10.2 `pdf.recovery_invoice.blade.php`
Variante de `pdf.invoice.blade.php` avec mention "FACTURE DE RECOUVREMENT — Sinistre #<numéro>".

### 10.3 `pdf.accident_summary.blade.php`
Récap financier + timeline, utile pour dossier interne.

Tous passent par `PdfService::render()` et créent un `GeneratedDocument` (`entity_type = VehicleAccident`).

---

## 11. Mobile (Flutter) — nouvelle feature `features/sinistres/`

Structure identique aux autres features (voir `features/reservations/`).

### 11.1 Écrans
- `SinistresListScreen` — mes sinistres récents, filtrable.
- `SinistreDetailScreen` — lecture seule.
- `DeclareSinistreScreen` — **l'écran clé**, wizard 4 étapes :
  1. Scan plaque OU choix véhicule + contrat actif
  2. Infos de base (date/heure préremplis maintenant, lieu geoloc, description, sévérité)
  3. Caméra : prise de 4 à 10 photos en séquence, upload en streaming au backend via `POST /v1/accidents/{id}/photos` (bulk)
  4. Tiers responsable (si applicable) : scan OCR du constat amiable OU saisie manuelle
  5. Soumission — l'accident existe en base avant que l'agent quitte le parking

### 11.2 Riverpod
`sinistreControllerProvider` (`StateNotifier`) qui pilote le wizard, `sinistresRepoProvider` pour l'API via Dio.

### 11.3 Nav
Onglet bottom bar supplémentaire "Sinistres" ou entrée dans le drawer selon la convention actuelle. Lire `mobile/lib/core/nav/` pour aligner.

### 11.4 Permissions
L'agent mobile voit uniquement les sinistres qu'il a déclarés ou ceux de ses propres contrats. Pas de vue globale.

---

## 12. Audit & conformité

- **Chaque écriture** par `AuditLogger::record / statusChanged / financialAction / legalAction`.
- `AccidentService::transition` → `statusChanged(legal: true)` quand la transition est vers `closed`.
- `AccidentFinanceService` → `financialAction` sur chaque méthode.
- Les routes finance sous `permission:accidents.finance`. Les routes transition sous `permission:accidents.transition`.
- `AuditTrailPresenter::translate()` : ajouter les traductions FR pour les 6 états et les nouveaux `payment_type`.

---

## 13. Notifications

Canaux `['in_app']` par défaut, `['in_app', 'whatsapp']` si `notifications.send_whatsapp_confirmation = 1`.

Catégories à créer :
- `accident.declared` — DIRECTEUR, GESTIONNAIRE_FLOTTE
- `accident.deadline_approaching` — idem, critical si < 2 jours
- `accident.expert_overdue` — idem
- `accident.reimbursement_received` — COMPTABLE, DIRECTEUR
- `accident.closed` — tous

Toutes passent par `NotificationService::notifyRoles()`.

---

## 14. Tests à écrire

Minimum (pytest / phpunit) :
- `AccidentServiceTest::it_rejects_transition_without_required_documents`
- `AccidentServiceTest::it_logs_history_on_transition`
- `AccidentFinanceServiceTest::it_withholds_deductible_and_decrements_caution`
- `AccidentFinanceServiceTest::it_auto_closes_when_reimbursement_covers_cost`
- `InsurancePolicyServiceTest::it_resolves_active_policy_for_accident_date`
- Feature test : `POST /v1/vehicles/{v}/accidents` crée un accident, déclenche notif, bloque le véhicule si major.
- Feature test : workflow complet declared → closed via API, avec docs + franchise + indemnité.

---

## 15. Slices d'implémentation — ordre strict

Chaque slice est un commit séparé, poussé, suivi d'un deploy block.

### Slice 1 — Plomberie DB + policies
- Migrations §2.1 à §2.6
- `BackfillInsurancePoliciesCommand` + schedule once-off
- Modèle `VehicleInsurancePolicy` + relation `Vehicle::activeInsurancePolicy()`
- Permissions §3 via migration idempotente + MAJ RbacSeeder
- Tests unitaires pour la policy backfill
- Deploy block : `php artisan migrate --force && php artisan driveflow:backfill-insurance-policies`

### Slice 2 — Service refactor + workflow 6 états + history + audit
- Réécrire `AccidentService::transition` avec matrice §1
- Table `accident_history`, écriture à chaque transition
- Passer **chaque** écriture via `AuditLogger`
- Étendre `VehicleAccidentController` : index global, finance-summary
- Scheduled command `driveflow:check-accident-deadlines`
- Tests PHPUnit §14

### Slice 3 — Finance
- `AccidentFinanceService` + ses 3 endpoints + l'auto-close
- Extension `payment_type` enum (migration string)
- Extension `invoices.invoice_kind` (migration + nouveau blade `recovery_invoice`)
- `PaymentController` : autoriser `payment_type ∈ {deductible_withholding, insurer_reimbursement, third_party_recovery}` seulement avec perm `accidents.finance`
- Audit financialAction sur chaque

### Slice 4 — Settings métier
- Ajouter le groupe `accidents` dans `CompanySettingsController::defaults()` et `allowedKeys()`
- Onglet *Sinistres* dans `ParametersPage.tsx` avec 8 champs §7
- `AccidentService` et `AccidentFinanceService` consomment ces clés via `CompanyDefaults::get()`

### Slice 5 — Web ERP module
- Module `frontend/modules/sinistres/` complet (§9)
- `sinistresApi.ts`
- Route `/sinistres` dans `AppRoutes.tsx` + entrée sidebar
- Widget dashboard
- Garder l'onglet véhicule mais faire pointer vers le drawer central
- Tests Playwright si le projet en a déjà (sinon les décliner)

### Slice 6 — PDFs
- 3 nouveaux blades §10
- Endpoint `GET /v1/accidents/{a}/pdf` qui route vers le bon template selon `?layout=`

### Slice 7 — Mobile
- Feature `features/sinistres/` (§11)
- Écran `DeclareSinistreScreen` priorisé (c'est le gros ROI)
- Ajout nav + Riverpod providers
- Rebuild web PWA : `flutter build web --release --base-href /mobile-web/` + rsync vers `/var/www/driveflow/public/mobile-web/`

### Slice 8 — Rapports + exports
- Endpoints §4.4
- Blade `sinistres_monthly.blade.php`
- Lien dans un nouveau menu "Exports" sous Admin

Chaque slice : commit + push + deploy block fourni à l'utilisateur. Rien ne doit casser l'état précédent.

---

## 16. Commit footer (rappel)

Chaque commit termine par :
```
Co-Authored-By: Claude Opus 4.7 <noreply@anthropic.com>
Claude-Session: <URL de la session en cours>
```

Jamais `--no-verify`. Jamais de worktree. Jamais de SSH dans les deploy blocks (l'utilisateur est déjà connecté). `php artisan` depuis `/var/www/driveflow/backend`, jamais depuis `/var/www/driveflow`.

---

# Prompt d'implémentation pour l'agent

> Tu reprends DriveFlow (Moroccan car-rental ERP, Laravel 11 + React + Flutter) sur la branche `deployment-driveflow-20260507`. Lis d'abord **AGENTS.md** à la racine. Un sinistre (accident / assurance) est aujourd'hui partiellement modélisé : tables `vehicle_accidents`, `accident_documents`, `insurance_claims`, service `AccidentService`, contrôleur `VehicleAccidentController`, un onglet dans `FleetVehicleDetailPage.tsx`. Il manque : polices d'assurance structurées, rattachement financier (franchise, indemnité, recouvrement tiers), workflow long, audit sur toutes les écritures, pages dédiées web, flow mobile de déclaration sur le parking.
>
> Ta mission est d'implémenter le système sinistre complet décrit dans **`/tmp/claude-0/-home-user-malysia-car/9fbfde40-ebd2-52f3-9ea0-def1802585da/scratchpad/specs/sinistre-system-spec.md`** en suivant **strictement l'ordre des 8 slices de la section 15**. Un slice = un commit = un push = un deploy block remis à l'utilisateur avant de passer au suivant.
>
> Contraintes qui ne changent pas, à répéter mentalement avant chaque écriture :
> - **UUIDs**, soft deletes quand pertinent, **AuditLogger** sur chaque write (créer → `created`, modifier → `updated`, statut → `statusChanged`, finance → `financialAction`, légal → `legalAction`)
> - **French UI, English DB enums** (ex. base enum `declared/documented/…`, UI affiche "Déclaré / Documenté / Devisé / En réparation / Réparé / Facturé assureur / Clôturé")
> - **Dates : `dd/MM/yyyy`** à l'écran, ISO sur le fil ; sur le web, **toujours `DateField`**, jamais `<input type="date">`
> - **Montants : MAD**, `fr-MA`, 2 décimales
> - **Permissions middleware** sur chaque route protégée ; `accidents.finance` est nouvelle et stricte (COMPTABLE, DIRECTEUR, ADMIN)
> - **Pas de worktree**, pas de `--no-verify`, pas de SSH dans les deploy blocks
> - **Push silencieux** après commit, puis fournir à l'utilisateur **le deploy block complet** (pas une référence à un message précédent)
> - **Footer obligatoire** sur chaque commit : `Co-Authored-By: Claude Opus 4.7 <noreply@anthropic.com>` + `Claude-Session: <url>`
>
> Pour chaque slice :
> 1. Lis les fichiers que tu vas modifier avant d'éditer, même si tu "sais" déjà ce qu'il y a dedans.
> 2. Fais le changement **additif** quand c'est possible : migrations qui n'écrasent rien, enums étendus, pas de rename.
> 3. Ajoute des tests unitaires / feature ciblés — au minimum ceux listés §14 pour le slice concerné.
> 4. Lance `php -l` sur les PHP touchés et `npx tsc --noEmit` sur le frontend ; corrige **tes propres** erreurs seulement (les erreurs pré-existantes ne sont pas ta responsabilité).
> 5. Commit + push + poste à l'utilisateur :
>    - Un résumé 3 lignes de ce qui est live
>    - Le **deploy block complet** entre triples backticks `bash`
>    - L'étape suivante (quel slice tu attaques après)
>
> Points chauds à ne pas rater :
> - L'`AccidentService` actuel **ne passe pas** par `AuditLogger` — c'est à corriger dans le Slice 2, pas plus tard.
> - Le bouton "Déclarer un accident" dans `FleetVehicleDetailPage.tsx` doit continuer à fonctionner mais ouvrir le drawer central ; pas de duplication de formulaire.
> - Le workflow 6 états est bloqué par des règles métier (§1) — chaque transition refusée doit retourner un message FR actionnable.
> - La table `payments` a déjà `payment_type` : étendre son enum sans rompre les valeurs existantes (`caution`, `paiement_location`, `solde`…). Même règle pour `invoices.invoice_kind`.
> - La police d'assurance est le fil conducteur : au moment où un accident est créé, résoudre la police active à cette date-là et copier `contractual_deductible_mad` sur le sinistre (snapshot) pour que les futures renégociations ne modifient pas l'historique.
> - Le mobile est l'endroit où un sinistre se crée en vrai (sur le parking). C'est l'écran qui change la vie de l'agence. Ne le compresse pas en fin de sprint.
>
> Si une règle métier n'est pas claire, pose une question à l'utilisateur **avant** de coder plutôt que de deviner. Si tu dois dévier de la spec, explique pourquoi dans le message de commit.
>
> Ordre non négociable : Slice 1 (DB + policies) → Slice 2 (service + workflow + audit) → Slice 3 (finance) → Slice 4 (settings) → Slice 5 (web) → Slice 6 (PDFs) → Slice 7 (mobile) → Slice 8 (rapports).
>
> Commence par lire AGENTS.md, puis `backend/app/Services/AccidentService.php`, `backend/app/Http/Controllers/Api/V1/VehicleAccidentController.php`, `backend/routes/api.php` (section accidents), `backend/app/Support/CompanyDefaults.php`, et `backend/app/Services/AuditLogger.php`. Puis commence le Slice 1.
