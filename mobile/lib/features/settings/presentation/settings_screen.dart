import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/auth/user_repo.dart';
import '../data/settings_repo.dart';

/// Écran Paramètres mobile — admin only.
/// Expose un sous-ensemble utile des paramètres d'agence :
///   - Contrats : types activés (checkboxes), valeurs par défaut (km, caution)
///   - Réservations : auto-confirmation, durée max
/// Les champs libres restent côté web (ERP complet).
class SettingsScreen extends ConsumerStatefulWidget {
  const SettingsScreen({super.key});

  @override
  ConsumerState<SettingsScreen> createState() => _SettingsScreenState();
}

class _SettingsScreenState extends ConsumerState<SettingsScreen> {
  // Types disponibles dans le wizard contrats. L'ordre et les codes doivent
  // rester alignés avec le backend (CompanySettingsController::allowedKeys).
  static const _contractTypes = <_ContractTypeOption>[
    _ContractTypeOption(code: 'LLD', label: 'LLD — Longue durée'),
    _ContractTypeOption(code: 'LOCATION_COURTE', label: 'LCD — Courte durée'),
    _ContractTypeOption(code: 'LOA', label: 'LOA — Leasing'),
    _ContractTypeOption(code: 'CREDIT_AUTO', label: 'Crédit auto'),
    _ContractTypeOption(code: 'VENTE_VO', label: 'Vente VO'),
  ];

  late Set<String> _enabledTypes;
  late TextEditingController _kmPerDay;
  late TextEditingController _kmPerMonth;
  late TextEditingController _defaultDeposit;
  late TextEditingController _maxReservationDays;
  bool _autoConfirm = false;
  bool _loaded = false;
  bool _saving = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    _enabledTypes = {'LLD', 'LOCATION_COURTE'};
    _kmPerDay = TextEditingController();
    _kmPerMonth = TextEditingController();
    _defaultDeposit = TextEditingController();
    _maxReservationDays = TextEditingController();
  }

  @override
  void dispose() {
    _kmPerDay.dispose();
    _kmPerMonth.dispose();
    _defaultDeposit.dispose();
    _maxReservationDays.dispose();
    super.dispose();
  }

  void _hydrate(Map<String, Map<String, String>> data) {
    final contracts = data['contracts'] ?? const {};
    final reservations = data['reservations'] ?? const {};
    final csv = (contracts['enabled_contract_types'] ?? '').trim();
    _enabledTypes = csv.isEmpty
        ? {'LLD', 'LOCATION_COURTE'}
        : csv.split(',').map((c) => c.trim()).where((c) => c.isNotEmpty).toSet();
    _kmPerDay.text = contracts['default_km_per_day'] ?? '';
    _kmPerMonth.text = contracts['default_km_per_month'] ?? '';
    _defaultDeposit.text = contracts['default_deposit_mad'] ?? '';
    _maxReservationDays.text = reservations['max_reservation_days'] ?? '';
    final autoConfirmRaw = (reservations['auto_confirm'] ?? '').toLowerCase();
    _autoConfirm = autoConfirmRaw == '1' || autoConfirmRaw == 'true';
    _loaded = true;
  }

  Future<void> _save() async {
    setState(() {
      _saving = true;
      _error = null;
    });
    try {
      final repo = ref.read(settingsRepoProvider);
      await repo.updateGroup('contracts', {
        'enabled_contract_types': _enabledTypes.join(','),
        if (_kmPerDay.text.trim().isNotEmpty)
          'default_km_per_day': _kmPerDay.text.trim(),
        if (_kmPerMonth.text.trim().isNotEmpty)
          'default_km_per_month': _kmPerMonth.text.trim(),
        if (_defaultDeposit.text.trim().isNotEmpty)
          'default_deposit_mad': _defaultDeposit.text.trim(),
      });
      await repo.updateGroup('reservations', {
        'auto_confirm': _autoConfirm ? '1' : '0',
        if (_maxReservationDays.text.trim().isNotEmpty)
          'max_reservation_days': _maxReservationDays.text.trim(),
      });
      ref.invalidate(companySettingsProvider);
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Paramètres enregistrés.')),
      );
    } catch (e) {
      setState(() => _error = e.toString());
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final userAsync = ref.watch(currentUserProvider);
    final isAdmin = userAsync.valueOrNull?.isAdmin ?? false;

    if (!isAdmin) {
      return Scaffold(
        appBar: AppBar(title: const Text('Paramètres')),
        body: Center(
          child: Padding(
            padding: const EdgeInsets.all(24),
            child: Text(
              'Accès réservé aux administrateurs.',
              textAlign: TextAlign.center,
              style: TextStyle(color: cs.onSurface.withOpacity(0.7)),
            ),
          ),
        ),
      );
    }

    final settingsAsync = ref.watch(companySettingsProvider);

    return Scaffold(
      appBar: AppBar(
        title: const Text('Paramètres'),
        actions: [
          IconButton(
            icon: const Icon(Icons.refresh),
            onPressed: () => ref.invalidate(companySettingsProvider),
          ),
        ],
      ),
      body: settingsAsync.when(
        loading: () => const Center(child: CircularProgressIndicator()),
        error: (e, _) => Center(
          child: Padding(
            padding: const EdgeInsets.all(24),
            child: Text('Impossible de charger les paramètres.\n$e',
                textAlign: TextAlign.center),
          ),
        ),
        data: (data) {
          if (!_loaded) _hydrate(data);
          return ListView(
            padding: const EdgeInsets.all(16),
            children: [
              _SectionCard(
                title: 'CONTRATS',
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const Text('Types de contrats visibles',
                        style: TextStyle(fontWeight: FontWeight.w700)),
                    const SizedBox(height: 4),
                    Text(
                      'Les types cochés apparaissent dans le wizard. Par '
                      'défaut : LLD + LCD uniquement.',
                      style: TextStyle(
                          fontSize: 12,
                          color: cs.onSurface.withOpacity(0.6)),
                    ),
                    const SizedBox(height: 8),
                    for (final t in _contractTypes)
                      CheckboxListTile(
                        contentPadding: EdgeInsets.zero,
                        dense: true,
                        value: _enabledTypes.contains(t.code),
                        title: Text(t.label),
                        onChanged: (v) => setState(() {
                          if (v == true) {
                            _enabledTypes.add(t.code);
                          } else {
                            _enabledTypes.remove(t.code);
                          }
                        }),
                      ),
                    const Divider(height: 24),
                    _NumField(
                        label: 'Km inclus / jour (défaut)',
                        controller: _kmPerDay),
                    const SizedBox(height: 10),
                    _NumField(
                        label: 'Km inclus / mois (défaut)',
                        controller: _kmPerMonth),
                    const SizedBox(height: 10),
                    _NumField(
                        label: 'Franchise d\'assurance par défaut (MAD)',
                        controller: _defaultDeposit),
                  ],
                ),
              ),
              const SizedBox(height: 16),
              _SectionCard(
                title: 'RÉSERVATIONS',
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    SwitchListTile(
                      contentPadding: EdgeInsets.zero,
                      title: const Text('Auto-confirmation'),
                      subtitle: const Text(
                          'Les nouvelles réservations passent directement en Confirmée.'),
                      value: _autoConfirm,
                      onChanged: (v) => setState(() => _autoConfirm = v),
                    ),
                    const SizedBox(height: 10),
                    _NumField(
                        label: 'Durée max d\'une réservation (jours)',
                        controller: _maxReservationDays),
                  ],
                ),
              ),
              if (_error != null) ...[
                const SizedBox(height: 12),
                Container(
                  padding: const EdgeInsets.all(12),
                  decoration: BoxDecoration(
                    color: Colors.red.withOpacity(0.08),
                    borderRadius: BorderRadius.circular(10),
                  ),
                  child: Text(_error!,
                      style: const TextStyle(color: Colors.red)),
                ),
              ],
              const SizedBox(height: 20),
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
              const SizedBox(height: 24),
              Text(
                'Pour le détail complet des paramètres (clients, intégrations, '
                'SMTP…), utilisez l\'ERP web → /settings/parameters.',
                style: TextStyle(
                    fontSize: 11, color: cs.onSurface.withOpacity(0.55)),
              ),
            ],
          );
        },
      ),
    );
  }
}

class _ContractTypeOption {
  const _ContractTypeOption({required this.code, required this.label});
  final String code;
  final String label;
}

class _SectionCard extends StatelessWidget {
  const _SectionCard({required this.title, required this.child});
  final String title;
  final Widget child;
  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Container(
      padding: const EdgeInsets.fromLTRB(14, 12, 14, 14),
      decoration: BoxDecoration(
        color: cs.surface,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: Theme.of(context).dividerColor),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(title,
              style: TextStyle(
                  fontSize: 11,
                  fontWeight: FontWeight.w900,
                  letterSpacing: 1.4,
                  color: cs.onSurface.withOpacity(0.55))),
          const SizedBox(height: 8),
          child,
        ],
      ),
    );
  }
}

class _NumField extends StatelessWidget {
  const _NumField({required this.label, required this.controller});
  final String label;
  final TextEditingController controller;
  @override
  Widget build(BuildContext context) {
    return TextField(
      controller: controller,
      keyboardType: const TextInputType.numberWithOptions(decimal: true),
      decoration: InputDecoration(
        labelText: label,
        border: const OutlineInputBorder(),
        isDense: true,
      ),
    );
  }
}
