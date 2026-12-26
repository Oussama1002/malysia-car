import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../../core/auth/user_repo.dart';
import '../../../core/router/back_nav.dart';
import '../../../core/widgets/module_scaffold.dart';
import '../../missions/data/missions_repo.dart' show friendlyError;
import '../../vehicles/data/vehicle_dto.dart';
import '../../vehicles/data/vehicles_repo.dart';
import '../data/sinistre_dto.dart';
import '../data/sinistres_repo.dart';
import 'sinistre_capture_screen.dart';
import 'sinistre_detail_screen.dart';

/// Rôles qui gardent la vue globale des sinistres. Tous les autres (agents
/// commerciaux, terrain) ne voient que leurs sinistres — spec §11.4.
const _globalViewRoles = {
  'ADMIN', 'ADMIN_AGENCE', 'DIRECTEUR', 'GESTIONNAIRE_FLOTTE', 'COMPTABLE', 'CONTENTIEUX',
};

/// Module Sinistres (spec §11.1) : liste filtrable + entrée « Déclarer ».
class SinistresListScreen extends ConsumerStatefulWidget {
  const SinistresListScreen({super.key});

  @override
  ConsumerState<SinistresListScreen> createState() => _SinistresListScreenState();
}

class _SinistresListScreenState extends ConsumerState<SinistresListScreen> {
  final _search = TextEditingController();
  String _query = '';

  /// '' = tous ; 'open' = non clôturés ; sinon un statut exact.
  String _status = 'open';

  static const _filters = <(String, String)>[
    ('open', 'En cours'),
    ('', 'Tous'),
    ('declared', 'Déclarés'),
    ('under_repair', 'En réparation'),
    ('closed', 'Clôturés'),
  ];

  @override
  void dispose() {
    _search.dispose();
    super.dispose();
  }

  bool _mine() {
    final user = ref.watch(currentUserProvider).valueOrNull;
    if (user == null) return true;
    final codes = <String>{
      if ((user.role ?? '').trim().isNotEmpty) user.role!.trim().toUpperCase(),
      ...user.roles.map((r) => r.code.trim().toUpperCase()),
    };
    return !codes.any(_globalViewRoles.contains);
  }

  List<SinistreDto> _filter(List<SinistreDto> items) {
    final q = _query.trim().toLowerCase();
    return items.where((s) {
      if (_status == 'open' && s.status == 'closed') return false;
      if (_status.isNotEmpty && _status != 'open' && s.status != _status) return false;
      if (q.isEmpty) return true;
      return (s.vehicleRegistration ?? '').toLowerCase().contains(q) ||
          (s.location ?? '').toLowerCase().contains(q) ||
          (s.thirdPartyName ?? '').toLowerCase().contains(q) ||
          (s.insuranceClaimNumber ?? '').toLowerCase().contains(q);
    }).toList();
  }

  Future<void> _declare() async {
    final picked = await showModalBottomSheet<VehicleDto>(
      context: context,
      isScrollControlled: true,
      useSafeArea: true,
      builder: (_) => const _VehiclePickerSheet(),
    );
    if (picked == null || !mounted) return;

    // Rattache le sinistre au contrat en cours, s'il y en a un.
    String? contractId;
    try {
      final c = await ref.read(sinistresRepoProvider).activeContractForVehicle(picked.id);
      contractId = c?.id;
      if (c != null && mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text('Sinistre rattaché au contrat ${c.number}.')),
        );
      }
    } catch (_) {
      // Sans contrat : le sinistre reste déclarable sur le véhicule seul.
    }
    if (!mounted) return;
    await Navigator.of(context).push(MaterialPageRoute(
      builder: (_) => SinistreCaptureScreen(
        vehicleId: picked.id,
        vehicleRegistration: picked.registration,
        contractId: contractId,
      ),
    ));
    ref.invalidate(sinistresModuleListProvider);
  }

  @override
  Widget build(BuildContext context) {
    final mine = _mine();
    final async = ref.watch(sinistresModuleListProvider(mine));
    return Scaffold(
      floatingActionButton: FloatingActionButton.extended(
        onPressed: _declare,
        icon: const Icon(Icons.car_crash_outlined),
        label: const Text('Déclarer'),
      ),
      body: ModuleBackground(
        child: SafeArea(
          child: RefreshIndicator(
            onRefresh: () async => ref.invalidate(sinistresModuleListProvider(mine)),
            child: ListView(
              padding: const EdgeInsets.only(bottom: 96),
              children: [
                ModuleHeader(
                  title: 'Sinistres',
                  subtitle: mine
                      ? 'Les sinistres que vous avez déclarés ou liés à vos contrats.'
                      : 'Accidents déclarés sur la flotte, du constat à la clôture.',
                  onBack: () => goBackOrHome(context),
                ),
                const SizedBox(height: 18),
                Padding(
                  padding: const EdgeInsets.symmetric(horizontal: 20),
                  child: ModuleSearchField(
                    controller: _search,
                    hint: 'Immatriculation, lieu, tiers, n° dossier…',
                    onChanged: (v) => setState(() => _query = v),
                  ),
                ),
                const SizedBox(height: 12),
                SizedBox(
                  height: 40,
                  child: ListView(
                    scrollDirection: Axis.horizontal,
                    padding: const EdgeInsets.symmetric(horizontal: 16),
                    children: [
                      for (final f in _filters)
                        Padding(
                          padding: const EdgeInsets.symmetric(horizontal: 4),
                          child: ChoiceChip(
                            label: Text(f.$2),
                            selected: _status == f.$1,
                            onSelected: (_) => setState(() => _status = f.$1),
                          ),
                        ),
                    ],
                  ),
                ),
                const SizedBox(height: 12),
                ...async.when(
                  loading: () => const [
                    Padding(
                      padding: EdgeInsets.all(48),
                      child: Center(child: CircularProgressIndicator()),
                    ),
                  ],
                  error: (e, _) => [ModuleErrorView(message: friendlyError(e))],
                  data: (items) {
                    final list = _filter(items);
                    if (list.isEmpty) {
                      return const [
                        ModuleEmptyView(
                          icon: Icons.car_crash_outlined,
                          message: 'Aucun sinistre.',
                        ),
                      ];
                    }
                    return list
                        .map((s) => Padding(
                              padding: const EdgeInsets.fromLTRB(16, 0, 16, 12),
                              child: _SinistreCard(
                                s: s,
                                onTap: () async {
                                  await Navigator.of(context).push(MaterialPageRoute(
                                    builder: (_) => SinistreDetailScreen(id: s.id),
                                  ));
                                  ref.invalidate(sinistresModuleListProvider(mine));
                                },
                              ),
                            ))
                        .toList();
                  },
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

class _SinistreCard extends StatelessWidget {
  const _SinistreCard({required this.s, required this.onTap});
  final SinistreDto s;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final date = DateTime.tryParse(s.accidentDate);
    final photos = s.documents.where((d) => d.type == 'photo').length;
    return ModuleCard(
      onTap: onTap,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(children: [
            Expanded(
              child: Text(
                s.vehicleRegistration ?? 'Véhicule',
                style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w900),
              ),
            ),
            ModuleStatusChip(
              label: s.statusLabel,
              tone: s.status == 'closed'
                  ? ModuleStatusTone.ok
                  : s.status == 'declared'
                      ? ModuleStatusTone.warning
                      : ModuleStatusTone.neutral,
            ),
          ]),
          const SizedBox(height: 6),
          Row(children: [
            Text(
              date == null ? s.accidentDate : DateFormat('dd/MM/yyyy', 'fr').format(date),
              style: const TextStyle(color: Colors.black54, fontWeight: FontWeight.w600),
            ),
            const SizedBox(width: 8),
            ModuleStatusChip(
              label: s.severityLabel,
              tone: s.severity == 'total_loss'
                  ? ModuleStatusTone.danger
                  : s.severity == 'major'
                      ? ModuleStatusTone.warning
                      : ModuleStatusTone.neutral,
            ),
            const Spacer(),
            if (photos > 0) ...[
              const Icon(Icons.photo_camera_outlined, size: 14, color: Colors.black45),
              const SizedBox(width: 3),
              Text('$photos', style: const TextStyle(color: Colors.black54, fontSize: 12)),
            ],
          ]),
          if ((s.location ?? '').isNotEmpty) ...[
            const SizedBox(height: 4),
            Text(s.location!,
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
                style: const TextStyle(color: Colors.black54, fontSize: 13)),
          ],
          if ((s.thirdPartyName ?? '').isNotEmpty) ...[
            const SizedBox(height: 2),
            Text('Tiers : ${s.thirdPartyName}',
                style: const TextStyle(color: Colors.black54, fontSize: 13)),
          ],
        ],
      ),
    );
  }
}

/// Étape 1 du wizard (spec §11.1) : choix du véhicule accidenté.
///
/// Contrairement aux pickers de réservation, un véhicule loué ou réservé
/// reste sélectionnable (c'est justement le cas d'un sinistre en location) ;
/// seuls les véhicules sortis du parc (Vendu / Rebut) sont grisés.
class _VehiclePickerSheet extends ConsumerStatefulWidget {
  const _VehiclePickerSheet();

  @override
  ConsumerState<_VehiclePickerSheet> createState() => _VehiclePickerSheetState();
}

class _VehiclePickerSheetState extends ConsumerState<_VehiclePickerSheet> {
  String _q = '';

  static bool _selectable(VehicleDto v) {
    final e = v.effectiveStatus;
    return e != 'sold' && e != 'scrapped';
  }

  @override
  Widget build(BuildContext context) {
    final async = ref.watch(vehiclesListProvider);
    return DraggableScrollableSheet(
      expand: false,
      initialChildSize: 0.85,
      maxChildSize: 0.95,
      builder: (context, scroll) => Column(
        children: [
          const SizedBox(height: 12),
          const Text('Quel véhicule ?', style: TextStyle(fontSize: 18, fontWeight: FontWeight.w900)),
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 12, 16, 8),
            child: TextField(
              autofocus: false,
              decoration: const InputDecoration(
                prefixIcon: Icon(Icons.search),
                hintText: 'Immatriculation, marque, modèle…',
                border: OutlineInputBorder(),
              ),
              onChanged: (v) => setState(() => _q = v.trim().toLowerCase()),
            ),
          ),
          Expanded(
            child: async.when(
              loading: () => const Center(child: CircularProgressIndicator()),
              error: (e, _) => ModuleErrorView(message: friendlyError(e)),
              data: (vehicles) {
                final list = vehicles.where((v) {
                  if (_q.isEmpty) return true;
                  return v.registration.toLowerCase().contains(_q) ||
                      v.label.toLowerCase().contains(_q);
                }).toList();
                if (list.isEmpty) {
                  return const ModuleEmptyView(
                    icon: Icons.directions_car_outlined,
                    message: 'Aucun véhicule trouvé.',
                  );
                }
                return ListView.builder(
                  controller: scroll,
                  itemCount: list.length,
                  itemBuilder: (_, i) {
                    final v = list[i];
                    final ok = _selectable(v);
                    return Opacity(
                      opacity: ok ? 1 : 0.55,
                      child: ListTile(
                        enabled: ok,
                        leading: const Icon(Icons.directions_car_outlined),
                        title: Text(v.registration,
                            style: const TextStyle(fontWeight: FontWeight.w800)),
                        subtitle: Text(v.label),
                        trailing: ModuleStatusChip(
                          label: v.statusLabel,
                          tone: v.isAvailable ? ModuleStatusTone.ok : ModuleStatusTone.neutral,
                        ),
                        onTap: ok ? () => Navigator.of(context).pop(v) : null,
                      ),
                    );
                  },
                );
              },
            ),
          ),
        ],
      ),
    );
  }
}
