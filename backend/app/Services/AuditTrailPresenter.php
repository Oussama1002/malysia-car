<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Met le journal d'audit en français et en clair : une action lisible, qui l'a
 * faite, et ce qui a changé. Les colonnes brutes (action_type, before_data…)
 * ne veulent rien dire pour un agent.
 */
class AuditTrailPresenter
{
    private const ACTIONS = [
        'created' => 'Création',
        'updated' => 'Modification',
        'deleted' => 'Suppression',
        'status_changed' => 'Changement de statut',
        'pdf_generated' => 'PDF généré',
        'report_exported' => 'Rapport exporté',
        'login' => 'Connexion',
        'logout' => 'Déconnexion',
        'exported' => 'Export',
        'reader_document_uploaded' => 'Document téléversé',
        'payment_recorded' => 'Paiement enregistré',
        'vehicle_swapped' => 'Changement de véhicule',
        'contract_repriced_after_swap' => 'Montant du contrat recalculé (changement de véhicule)',
        'vehicle_swap_requested' => 'Changement de véhicule demandé',
        'vehicle_swap_approved' => 'Changement de véhicule validé',
        'vehicle_swap_approved_instant' => 'Changement de véhicule immédiat',
        'vehicle_swap_rejected' => 'Changement de véhicule refusé',
        'check_in' => 'Check-in effectué',
        'check_out' => 'Check-out effectué',
        'extension_applied' => 'Prolongation appliquée',
        'extension_requested' => 'Prolongation demandée',
        'accident_document_uploaded' => 'Document sinistre téléversé',
        'accident_document_deleted' => 'Document sinistre supprimé',
        'deductible_withholding' => 'Franchise retenue sur caution',
        'insurer_reimbursement' => 'Indemnité assureur encaissée',
        'recovery_invoice_generated' => 'Facture de recouvrement émise',
        'third_party_recovery' => 'Recouvrement tiers',
    ];

    /** Champs dont le nom technique n'évoque rien. */
    private const FIELDS = [
        'status' => 'Statut',
        'payment_status' => 'Statut de paiement',
        'amount' => 'Montant',
        'total_cost' => 'Coût total',
        'base_amount' => 'Montant',
        'start_date' => 'Date de début',
        'end_date' => 'Date de fin',
        'desired_start_at' => 'Début souhaité',
        'desired_end_at' => 'Fin souhaitée',
        'pickup_at' => 'Date de prise en charge',
        'return_at' => 'Date de restitution',
        'pickup_location' => 'Lieu de prise en charge',
        'return_location' => 'Lieu de restitution',
        'branch_id' => 'Agence',
        'vehicle_id' => 'Véhicule',
        'candidate_vehicle_ids' => 'Véhicules candidats',
        'customer_id' => 'Client',
        'driver_id' => 'Conducteur',
        'contract_id' => 'Contrat',
        'reservation_id' => 'Réservation',
        'estimated_price' => 'Prix estimé',
        'daily_rate' => 'Tarif journalier',
        'allowed_km_per_day' => 'Kilométrage autorisé / jour',
        'payment_method' => 'Moyen de paiement',
        'deposit_amount' => "Franchise d'assurance",
        'deposit_type' => 'Type de franchise',
        'promo_code' => 'Code promo',
        'discount_amount' => 'Remise',
        'extras' => 'Options',
        'notes' => 'Notes',
        'internal_notes' => 'Notes internes',
        'cancellation_reason' => 'Motif d\'annulation',
        'reference' => 'Référence',
        'source' => 'Origine',
        'channel' => 'Canal',
        'mileage_current' => 'Kilométrage',
        'mileage_out' => 'Kilométrage départ',
        'mileage_in' => 'Kilométrage retour',
        'fuel_level_out' => 'Niveau carburant départ',
        'fuel_level_in' => 'Niveau carburant retour',
        'registration_number' => 'Immatriculation',
        'insurance_expiry' => "Expiration de l'assurance",
        'tech_control_expiry' => 'Expiration visite technique',
        'vignette_expiry' => 'Expiration vignette',
    ];

    /** Le nom de la classe n'a rien à faire sous les yeux d'un agent. */
    private const ENTITIES = [
        'Reservation' => 'de la réservation',
        'Contract' => 'du contrat',
        'SubRentalContract' => 'de la sous-location',
        'SubRentalPayment' => 'du paiement fournisseur',
        'Vehicle' => 'du véhicule',
        'Customer' => 'du client',
        'Payment' => 'du paiement',
        'Invoice' => 'de la facture',
        'Expense' => 'de la dépense',
        'ContractDeposit' => "de la franchise d'assurance",
        'VehicleMaintenanceEvent' => "de l'entretien",
        'VehicleRepair' => 'de la réparation',
        'RentalExtension' => 'de la prolongation',
        'User' => "de l'utilisateur",
    ];

    /** Valeurs stockées en anglais qu'on ne montre jamais telles quelles. */
    private const VALUES = [
        'draft' => 'Brouillon', 'reserved' => 'Réservée', 'confirmed' => 'Confirmée',
        'pickup_scheduled' => 'Remise planifiée', 'handed_over' => 'Remise', 'active' => 'En cours',
        'extension_requested' => 'Prolongation demandée', 'return_scheduled' => 'Retour planifié',
        'returned' => 'Retournée', 'inspection_pending' => 'Inspection en attente',
        'damage_pending' => 'Dommage en attente', 'billing_pending' => 'Facturation en attente',
        'closed' => 'Clôturée', 'cancelled' => 'Annulée', 'completed' => 'Terminée',
        // Sinistres (spec §1)
        'documented' => 'Documenté', 'quoted' => 'Devisé',
        'under_repair' => 'En réparation', 'repaired' => 'Réparé',
        'invoiced_insurer' => 'Facturé assureur',
        'available' => 'Disponible', 'rented' => 'Loué', 'maintenance' => 'Maintenance',
        'in_repair' => 'Réparation', 'unavailable' => 'Indisponible', 'sold' => 'Vendu',
        'paid' => 'Payé', 'unpaid' => 'Impayé', 'partial' => 'Partiel',
        'pending' => 'En attente', 'approved' => 'Approuvé', 'rejected' => 'Rejeté',
        'signed' => 'Signé', 'terminated' => 'Résilié', 'new' => 'Nouveau',
    ];

    /**
     * @param  Collection<int, object>  $rows  lignes de audit_logs
     * @return array<int, array<string, mixed>>
     */
    public function present(Collection $rows): array
    {
        $userNames = $this->userNames($rows);

        return $rows->map(function ($row) use ($userNames) {
            $action = (string) ($row->action_type ?? $row->action ?? '');
            $before = $this->decode($row->before_data ?? null);
            $after = $this->decode($row->after_data ?? null);

            return [
                'id' => $row->id ?? null,
                'action' => $action,
                'label' => $this->label($action, (string) ($row->action_label ?? '')),
                'detail' => $this->detail($action, $before, $after),
                'changes' => $this->changes($before, $after),
                'userName' => $userNames[$row->user_id ?? ''] ?? null,
                'module' => $row->module_name ?? null,
                'ip' => $row->ip_address ?? null,
                'createdAt' => $row->created_at ?? null,
            ];
        })->all();
    }

    /**
     * Le libellé écrit dans la ligne date parfois d'avant la traduction
     * ("Statut reserved → confirmed", "Création Reservation") : on le remet en
     * français plutôt que de le montrer tel quel.
     */
    private function label(string $action, string $stored): string
    {
        if ($action === 'status_changed') {
            return self::ACTIONS['status_changed'];
        }

        if ($stored === '') {
            return self::ACTIONS[$action] ?? $this->humanize($action);
        }

        if (preg_match('/^(Création|Mise à jour|Suppression) ([A-Za-z]+)$/u', $stored, $m)) {
            $entity = self::ENTITIES[$m[2]] ?? null;

            return $entity ? $m[1].' '.$entity : (self::ACTIONS[$action] ?? $stored);
        }

        return $stored;
    }

    /** @return array<string, string> */
    private function userNames(Collection $rows): array
    {
        $ids = $rows->pluck('user_id')->filter()->unique()->all();
        if ($ids === []) {
            return [];
        }

        return User::query()
            ->whereIn('id', $ids)
            // Pas de liste de colonnes : `name` n'existe pas sur toutes les
            // bases (production stocke first_name/last_name) et la restreindre
            // faisait tomber toute la fiche en 500.
            ->get()
            ->mapWithKeys(fn (User $u) => [$u->id => $u->name ?: $u->email])
            ->all();
    }

    /** @return array<string, mixed>|null */
    private function decode(mixed $value): ?array
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? $decoded : null;
        }

        return null;
    }

    /** Une phrase, quand l'action en dit quelque chose. */
    private function detail(string $action, ?array $before, ?array $after): ?string
    {
        if ($action === 'status_changed') {
            $from = $this->value($before['status'] ?? $after['from_status'] ?? null);
            $to = $this->value($after['status'] ?? $after['to_status'] ?? null);
            if ($from && $to) {
                return $from.' → '.$to;
            }
            if ($to) {
                return 'Nouveau statut : '.$to;
            }
        }

        return null;
    }

    /**
     * Les champs réellement modifiés, nommés en français.
     *
     * @return array<int, array{field: string, from: ?string, to: ?string}>
     */
    private function changes(?array $before, ?array $after): array
    {
        if (! $after) {
            return [];
        }

        $changes = [];
        foreach ($after as $field => $newValue) {
            if (is_array($newValue) || $field === 'updated_at' || $field === 'created_at') {
                continue;
            }
            $oldValue = $before[$field] ?? null;
            if ((string) $oldValue === (string) $newValue) {
                continue;
            }
            $changes[] = [
                'field' => self::FIELDS[$field] ?? $this->humanize((string) $field),
                'from' => $this->value($oldValue),
                'to' => $this->value($newValue),
            ];
            if (count($changes) >= 8) {
                break;
            }
        }

        return $changes;
    }

    /** Traduit une valeur stockée ; rend la valeur d'origine si on ne la connaît pas. */
    public static function translate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_bool($value)) {
            return $value ? 'Oui' : 'Non';
        }
        $key = mb_strtolower((string) $value);

        return self::VALUES[$key] ?? (string) $value;
    }

    private function value(mixed $value): ?string
    {
        return self::translate($value);
    }

    private function humanize(string $value): string
    {
        return ucfirst(str_replace('_', ' ', $value));
    }
}
