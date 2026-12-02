import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../data/admin_repo.dart';

/// Fiche détaillée d'une agence sur mobile : identité, équipe, flotte.
/// Charge /v1/branches/<id> (le contrôleur renvoie maintenant users +
/// vehicles + leurs compteurs).
class BranchDetailScreen extends ConsumerStatefulWidget {
  const BranchDetailScreen({super.key, required this.branchId});
  final String branchId;

  @override
  ConsumerState<BranchDetailScreen> createState() =>
      _BranchDetailScreenState();
}

class _BranchDetailScreenState extends ConsumerState<BranchDetailScreen> {
  late Future<Map<String, dynamic>> _future;

  @override
  void initState() {
    super.initState();
    _future = ref.read(adminRepoProvider).getBranchDetail(widget.branchId);
  }

  void _reload() => setState(() => _future =
      ref.read(adminRepoProvider).getBranchDetail(widget.branchId));

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Scaffold(
      appBar: AppBar(
        title: const Text('Agence'),
        leading: IconButton(
          icon: const Icon(Icons.arrow_back),
          onPressed: () => context.go('/parametres/admin/branches'),
        ),
        actions: [
          IconButton(icon: const Icon(Icons.refresh), onPressed: _reload),
        ],
      ),
      body: FutureBuilder<Map<String, dynamic>>(
        future: _future,
        builder: (context, snap) {
          if (snap.connectionState == ConnectionState.waiting) {
            return const Center(child: CircularProgressIndicator());
          }
          if (snap.hasError) {
            return Center(
                child: Padding(
              padding: const EdgeInsets.all(20),
              child: Text('Erreur : ${snap.error}',
                  textAlign: TextAlign.center),
            ));
          }
          final b = snap.data ?? const <String, dynamic>{};
          final name = (b['name'] ?? '—').toString();
          final code = (b['code'] ?? '').toString();
          final city = (b['city'] ?? '').toString();
          final address = (b['address'] ?? '').toString();
          final phone = (b['phone'] ?? '').toString();
          final email = (b['email'] ?? '').toString();
          final country = (b['country_code'] ?? '').toString();
          final gmaps = (b['google_maps_url'] ?? '').toString();
          final active = b['is_active'] != false;
          final users = (b['users'] as List?) ?? const [];
          final vehicles = (b['vehicles'] as List?) ?? const [];

          return RefreshIndicator(
            onRefresh: () async => _reload(),
            child: ListView(
              padding: const EdgeInsets.all(16),
              children: [
                Container(
                  padding: const EdgeInsets.all(16),
                  decoration: BoxDecoration(
                    color: cs.surface,
                    borderRadius: BorderRadius.circular(16),
                    border: Border.all(color: Theme.of(context).dividerColor),
                  ),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Row(
                        children: [
                          Expanded(
                            child: Text(name,
                                style: const TextStyle(
                                    fontSize: 20,
                                    fontWeight: FontWeight.w900)),
                          ),
                          _activeChip(active),
                        ],
                      ),
                      const SizedBox(height: 4),
                      Text(
                        <String>[
                          if (code.isNotEmpty) code,
                          if (city.isNotEmpty) city,
                        ].join(' · '),
                        style: TextStyle(
                            fontSize: 13,
                            color: cs.onSurface.withOpacity(0.65)),
                      ),
                    ],
                  ),
                ),
                const SizedBox(height: 12),
                Row(
                  children: [
                    Expanded(
                      child: _statCard(
                          'Équipe', users.length.toString(), Icons.people_outline),
                    ),
                    const SizedBox(width: 10),
                    Expanded(
                      child: _statCard(
                          'Flotte',
                          vehicles.length.toString(),
                          Icons.directions_car_outlined),
                    ),
                  ],
                ),
                const SizedBox(height: 12),
                _section(
                  title: 'Contact & adresse',
                  children: [
                    _kv('Ville', city.isEmpty ? '—' : city),
                    _kv('Adresse', address.isEmpty ? '—' : address),
                    _kv('Téléphone', phone.isEmpty ? '—' : phone),
                    _kv('E-mail', email.isEmpty ? '—' : email),
                    _kv('Pays', country.isEmpty ? '—' : country),
                    if (gmaps.isNotEmpty) _kv('Maps', gmaps),
                  ],
                ),
                const SizedBox(height: 12),
                _section(
                  title: 'Équipe (${users.length})',
                  children: users.isEmpty
                      ? [
                          Text('Aucun utilisateur rattaché.',
                              style: TextStyle(
                                  color: cs.onSurface.withOpacity(0.6))),
                        ]
                      : [
                          for (final u in users.whereType<Map>())
                            _userRow(u.map((k, v) => MapEntry(k.toString(), v))),
                        ],
                ),
                const SizedBox(height: 12),
                _section(
                  title: 'Flotte (${vehicles.length})',
                  children: vehicles.isEmpty
                      ? [
                          Text('Aucun véhicule affecté.',
                              style: TextStyle(
                                  color: cs.onSurface.withOpacity(0.6))),
                        ]
                      : [
                          for (final v in vehicles.whereType<Map>())
                            _vehicleRow(
                                v.map((k, x) => MapEntry(k.toString(), x))),
                        ],
                ),
              ],
            ),
          );
        },
      ),
    );
  }

  Widget _activeChip(bool active) {
    final bg = active
        ? Colors.green.withOpacity(0.15)
        : Colors.grey.withOpacity(0.2);
    final fg = active ? Colors.green.shade800 : Colors.grey.shade700;
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
      decoration: BoxDecoration(
        color: bg,
        borderRadius: BorderRadius.circular(8),
      ),
      child: Text(active ? 'Active' : 'Inactive',
          style: TextStyle(
              fontSize: 11, fontWeight: FontWeight.w900, color: fg)),
    );
  }

  Widget _statCard(String label, String value, IconData icon) {
    final cs = Theme.of(context).colorScheme;
    return Container(
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: cs.surface,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: Theme.of(context).dividerColor),
      ),
      child: Row(
        children: [
          Container(
            width: 36,
            height: 36,
            decoration: BoxDecoration(
              color: const Color(0xFFB8933F).withOpacity(0.12),
              borderRadius: BorderRadius.circular(10),
            ),
            alignment: Alignment.center,
            child: Icon(icon, color: const Color(0xFFB8933F), size: 20),
          ),
          const SizedBox(width: 10),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(label.toUpperCase(),
                    style: TextStyle(
                        fontSize: 10,
                        letterSpacing: 1,
                        fontWeight: FontWeight.w900,
                        color: cs.onSurface.withOpacity(0.6))),
                Text(value,
                    style: const TextStyle(
                        fontSize: 20, fontWeight: FontWeight.w900)),
              ],
            ),
          ),
        ],
      ),
    );
  }

  Widget _section({required String title, required List<Widget> children}) {
    final cs = Theme.of(context).colorScheme;
    return Container(
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(
        color: cs.surface,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: Theme.of(context).dividerColor),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(title.toUpperCase(),
              style: TextStyle(
                  fontSize: 11,
                  fontWeight: FontWeight.w900,
                  letterSpacing: 1.2,
                  color: cs.onSurface.withOpacity(0.55))),
          const SizedBox(height: 10),
          ...children,
        ],
      ),
    );
  }

  Widget _kv(String label, String value) {
    final cs = Theme.of(context).colorScheme;
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 3),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          SizedBox(
            width: 100,
            child: Text(label,
                style: TextStyle(
                    fontSize: 12,
                    fontWeight: FontWeight.w700,
                    color: cs.onSurface.withOpacity(0.6))),
          ),
          Expanded(child: Text(value, style: const TextStyle(fontSize: 13))),
        ],
      ),
    );
  }

  Widget _userRow(Map<String, dynamic> u) {
    final cs = Theme.of(context).colorScheme;
    final first = (u['first_name'] ?? '').toString().trim();
    final last = (u['last_name'] ?? '').toString().trim();
    final name = '$first $last'.trim();
    final label = name.isEmpty ? (u['email'] ?? '—').toString() : name;
    final email = (u['email'] ?? '').toString();
    final role = (u['role'] ?? '').toString();
    final status = (u['status'] ?? '').toString();
    final initials = (label.isEmpty ? '?' : label.substring(0, label.length >= 2 ? 2 : 1))
        .toUpperCase();
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 6),
      child: Row(
        children: [
          CircleAvatar(
            radius: 16,
            backgroundColor: const Color(0xFFB8933F).withOpacity(0.15),
            child: Text(initials,
                style: const TextStyle(
                    color: Color(0xFFB8933F),
                    fontWeight: FontWeight.w900,
                    fontSize: 11)),
          ),
          const SizedBox(width: 10),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(label,
                    style: const TextStyle(
                        fontSize: 13, fontWeight: FontWeight.w800),
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis),
                if (email.isNotEmpty)
                  Text(email,
                      style: TextStyle(
                          fontSize: 11,
                          color: cs.onSurface.withOpacity(0.6)),
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis),
              ],
            ),
          ),
          if (role.isNotEmpty)
            Container(
              padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 2),
              decoration: BoxDecoration(
                color: cs.onSurface.withOpacity(0.08),
                borderRadius: BorderRadius.circular(6),
              ),
              child: Text(role,
                  style: const TextStyle(
                      fontSize: 10, fontWeight: FontWeight.w800)),
            ),
          const SizedBox(width: 4),
          _statusChip(status),
        ],
      ),
    );
  }

  Widget _vehicleRow(Map<String, dynamic> v) {
    final cs = Theme.of(context).colorScheme;
    final reg = (v['registration_number'] ?? '').toString();
    final brand = (v['brand'] ?? '').toString();
    final model = (v['model'] ?? '').toString();
    final km = v['mileage_current'];
    final status = (v['availability_status'] ?? v['status'] ?? '').toString();
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 6),
      child: Row(
        children: [
          Container(
            width: 36,
            height: 36,
            decoration: BoxDecoration(
              color: const Color(0xFFB8933F).withOpacity(0.12),
              borderRadius: BorderRadius.circular(10),
            ),
            alignment: Alignment.center,
            child: const Icon(Icons.directions_car_outlined,
                color: Color(0xFFB8933F), size: 20),
          ),
          const SizedBox(width: 10),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(reg.isEmpty ? '—' : reg,
                    style: const TextStyle(
                        fontSize: 13,
                        fontFamily: 'monospace',
                        fontWeight: FontWeight.w900)),
                Text(
                  <String>[brand, model].where((s) => s.isNotEmpty).join(' '),
                  style: TextStyle(
                      fontSize: 11, color: cs.onSurface.withOpacity(0.6)),
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                ),
              ],
            ),
          ),
          if (km is num)
            Text('${km.toInt()} km',
                style: TextStyle(
                    fontSize: 11,
                    fontFamily: 'monospace',
                    color: cs.onSurface.withOpacity(0.6))),
          const SizedBox(width: 6),
          _statusChip(status),
        ],
      ),
    );
  }

  Widget _statusChip(String status) {
    Color bg;
    Color fg;
    String label;
    switch (status) {
      case 'active':
      case 'available':
        bg = Colors.green.withOpacity(0.15);
        fg = Colors.green.shade800;
        label = status == 'active' ? 'Actif' : 'Disponible';
        break;
      case 'inactive':
        bg = Colors.grey.withOpacity(0.2);
        fg = Colors.grey.shade700;
        label = 'Inactif';
        break;
      case 'in_use':
        bg = Colors.blue.withOpacity(0.12);
        fg = Colors.blue.shade800;
        label = 'En cours';
        break;
      case 'maintenance':
      case 'repair':
        bg = Colors.amber.withOpacity(0.2);
        fg = Colors.amber.shade900;
        label = 'Maintenance';
        break;
      case 'suspended':
        bg = Colors.red.withOpacity(0.12);
        fg = Colors.red.shade700;
        label = 'Suspendu';
        break;
      default:
        bg = Colors.transparent;
        fg = Colors.grey;
        label = status.isEmpty ? '—' : status;
    }
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 2),
      decoration: BoxDecoration(
        color: bg,
        borderRadius: BorderRadius.circular(6),
      ),
      child: Text(label,
          style: TextStyle(
              fontSize: 10, fontWeight: FontWeight.w900, color: fg)),
    );
  }
}
