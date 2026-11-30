import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/api/api_client.dart';

/// Section Administration mobile — un écran par code (users / roles /
/// vehicles / branches). Chaque écran liste les entités réelles via
/// l'API Laravel. L'édition/suppression reste côté web pour l'instant,
/// mais la lecture (et le filtre par recherche) fonctionne ici.
class SettingsAdminScreen extends ConsumerWidget {
  const SettingsAdminScreen({super.key, required this.code});
  final String code;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    switch (code) {
      case 'users':
        return const _ListShell(
          title: 'Utilisateurs',
          endpoint: '/users',
          icon: Icons.people_outline,
          itemBuilder: _userItem,
          searchParam: 'search',
          emptyHint: 'Aucun utilisateur.',
        );
      case 'roles':
        return const _ListShell(
          title: 'Rôles & permissions',
          endpoint: '/roles',
          icon: Icons.lock_outline,
          itemBuilder: _roleItem,
          emptyHint: 'Aucun rôle défini.',
        );
      case 'vehicles':
        return const _ListShell(
          title: 'Véhicules',
          endpoint: '/vehicle-brands',
          icon: Icons.directions_car_outlined,
          itemBuilder: _brandItem,
          emptyHint: 'Aucune marque enregistrée.',
        );
      case 'branches':
        return const _ListShell(
          title: 'Agences',
          endpoint: '/branches',
          icon: Icons.business_outlined,
          itemBuilder: _branchItem,
          emptyHint: 'Aucune agence enregistrée.',
        );
    }
    return Scaffold(
      appBar: AppBar(title: const Text('Administration')),
      body: const Center(child: Text('Section inconnue.')),
    );
  }
}

typedef _ItemBuilder = Widget Function(Map<String, dynamic> item);

class _ListShell extends ConsumerStatefulWidget {
  const _ListShell({
    required this.title,
    required this.endpoint,
    required this.icon,
    required this.itemBuilder,
    this.searchParam,
    required this.emptyHint,
  });
  final String title;
  final String endpoint;
  final IconData icon;
  final _ItemBuilder itemBuilder;
  final String? searchParam;
  final String emptyHint;

  @override
  ConsumerState<_ListShell> createState() => _ListShellState();
}

class _ListShellState extends ConsumerState<_ListShell> {
  String _search = '';
  late Future<List<Map<String, dynamic>>> _future;

  @override
  void initState() {
    super.initState();
    _future = _load();
  }

  Future<List<Map<String, dynamic>>> _load() async {
    final api = ref.read(apiClientProvider);
    final query = <String, dynamic>{'per_page': 100};
    if (widget.searchParam != null && _search.trim().isNotEmpty) {
      query[widget.searchParam!] = _search.trim();
    }
    final data = await api.getData(widget.endpoint, query: query);
    final list = data is List
        ? data
        : (data is Map && data['data'] is List
            ? (data['data'] as List)
            : const []);
    return list
        .whereType<Map>()
        .map((m) => m.map((k, v) => MapEntry(k.toString(), v)))
        .toList();
  }

  void _reload() {
    setState(() {
      _future = _load();
    });
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;

    return Scaffold(
      appBar: AppBar(
        title: Text(widget.title),
        leading: IconButton(
          icon: const Icon(Icons.arrow_back),
          onPressed: () => context.go('/parametres'),
        ),
        actions: [
          IconButton(
            icon: const Icon(Icons.refresh),
            onPressed: _reload,
          ),
        ],
      ),
      body: Column(
        children: [
          if (widget.searchParam != null)
            Padding(
              padding: const EdgeInsets.fromLTRB(16, 12, 16, 4),
              child: TextField(
                decoration: InputDecoration(
                  hintText: 'Rechercher…',
                  prefixIcon: const Icon(Icons.search, size: 20),
                  border: const OutlineInputBorder(),
                  isDense: true,
                  contentPadding: const EdgeInsets.symmetric(
                      horizontal: 10, vertical: 12),
                  suffixIcon: _search.isEmpty
                      ? null
                      : IconButton(
                          icon: const Icon(Icons.close, size: 18),
                          onPressed: () {
                            setState(() => _search = '');
                            _reload();
                          },
                        ),
                ),
                onSubmitted: (v) {
                  setState(() => _search = v);
                  _reload();
                },
              ),
            ),
          Expanded(
            child: FutureBuilder<List<Map<String, dynamic>>>(
              future: _future,
              builder: (context, snap) {
                if (snap.connectionState == ConnectionState.waiting) {
                  return const Center(child: CircularProgressIndicator());
                }
                if (snap.hasError) {
                  return Padding(
                    padding: const EdgeInsets.all(20),
                    child: Column(
                      mainAxisAlignment: MainAxisAlignment.center,
                      children: [
                        Icon(Icons.error_outline,
                            size: 48,
                            color: cs.onSurface.withOpacity(0.35)),
                        const SizedBox(height: 10),
                        Text('Impossible de charger la liste.\n${snap.error}',
                            textAlign: TextAlign.center,
                            style: TextStyle(
                                fontSize: 13,
                                color: cs.onSurface.withOpacity(0.7))),
                        const SizedBox(height: 12),
                        FilledButton.tonalIcon(
                          icon: const Icon(Icons.refresh),
                          label: const Text('Réessayer'),
                          onPressed: _reload,
                        ),
                      ],
                    ),
                  );
                }
                final items = snap.data ?? const [];
                if (items.isEmpty) {
                  return Center(
                    child: Padding(
                      padding: const EdgeInsets.all(20),
                      child: Column(
                        mainAxisAlignment: MainAxisAlignment.center,
                        children: [
                          Icon(widget.icon,
                              size: 48,
                              color: cs.onSurface.withOpacity(0.25)),
                          const SizedBox(height: 10),
                          Text(widget.emptyHint,
                              style: TextStyle(
                                  color: cs.onSurface.withOpacity(0.6))),
                        ],
                      ),
                    ),
                  );
                }
                return RefreshIndicator(
                  onRefresh: () async => _reload(),
                  child: ListView.separated(
                    padding: const EdgeInsets.fromLTRB(16, 8, 16, 16),
                    itemCount: items.length,
                    separatorBuilder: (_, __) => const SizedBox(height: 8),
                    itemBuilder: (_, i) => widget.itemBuilder(items[i]),
                  ),
                );
              },
            ),
          ),
        ],
      ),
    );
  }
}

// ---- Item builders ---------------------------------------------------------

Widget _userItem(Map<String, dynamic> u) {
  final name = (u['name'] ?? '').toString().trim();
  final first = (u['first_name'] ?? '').toString().trim();
  final last = (u['last_name'] ?? '').toString().trim();
  final full = '$first $last'.trim();
  final label = full.isNotEmpty ? full : (name.isNotEmpty ? name : (u['email'] ?? '—').toString());
  final email = (u['email'] ?? '').toString();
  final role = (u['role'] ?? '').toString();
  final status = (u['status'] ?? '').toString();

  return _AdminCard(
    title: label,
    subtitle: email,
    icon: Icons.person_outline,
    trailing: _StatusChip(status: status),
    meta: role.isEmpty ? null : role,
  );
}

Widget _roleItem(Map<String, dynamic> r) {
  final name = (r['name'] ?? r['code'] ?? '—').toString();
  final code = (r['code'] ?? '').toString();
  final desc = (r['description'] ?? '').toString();
  final permCount = r['permissions_count'];
  return _AdminCard(
    title: name,
    subtitle: desc.isNotEmpty ? desc : code,
    icon: Icons.lock_outline,
    meta: permCount is int ? '$permCount permissions' : null,
  );
}

Widget _brandItem(Map<String, dynamic> b) {
  final name = (b['name'] ?? '—').toString();
  final models = b['models'];
  final count = models is List ? models.length : (b['models_count'] is int ? b['models_count'] as int : null);
  return _AdminCard(
    title: name,
    subtitle: count == null
        ? '—'
        : '$count modèle${count == 1 ? '' : 's'}',
    icon: Icons.directions_car_outlined,
  );
}

Widget _branchItem(Map<String, dynamic> b) {
  final name = (b['name'] ?? '—').toString();
  final code = (b['code'] ?? '').toString();
  final city = (b['city'] ?? '').toString();
  final phone = (b['phone'] ?? '').toString();
  final parts = <String>[
    if (city.isNotEmpty) city,
    if (phone.isNotEmpty) phone,
  ];
  return _AdminCard(
    title: name,
    subtitle: parts.isEmpty ? (code.isEmpty ? '—' : code) : parts.join(' · '),
    icon: Icons.business_outlined,
    meta: code.isEmpty ? null : code,
  );
}

class _AdminCard extends StatelessWidget {
  const _AdminCard({
    required this.title,
    required this.subtitle,
    required this.icon,
    this.trailing,
    this.meta,
  });
  final String title;
  final String subtitle;
  final IconData icon;
  final Widget? trailing;
  final String? meta;

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Container(
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: cs.surface,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: Theme.of(context).dividerColor),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.center,
        children: [
          Container(
            width: 40,
            height: 40,
            decoration: BoxDecoration(
              color: const Color(0xFFB8933F).withOpacity(0.12),
              borderRadius: BorderRadius.circular(10),
            ),
            alignment: Alignment.center,
            child: Icon(icon, color: const Color(0xFFB8933F), size: 20),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(title,
                    style: const TextStyle(
                        fontWeight: FontWeight.w900, fontSize: 14),
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis),
                const SizedBox(height: 2),
                Text(subtitle,
                    style: TextStyle(
                        fontSize: 12, color: cs.onSurface.withOpacity(0.65)),
                    maxLines: 2,
                    overflow: TextOverflow.ellipsis),
                if (meta != null) ...[
                  const SizedBox(height: 4),
                  Container(
                    padding: const EdgeInsets.symmetric(
                        horizontal: 8, vertical: 2),
                    decoration: BoxDecoration(
                      color: cs.onSurface.withOpacity(0.08),
                      borderRadius: BorderRadius.circular(6),
                    ),
                    child: Text(
                      meta!,
                      style: TextStyle(
                          fontSize: 10,
                          fontWeight: FontWeight.w700,
                          color: cs.onSurface.withOpacity(0.75)),
                    ),
                  ),
                ],
              ],
            ),
          ),
          if (trailing != null) ...[
            const SizedBox(width: 8),
            trailing!,
          ],
        ],
      ),
    );
  }
}

class _StatusChip extends StatelessWidget {
  const _StatusChip({required this.status});
  final String status;
  @override
  Widget build(BuildContext context) {
    Color bg;
    Color fg;
    String label;
    switch (status) {
      case 'active':
        bg = Colors.green.withOpacity(0.15);
        fg = Colors.green.shade800;
        label = 'Actif';
        break;
      case 'inactive':
        bg = Colors.grey.withOpacity(0.2);
        fg = Colors.grey.shade700;
        label = 'Inactif';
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
      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
      decoration: BoxDecoration(
        color: bg,
        borderRadius: BorderRadius.circular(6),
      ),
      child: Text(
        label,
        style: TextStyle(
            fontSize: 10, fontWeight: FontWeight.w900, color: fg),
      ),
    );
  }
}
