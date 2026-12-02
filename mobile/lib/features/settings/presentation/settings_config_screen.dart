import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../data/settings_repo.dart';

/// Écran générique de configuration d'un groupe de company-settings.
/// Pour chaque groupe (clients, reservations, contracts, invoicing, payments,
/// notifications, branding), un schéma typé décrit les champs attendus et leur
/// libellé français. Les groupes sans schéma / non inscriptibles côté backend
/// (invoicing, payments, notifications, branding) ne s'enregistrent pas et
/// l'écran l'indique explicitement.
class SettingsConfigScreen extends ConsumerStatefulWidget {
  const SettingsConfigScreen({super.key, required this.group});
  final String group;

  @override
  ConsumerState<SettingsConfigScreen> createState() => _SettingsConfigScreenState();
}

class _SettingsConfigScreenState extends ConsumerState<SettingsConfigScreen> {
  final Map<String, TextEditingController> _text = {};
  final Map<String, bool> _bools = {};
  bool _loaded = false;
  bool _saving = false;
  String? _error;
  String? _info;

  @override
  void dispose() {
    for (final c in _text.values) c.dispose();
    super.dispose();
  }

  List<_Field> get _schema => _groupSchemas[widget.group] ?? const [];
  _GroupMeta get _meta => _groupMeta[widget.group] ?? const _GroupMeta(title: 'Paramètres', hint: '');
  bool get _writable => _writableGroups.contains(widget.group);

  void _hydrate(Map<String, String> values) {
    for (final f in _schema) {
      switch (f.type) {
        case _FieldType.boolean:
          final raw = (values[f.key] ?? '').toLowerCase();
          _bools[f.key] = raw == '1' || raw == 'true';
          break;
        default:
          _text[f.key] ??= TextEditingController();
          _text[f.key]!.text = values[f.key] ?? '';
      }
    }
    _loaded = true;
  }

  Future<void> _save() async {
    if (!_writable) return;
    setState(() { _saving = true; _error = null; _info = null; });
    try {
      final payload = <String, String>{};
      for (final f in _schema) {
        if (f.type == _FieldType.boolean) {
          payload[f.key] = (_bools[f.key] ?? false) ? '1' : '0';
        } else {
          final v = _text[f.key]?.text.trim() ?? '';
          if (v.isNotEmpty) payload[f.key] = v;
        }
      }
      await ref.read(settingsRepoProvider).updateGroup(widget.group, payload);
      ref.invalidate(companySettingsProvider);
      if (!mounted) return;
      setState(() => _info = 'Paramètres enregistrés.');
    } catch (e) {
      setState(() => _error = e.toString());
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final asyncAll = ref.watch(companySettingsProvider);

    return Scaffold(
      appBar: AppBar(
        title: Text(_meta.title),
        leading: IconButton(
          icon: const Icon(Icons.arrow_back),
          onPressed: () => context.go('/parametres'),
        ),
      ),
      body: asyncAll.when(
        loading: () => const Center(child: CircularProgressIndicator()),
        error: (e, _) => Center(
          child: Padding(
            padding: const EdgeInsets.all(24),
            child: Text('Impossible de charger les paramètres.\n$e',
                textAlign: TextAlign.center),
          ),
        ),
        data: (all) {
          final values = all[widget.group] ?? const <String, String>{};
          if (!_loaded) _hydrate(values);

          final fields = _schema;

          return ListView(
            padding: const EdgeInsets.all(16),
            children: [
              if (_meta.hint.isNotEmpty) ...[
                Text(_meta.hint,
                    style: TextStyle(
                        fontSize: 12, color: cs.onSurface.withOpacity(0.65))),
                const SizedBox(height: 14),
              ],
              if (!_writable)
                Container(
                  margin: const EdgeInsets.only(bottom: 14),
                  padding: const EdgeInsets.all(12),
                  decoration: BoxDecoration(
                    color: Colors.amber.withOpacity(0.12),
                    borderRadius: BorderRadius.circular(10),
                    border: Border.all(color: Colors.amber.withOpacity(0.5)),
                  ),
                  child: const Text(
                    'Lecture seule sur mobile — modification possible depuis l\'ERP web (/settings/parameters).',
                    style: TextStyle(fontSize: 12),
                  ),
                ),
              if (fields.isEmpty)
                Container(
                  padding: const EdgeInsets.all(14),
                  decoration: BoxDecoration(
                    color: cs.surface,
                    borderRadius: BorderRadius.circular(12),
                    border: Border.all(color: Theme.of(context).dividerColor),
                  ),
                  child: Text(
                    values.isEmpty
                        ? 'Aucun paramètre à afficher pour ce module.'
                        : values.entries
                            .map((e) => '${e.key} : ${e.value}')
                            .join('\n'),
                    style: const TextStyle(fontSize: 13),
                  ),
                ),
              for (final f in fields) ...[
                _buildField(f),
                const SizedBox(height: 12),
              ],
              if (_error != null)
                Container(
                  padding: const EdgeInsets.all(12),
                  decoration: BoxDecoration(
                    color: Colors.red.withOpacity(0.08),
                    borderRadius: BorderRadius.circular(10),
                  ),
                  child: Text(_error!, style: const TextStyle(color: Colors.red)),
                ),
              if (_info != null)
                Container(
                  padding: const EdgeInsets.all(12),
                  decoration: BoxDecoration(
                    color: Colors.green.withOpacity(0.08),
                    borderRadius: BorderRadius.circular(10),
                  ),
                  child: Text(_info!, style: const TextStyle(color: Colors.green)),
                ),
              if (_writable && fields.isNotEmpty) ...[
                const SizedBox(height: 10),
                FilledButton.icon(
                  onPressed: _saving ? null : _save,
                  icon: _saving
                      ? const SizedBox(
                          width: 18,
                          height: 18,
                          child: CircularProgressIndicator(
                              strokeWidth: 2, color: Colors.white),
                        )
                      : const Icon(Icons.save_outlined),
                  label: Text(_saving ? 'Enregistrement…' : 'Enregistrer'),
                  style: FilledButton.styleFrom(
                    minimumSize: const Size.fromHeight(52),
                  ),
                ),
              ],
            ],
          );
        },
      ),
    );
  }

  Widget _buildField(_Field f) {
    switch (f.type) {
      case _FieldType.boolean:
        return SwitchListTile(
          contentPadding: EdgeInsets.zero,
          title: Text(f.label),
          subtitle: f.hint == null ? null : Text(f.hint!),
          value: _bools[f.key] ?? false,
          onChanged: _writable
              ? (v) => setState(() => _bools[f.key] = v)
              : null,
        );
      case _FieldType.integer:
      case _FieldType.decimal:
        return TextField(
          controller: _text[f.key],
          readOnly: !_writable,
          keyboardType: TextInputType.numberWithOptions(
              decimal: f.type == _FieldType.decimal),
          decoration: InputDecoration(
            labelText: f.label,
            helperText: f.hint,
            border: const OutlineInputBorder(),
            isDense: true,
          ),
        );
      case _FieldType.text:
        return TextField(
          controller: _text[f.key],
          readOnly: !_writable,
          decoration: InputDecoration(
            labelText: f.label,
            helperText: f.hint,
            border: const OutlineInputBorder(),
            isDense: true,
          ),
        );
    }
  }
}

enum _FieldType { text, integer, decimal, boolean }

class _Field {
  const _Field(this.key, this.label, this.type, {this.hint});
  final String key;
  final String label;
  final _FieldType type;
  final String? hint;
}

class _GroupMeta {
  const _GroupMeta({required this.title, required this.hint});
  final String title;
  final String hint;
}

/// Groups that the backend persists on PUT /v1/company-settings.
/// Every Configuration métier group is writable now.
const _writableGroups = {
  'contracts',
  'reservations',
  'clients',
  'invoicing',
  'payments',
  'notifications',
  'branding',
};

const _groupMeta = <String, _GroupMeta>{
  'clients': _GroupMeta(
    title: 'Clients',
    hint: 'Documents requis, âge minimum, conformité KYC, numérotation.',
  ),
  'reservations': _GroupMeta(
    title: 'Réservations',
    hint: 'Auto-annulation, rappels, type par défaut, caution.',
  ),
  'contracts': _GroupMeta(
    title: 'Contrats',
    hint: 'Km inclus, caution, jour de prélèvement, seuil approbation.',
  ),
  'invoicing': _GroupMeta(
    title: 'Facturation',
    hint: 'Préfixes, TVA, jours nets, source d\'échéance, mentions.',
  ),
  'payments': _GroupMeta(
    title: 'Paiements',
    hint: 'Devise, grâce chèque, paiements partiels.',
  ),
  'notifications': _GroupMeta(
    title: 'Notifications',
    hint: 'Fenêtres d\'alerte assurance, visite, vignette, contrat.',
  ),
  'branding': _GroupMeta(
    title: 'Entreprise',
    hint: 'Identité légale, ICE, RC, IF, CNSS, langue, fuseau.',
  ),
};

final _groupSchemas = <String, List<_Field>>{
  'clients': const [
    _Field('customer_code_prefix', 'Préfixe code client', _FieldType.text),
    _Field('customer_code_padding', 'Longueur numérique', _FieldType.integer),
    _Field('customer_code_auto_generate', 'Numérotation automatique', _FieldType.boolean),
    _Field('min_client_age', 'Âge minimum conducteur (ans)', _FieldType.integer),
    _Field('min_driving_license_months', 'Ancienneté permis min. (mois)', _FieldType.integer),
    _Field('document_expiry_warning_days', 'Alerte expiration doc. (jours)', _FieldType.integer),
    _Field('require_compliance_before_contract', 'Conformité requise avant contrat', _FieldType.boolean),
    _Field('block_contract_if_documents_missing', 'Bloquer contrat si doc. manquant', _FieldType.boolean),
    _Field('require_second_driver_license', 'Permis du 2e conducteur requis', _FieldType.boolean),
    _Field('kyc_manual_approval_required', 'Validation KYC manuelle', _FieldType.boolean),
    _Field('max_active_contracts_per_client', 'Contrats actifs max par client', _FieldType.integer,
        hint: '0 = illimité'),
    _Field('blacklist_blocks_new_reservations', 'Liste noire bloque les réservations', _FieldType.boolean),
    _Field('default_customer_type', 'Type client par défaut', _FieldType.text,
        hint: 'individual | entreprise'),
    _Field('default_customer_language', 'Langue client par défaut', _FieldType.text,
        hint: 'fr | ar | en'),
  ],
  'reservations': const [
    _Field('default_reservation_type', 'Type par défaut', _FieldType.text),
    _Field('auto_confirm', 'Auto-confirmation', _FieldType.boolean),
    _Field('max_reservation_days', 'Durée max (jours)', _FieldType.integer),
    _Field('min_reservation_hours', 'Durée min (heures)', _FieldType.integer),
  ],
  'contracts': const [
    _Field('enabled_contract_types', 'Types activés (CSV)', _FieldType.text,
        hint: 'LLD,LOCATION_COURTE,LOA,CREDIT_AUTO,VENTE_VO'),
    _Field('default_km_per_day', 'Km / jour', _FieldType.integer),
    _Field('default_km_per_month', 'Km / mois', _FieldType.integer),
    _Field('default_deposit_mad', 'Franchise d\'assurance (MAD)', _FieldType.decimal),
    _Field('default_payment_day', 'Jour de prélèvement', _FieldType.integer),
    _Field('default_payment_terms', 'Conditions de paiement', _FieldType.text),
    _Field('default_tax_rate', 'TVA par défaut (%)', _FieldType.decimal),
    _Field('default_penalty_per_km', 'Pénalité par km (MAD)', _FieldType.decimal),
    _Field('default_daily_rate_mad', 'Tarif journalier par défaut', _FieldType.decimal),
    _Field('default_monthly_rate_mad', 'Tarif mensuel par défaut', _FieldType.decimal),
    _Field('lld_min_days', 'LLD — durée min (jours)', _FieldType.integer),
    _Field('lld_max_days', 'LLD — durée max (jours)', _FieldType.integer),
    _Field('lcd_min_days', 'LCD — durée min (jours)', _FieldType.integer),
    _Field('lcd_max_days', 'LCD — durée max (jours)', _FieldType.integer),
    _Field('loa_min_days', 'LOA — durée min (jours)', _FieldType.integer),
    _Field('loa_max_days', 'LOA — durée max (jours)', _FieldType.integer),
    _Field('credit_min_days', 'Crédit — durée min (jours)', _FieldType.integer),
    _Field('credit_max_days', 'Crédit — durée max (jours)', _FieldType.integer),
  ],
  'invoicing': const [
    _Field('invoice_number_prefix', 'Préfixe numéro facture', _FieldType.text),
    _Field('invoice_number_padding', 'Longueur numérique', _FieldType.integer),
    _Field('default_tva_pct', 'TVA par défaut (%)', _FieldType.decimal),
    _Field('default_net_days', 'Jours nets', _FieldType.integer),
    _Field('due_date_source', 'Source date d\'échéance', _FieldType.text,
        hint: 'reservation_end | issue_date_plus_net'),
    _Field('legal_footer', 'Mentions légales', _FieldType.text),
    _Field('currency_code', 'Devise', _FieldType.text),
  ],
  'payments': const [
    _Field('default_currency', 'Devise par défaut', _FieldType.text),
    _Field('accept_partial', 'Paiements partiels', _FieldType.boolean),
    _Field('cheque_grace_days', 'Grâce chèque (jours)', _FieldType.integer),
    _Field('payment_number_prefix', 'Préfixe numéro paiement', _FieldType.text),
  ],
  'notifications': const [
    _Field('insurance_warning_days', 'Alerte assurance (jours)', _FieldType.integer),
    _Field('tech_control_warning_days', 'Alerte visite technique (jours)', _FieldType.integer),
    _Field('vignette_warning_days', 'Alerte vignette (jours)', _FieldType.integer),
    _Field('maintenance_warning_km', 'Alerte maintenance (km)', _FieldType.integer),
    _Field('contract_expiry_warning_days', 'Alerte fin contrat (jours)', _FieldType.integer),
    _Field('send_whatsapp_confirmation', 'Envoyer confirmation WhatsApp', _FieldType.boolean),
    _Field('send_email_reminders', 'Envoyer rappels e-mail', _FieldType.boolean),
  ],
  'branding': const [
    _Field('company_display_name', 'Nom de l\'entreprise', _FieldType.text),
    _Field('company_ice', 'ICE', _FieldType.text),
    _Field('company_rc', 'RC', _FieldType.text),
    _Field('company_if', 'IF', _FieldType.text),
    _Field('company_cnss', 'CNSS', _FieldType.text),
    _Field('default_language', 'Langue par défaut', _FieldType.text,
        hint: 'fr | ar | en'),
    _Field('timezone', 'Fuseau horaire', _FieldType.text),
  ],
};
