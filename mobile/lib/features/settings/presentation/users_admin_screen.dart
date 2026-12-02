import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../data/users_repo.dart';

/// Gestion des utilisateurs — liste + recherche + création. Chaque ligne
/// ouvre une fiche détail avec les actions (modifier, activer/désactiver,
/// supprimer). Mêmes endpoints et mêmes capacités que l'ERP web.
class UsersAdminScreen extends ConsumerStatefulWidget {
  const UsersAdminScreen({super.key});

  @override
  ConsumerState<UsersAdminScreen> createState() => _UsersAdminScreenState();
}

class _UsersAdminScreenState extends ConsumerState<UsersAdminScreen> {
  String _search = '';
  late Future<List<Map<String, dynamic>>> _future;

  @override
  void initState() {
    super.initState();
    _future = _load();
  }

  Future<List<Map<String, dynamic>>> _load() async =>
      ref.read(usersRepoProvider).list(search: _search);

  void _reload() => setState(() => _future = _load());

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Scaffold(
      appBar: AppBar(
        title: const Text('Utilisateurs'),
        leading: IconButton(
          icon: const Icon(Icons.arrow_back),
          onPressed: () => context.go('/parametres'),
        ),
        actions: [
          IconButton(icon: const Icon(Icons.refresh), onPressed: _reload),
        ],
      ),
      floatingActionButton: FloatingActionButton.extended(
        onPressed: () => context.go('/parametres/admin/users/new'),
        icon: const Icon(Icons.person_add_alt_1),
        label: const Text('Nouvel utilisateur'),
      ),
      body: Column(
        children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 12, 16, 4),
            child: TextField(
              decoration: InputDecoration(
                hintText: 'Rechercher (nom, email)…',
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
                  return Center(
                    child: Padding(
                      padding: const EdgeInsets.all(20),
                      child: Text('Erreur : ${snap.error}',
                          textAlign: TextAlign.center,
                          style: TextStyle(color: cs.onSurface.withOpacity(0.7))),
                    ),
                  );
                }
                final users = snap.data ?? const [];
                if (users.isEmpty) {
                  return Center(
                    child: Text('Aucun utilisateur.',
                        style: TextStyle(color: cs.onSurface.withOpacity(0.6))),
                  );
                }
                return RefreshIndicator(
                  onRefresh: () async => _reload(),
                  child: ListView.separated(
                    padding: const EdgeInsets.fromLTRB(16, 8, 16, 96),
                    itemCount: users.length,
                    separatorBuilder: (_, __) => const SizedBox(height: 8),
                    itemBuilder: (_, i) => _UserRow(
                      user: users[i],
                      onChanged: _reload,
                    ),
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

class _UserRow extends ConsumerWidget {
  const _UserRow({required this.user, required this.onChanged});
  final Map<String, dynamic> user;
  final VoidCallback onChanged;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final cs = Theme.of(context).colorScheme;
    final id = (user['id'] ?? '').toString();
    final first = (user['first_name'] ?? '').toString().trim();
    final last = (user['last_name'] ?? '').toString().trim();
    final name = '$first $last'.trim();
    final label = name.isNotEmpty
        ? name
        : ((user['name'] ?? user['email'] ?? '—').toString());
    final email = (user['email'] ?? '').toString();
    final role = (user['role'] ?? '').toString();
    final status = (user['status'] ?? '').toString();

    return InkWell(
      borderRadius: BorderRadius.circular(14),
      onTap: () => _openDetail(context, ref),
      child: Container(
        padding: const EdgeInsets.all(12),
        decoration: BoxDecoration(
          color: cs.surface,
          borderRadius: BorderRadius.circular(14),
          border: Border.all(color: Theme.of(context).dividerColor),
        ),
        child: Row(
          children: [
            CircleAvatar(
              radius: 20,
              backgroundColor: const Color(0xFFB8933F).withOpacity(0.15),
              child: Text(
                _initials(first, last, email),
                style: const TextStyle(
                    color: Color(0xFFB8933F), fontWeight: FontWeight.w900),
              ),
            ),
            const SizedBox(width: 12),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(label,
                      style: const TextStyle(
                          fontSize: 14, fontWeight: FontWeight.w900),
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis),
                  const SizedBox(height: 2),
                  Text(email,
                      style: TextStyle(
                          fontSize: 12,
                          color: cs.onSurface.withOpacity(0.65)),
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis),
                  if (role.isNotEmpty) ...[
                    const SizedBox(height: 4),
                    Container(
                      padding: const EdgeInsets.symmetric(
                          horizontal: 8, vertical: 2),
                      decoration: BoxDecoration(
                        color: cs.onSurface.withOpacity(0.08),
                        borderRadius: BorderRadius.circular(6),
                      ),
                      child: Text(role,
                          style: const TextStyle(
                              fontSize: 10, fontWeight: FontWeight.w800)),
                    ),
                  ],
                ],
              ),
            ),
            const SizedBox(width: 8),
            _StatusChip(status: status),
            const SizedBox(width: 4),
            Icon(Icons.chevron_right,
                color: cs.onSurface.withOpacity(0.35)),
          ],
        ),
      ),
    );
  }

  String _initials(String f, String l, String email) {
    final a = f.isNotEmpty
        ? f[0]
        : (email.isNotEmpty ? email[0] : '?');
    final b = l.isNotEmpty ? l[0] : '';
    return (a + b).toUpperCase();
  }

  void _openDetail(BuildContext context, WidgetRef ref) {
    showModalBottomSheet(
      context: context,
      isScrollControlled: true,
      backgroundColor: Theme.of(context).colorScheme.surface,
      shape: const RoundedRectangleBorder(
        borderRadius: BorderRadius.vertical(top: Radius.circular(18)),
      ),
      builder: (_) => _UserDetailSheet(user: user, onChanged: onChanged),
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
      child: Text(label,
          style: TextStyle(
              fontSize: 10, fontWeight: FontWeight.w900, color: fg)),
    );
  }
}

class _UserDetailSheet extends ConsumerStatefulWidget {
  const _UserDetailSheet({required this.user, required this.onChanged});
  final Map<String, dynamic> user;
  final VoidCallback onChanged;

  @override
  ConsumerState<_UserDetailSheet> createState() => _UserDetailSheetState();
}

class _UserDetailSheetState extends ConsumerState<_UserDetailSheet> {
  bool _busy = false;
  String? _error;

  Future<void> _run(Future<void> Function() action, String success) async {
    setState(() { _busy = true; _error = null; });
    try {
      await action();
      widget.onChanged();
      if (!mounted) return;
      Navigator.pop(context);
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(success)));
    } catch (e) {
      if (mounted) setState(() => _error = e.toString());
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final u = widget.user;
    final id = (u['id'] ?? '').toString();
    final first = (u['first_name'] ?? '').toString().trim();
    final last = (u['last_name'] ?? '').toString().trim();
    final name = '$first $last'.trim();
    final label = name.isNotEmpty
        ? name
        : ((u['name'] ?? u['email'] ?? '—').toString());
    final email = (u['email'] ?? '—').toString();
    final phone = (u['phone'] ?? '').toString();
    final role = (u['role'] ?? '').toString();
    final status = (u['status'] ?? '').toString();
    final locale = (u['locale'] ?? '').toString();
    final windowStart = (u['login_window_start'] ?? '').toString();
    final windowEnd = (u['login_window_end'] ?? '').toString();
    final branches = (u['branches'] as List?)
            ?.map((b) {
              final m = (b as Map).map((k, v) => MapEntry(k.toString(), v));
              return (m['name'] ?? m['code'] ?? '').toString();
            })
            .where((s) => s.isNotEmpty)
            .toList() ??
        const [];
    final isActive = status == 'active';

    return SafeArea(
      top: false,
      child: Padding(
        padding: const EdgeInsets.fromLTRB(16, 10, 16, 16),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Center(
              child: Container(
                width: 44,
                height: 4,
                decoration: BoxDecoration(
                  color: cs.onSurface.withOpacity(0.2),
                  borderRadius: BorderRadius.circular(2),
                ),
              ),
            ),
            const SizedBox(height: 14),
            Row(
              children: [
                CircleAvatar(
                  radius: 24,
                  backgroundColor:
                      const Color(0xFFB8933F).withOpacity(0.15),
                  child: Text(
                    _initials(first, last, email),
                    style: const TextStyle(
                        color: Color(0xFFB8933F),
                        fontWeight: FontWeight.w900,
                        fontSize: 16),
                  ),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(label,
                          style: const TextStyle(
                              fontSize: 17, fontWeight: FontWeight.w900)),
                      const SizedBox(height: 2),
                      Text(email,
                          style: TextStyle(
                              fontSize: 12,
                              color: cs.onSurface.withOpacity(0.65))),
                    ],
                  ),
                ),
                _StatusChip(status: status),
              ],
            ),
            const SizedBox(height: 14),
            _row('Téléphone', phone.isEmpty ? '—' : phone),
            if (role.isNotEmpty) _row('Rôle', role),
            if (locale.isNotEmpty) _row('Langue', locale),
            if (windowStart.isNotEmpty && windowEnd.isNotEmpty)
              _row('Plage de connexion', '$windowStart → $windowEnd'),
            if (branches.isNotEmpty)
              _row('Agences', branches.join(', ')),
            if (_error != null) ...[
              const SizedBox(height: 10),
              Container(
                padding: const EdgeInsets.all(10),
                decoration: BoxDecoration(
                  color: Colors.red.withOpacity(0.08),
                  borderRadius: BorderRadius.circular(8),
                ),
                child: Text(_error!,
                    style: const TextStyle(color: Colors.red, fontSize: 12)),
              ),
            ],
            const SizedBox(height: 16),
            Row(
              children: [
                Expanded(
                  child: OutlinedButton.icon(
                    onPressed: _busy
                        ? null
                        : () {
                            Navigator.pop(context);
                            context.go('/parametres/admin/users/$id');
                          },
                    icon: const Icon(Icons.edit_outlined),
                    label: const Text('Modifier'),
                  ),
                ),
                const SizedBox(width: 8),
                Expanded(
                  child: FilledButton.tonalIcon(
                    onPressed: _busy
                        ? null
                        : () => _run(
                              () async => isActive
                                  ? ref.read(usersRepoProvider).deactivate(id)
                                  : ref.read(usersRepoProvider).activate(id),
                              isActive ? 'Compte désactivé.' : 'Compte activé.',
                            ),
                    icon: Icon(isActive
                        ? Icons.pause_circle_outline
                        : Icons.play_circle_outline),
                    label: Text(isActive ? 'Désactiver' : 'Activer'),
                  ),
                ),
              ],
            ),
            const SizedBox(height: 8),
            OutlinedButton.icon(
              onPressed: _busy
                  ? null
                  : () async {
                      final ok = await showDialog<bool>(
                        context: context,
                        builder: (_) => AlertDialog(
                          title: const Text('Supprimer l\'utilisateur'),
                          content: Text(
                              'Cette action est définitive. Supprimer « $label » ?'),
                          actions: [
                            TextButton(
                              onPressed: () => Navigator.pop(context, false),
                              child: const Text('Annuler'),
                            ),
                            FilledButton(
                              style: FilledButton.styleFrom(
                                  backgroundColor: Colors.red),
                              onPressed: () => Navigator.pop(context, true),
                              child: const Text('Supprimer'),
                            ),
                          ],
                        ),
                      );
                      if (ok != true) return;
                      await _run(
                        () async => ref.read(usersRepoProvider).delete(id),
                        'Utilisateur supprimé.',
                      );
                    },
              style: OutlinedButton.styleFrom(
                foregroundColor: Colors.red,
                side: const BorderSide(color: Colors.red),
              ),
              icon: const Icon(Icons.delete_outline),
              label: const Text('Supprimer'),
            ),
          ],
        ),
      ),
    );
  }

  Widget _row(String label, String value) {
    final cs = Theme.of(context).colorScheme;
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 4),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          SizedBox(
            width: 130,
            child: Text(label,
                style: TextStyle(
                    fontSize: 12,
                    fontWeight: FontWeight.w700,
                    color: cs.onSurface.withOpacity(0.6))),
          ),
          Expanded(
            child: Text(value, style: const TextStyle(fontSize: 13)),
          ),
        ],
      ),
    );
  }

  String _initials(String f, String l, String email) {
    final a = f.isNotEmpty
        ? f[0]
        : (email.isNotEmpty ? email[0] : '?');
    final b = l.isNotEmpty ? l[0] : '';
    return (a + b).toUpperCase();
  }
}
