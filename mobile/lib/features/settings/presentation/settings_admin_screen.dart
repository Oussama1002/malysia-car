import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../data/admin_repo.dart';

/// Section Administration : dispatche vers l'écran spécialisé selon le
/// code (roles / vehicles / branches). Les utilisateurs ont leur propre
/// écran dédié dans users_admin_screen.dart.
class SettingsAdminScreen extends StatelessWidget {
  const SettingsAdminScreen({super.key, required this.code});
  final String code;

  @override
  Widget build(BuildContext context) {
    switch (code) {
      case 'roles':
        return const _RolesScreen();
      case 'vehicles':
        return const _BrandsScreen();
      case 'branches':
        return const _BranchesScreen();
    }
    return Scaffold(
      appBar: AppBar(title: const Text('Administration')),
      body: const Center(child: Text('Section inconnue.')),
    );
  }
}

// ---------------------------------------------------------------------------
// Rôles & permissions
// ---------------------------------------------------------------------------
class _RolesScreen extends ConsumerStatefulWidget {
  const _RolesScreen();
  @override
  ConsumerState<_RolesScreen> createState() => _RolesScreenState();
}

class _RolesScreenState extends ConsumerState<_RolesScreen> {
  late Future<List<Map<String, dynamic>>> _future;
  @override
  void initState() {
    super.initState();
    _future = ref.read(adminRepoProvider).listRoles();
  }

  void _reload() =>
      setState(() => _future = ref.read(adminRepoProvider).listRoles());

  Future<void> _openForm({Map<String, dynamic>? role}) async {
    final changed = await showModalBottomSheet<bool>(
      context: context,
      isScrollControlled: true,
      backgroundColor: Theme.of(context).colorScheme.surface,
      shape: const RoundedRectangleBorder(
          borderRadius: BorderRadius.vertical(top: Radius.circular(18))),
      builder: (_) => Padding(
        padding: EdgeInsets.only(
            bottom: MediaQuery.of(context).viewInsets.bottom),
        child: _RoleForm(role: role),
      ),
    );
    if (changed == true) _reload();
  }

  Future<void> _delete(Map<String, dynamic> role) async {
    final name = (role['name'] ?? role['code'] ?? '').toString();
    final ok = await showDialog<bool>(
      context: context,
      builder: (_) => AlertDialog(
        title: const Text('Supprimer le rôle'),
        content: Text('Supprimer « $name » ? Les comptes qui le portent '
            'perdront leurs accès.'),
        actions: [
          TextButton(
              onPressed: () => Navigator.pop(context, false),
              child: const Text('Annuler')),
          FilledButton(
            style: FilledButton.styleFrom(backgroundColor: Colors.red),
            onPressed: () => Navigator.pop(context, true),
            child: const Text('Supprimer'),
          ),
        ],
      ),
    );
    if (ok != true) return;
    try {
      await ref
          .read(adminRepoProvider)
          .deleteRole(role['id'].toString());
      _reload();
      if (mounted) {
        ScaffoldMessenger.of(context)
            .showSnackBar(const SnackBar(content: Text('Rôle supprimé.')));
      }
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context)
            .showSnackBar(SnackBar(content: Text('Erreur : $e')));
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Scaffold(
      appBar: AppBar(
        title: const Text('Rôles & permissions'),
        leading: IconButton(
          icon: const Icon(Icons.arrow_back),
          onPressed: () => context.go('/parametres'),
        ),
        actions: [
          IconButton(icon: const Icon(Icons.refresh), onPressed: _reload),
        ],
      ),
      floatingActionButton: FloatingActionButton.extended(
        onPressed: () => _openForm(),
        icon: const Icon(Icons.add),
        label: const Text('Nouveau rôle'),
      ),
      body: FutureBuilder<List<Map<String, dynamic>>>(
        future: _future,
        builder: (context, snap) {
          if (snap.connectionState == ConnectionState.waiting) {
            return const Center(child: CircularProgressIndicator());
          }
          if (snap.hasError) {
            return Center(child: Text('Erreur : ${snap.error}'));
          }
          final rows = snap.data ?? const [];
          if (rows.isEmpty) {
            return const Center(child: Text('Aucun rôle.'));
          }
          return RefreshIndicator(
            onRefresh: () async => _reload(),
            child: ListView.separated(
              padding: const EdgeInsets.fromLTRB(16, 16, 16, 96),
              itemCount: rows.length,
              separatorBuilder: (_, __) => const SizedBox(height: 8),
              itemBuilder: (_, i) {
                final r = rows[i];
                final name = (r['name'] ?? r['code'] ?? '—').toString();
                final code = (r['code'] ?? '').toString();
                final desc = (r['description'] ?? '').toString();
                final active = r['is_active'] != false;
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
                        width: 40,
                        height: 40,
                        decoration: BoxDecoration(
                          color: const Color(0xFFB8933F).withOpacity(0.12),
                          borderRadius: BorderRadius.circular(10),
                        ),
                        alignment: Alignment.center,
                        child: const Icon(Icons.lock_outline,
                            color: Color(0xFFB8933F), size: 20),
                      ),
                      const SizedBox(width: 12),
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Row(children: [
                              Expanded(
                                child: Text(name,
                                    style: const TextStyle(
                                        fontWeight: FontWeight.w900,
                                        fontSize: 14)),
                              ),
                              if (!active)
                                Container(
                                  padding: const EdgeInsets.symmetric(
                                      horizontal: 6, vertical: 2),
                                  decoration: BoxDecoration(
                                    color: Colors.grey.withOpacity(0.2),
                                    borderRadius: BorderRadius.circular(6),
                                  ),
                                  child: const Text('Inactif',
                                      style: TextStyle(
                                          fontSize: 10,
                                          fontWeight: FontWeight.w900)),
                                ),
                            ]),
                            const SizedBox(height: 2),
                            Text(
                              desc.isNotEmpty ? desc : code,
                              style: TextStyle(
                                  fontSize: 12,
                                  color: cs.onSurface.withOpacity(0.6)),
                            ),
                          ],
                        ),
                      ),
                      PopupMenuButton<String>(
                        onSelected: (v) {
                          if (v == 'edit') _openForm(role: r);
                          if (v == 'delete') _delete(r);
                        },
                        itemBuilder: (_) => const [
                          PopupMenuItem(
                              value: 'edit',
                              child: ListTile(
                                  dense: true,
                                  leading: Icon(Icons.edit_outlined),
                                  title: Text('Modifier'))),
                          PopupMenuItem(
                              value: 'delete',
                              child: ListTile(
                                  dense: true,
                                  leading: Icon(Icons.delete_outline,
                                      color: Colors.red),
                                  title: Text('Supprimer',
                                      style: TextStyle(color: Colors.red)))),
                        ],
                      ),
                    ],
                  ),
                );
              },
            ),
          );
        },
      ),
    );
  }
}

class _RoleForm extends ConsumerStatefulWidget {
  const _RoleForm({this.role});
  final Map<String, dynamic>? role;
  @override
  ConsumerState<_RoleForm> createState() => _RoleFormState();
}

class _RoleFormState extends ConsumerState<_RoleForm> {
  final _formKey = GlobalKey<FormState>();
  final _code = TextEditingController();
  final _name = TextEditingController();
  final _desc = TextEditingController();
  bool _active = true;
  bool _saving = false;
  String? _error;

  bool get _isEdit => widget.role != null;

  @override
  void initState() {
    super.initState();
    if (_isEdit) {
      _code.text = (widget.role!['code'] ?? '').toString();
      _name.text = (widget.role!['name'] ?? '').toString();
      _desc.text = (widget.role!['description'] ?? '').toString();
      _active = widget.role!['is_active'] != false;
    }
  }

  @override
  void dispose() {
    _code.dispose();
    _name.dispose();
    _desc.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (!(_formKey.currentState?.validate() ?? false)) return;
    setState(() { _saving = true; _error = null; });
    try {
      final payload = {
        'code': _code.text.trim(),
        'name': _name.text.trim(),
        'description': _desc.text.trim(),
        'is_active': _active,
      };
      final repo = ref.read(adminRepoProvider);
      if (_isEdit) {
        await repo.updateRole(widget.role!['id'].toString(), payload);
      } else {
        await repo.createRole(payload);
      }
      if (mounted) Navigator.pop(context, true);
    } catch (e) {
      setState(() => _error = e.toString());
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.fromLTRB(16, 16, 16, 20),
      child: Form(
        key: _formKey,
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text(_isEdit ? 'Modifier le rôle' : 'Nouveau rôle',
                style: const TextStyle(
                    fontSize: 17, fontWeight: FontWeight.w900)),
            const SizedBox(height: 14),
            if (_error != null) ...[
              Container(
                padding: const EdgeInsets.all(10),
                decoration: BoxDecoration(
                  color: Colors.red.withOpacity(0.08),
                  borderRadius: BorderRadius.circular(8),
                ),
                child: Text(_error!,
                    style: const TextStyle(color: Colors.red, fontSize: 12)),
              ),
              const SizedBox(height: 10),
            ],
            TextFormField(
              controller: _code,
              enabled: !_isEdit,
              decoration: const InputDecoration(
                  labelText: 'Code', border: OutlineInputBorder(), isDense: true),
              validator: (v) =>
                  (v == null || v.trim().isEmpty) ? 'Requis' : null,
            ),
            const SizedBox(height: 10),
            TextFormField(
              controller: _name,
              decoration: const InputDecoration(
                  labelText: 'Nom',
                  border: OutlineInputBorder(),
                  isDense: true),
              validator: (v) =>
                  (v == null || v.trim().isEmpty) ? 'Requis' : null,
            ),
            const SizedBox(height: 10),
            TextFormField(
              controller: _desc,
              maxLines: 2,
              decoration: const InputDecoration(
                  labelText: 'Description',
                  border: OutlineInputBorder(),
                  isDense: true),
            ),
            SwitchListTile(
              contentPadding: EdgeInsets.zero,
              value: _active,
              onChanged: (v) => setState(() => _active = v),
              title: const Text('Actif'),
            ),
            const SizedBox(height: 4),
            FilledButton.icon(
              onPressed: _saving ? null : _submit,
              icon: _saving
                  ? const SizedBox(
                      width: 18,
                      height: 18,
                      child: CircularProgressIndicator(
                          strokeWidth: 2, color: Colors.white))
                  : const Icon(Icons.save_outlined),
              label: Text(_saving
                  ? 'Enregistrement…'
                  : (_isEdit ? 'Mettre à jour' : 'Créer')),
              style: FilledButton.styleFrom(
                  minimumSize: const Size.fromHeight(50)),
            ),
          ],
        ),
      ),
    );
  }
}

// ---------------------------------------------------------------------------
// Agences (branches)
// ---------------------------------------------------------------------------
class _BranchesScreen extends ConsumerStatefulWidget {
  const _BranchesScreen();
  @override
  ConsumerState<_BranchesScreen> createState() => _BranchesScreenState();
}

class _BranchesScreenState extends ConsumerState<_BranchesScreen> {
  late Future<List<Map<String, dynamic>>> _future;

  @override
  void initState() {
    super.initState();
    _future = ref.read(adminRepoProvider).listBranches();
  }

  void _reload() =>
      setState(() => _future = ref.read(adminRepoProvider).listBranches());

  Future<void> _openForm({Map<String, dynamic>? branch}) async {
    final changed = await showModalBottomSheet<bool>(
      context: context,
      isScrollControlled: true,
      backgroundColor: Theme.of(context).colorScheme.surface,
      shape: const RoundedRectangleBorder(
          borderRadius: BorderRadius.vertical(top: Radius.circular(18))),
      builder: (_) => Padding(
        padding: EdgeInsets.only(
            bottom: MediaQuery.of(context).viewInsets.bottom),
        child: _BranchForm(branch: branch),
      ),
    );
    if (changed == true) _reload();
  }

  Future<void> _delete(Map<String, dynamic> b) async {
    final name = (b['name'] ?? '').toString();
    final ok = await showDialog<bool>(
      context: context,
      builder: (_) => AlertDialog(
        title: const Text('Supprimer l\'agence'),
        content: Text('Supprimer « $name » ? Les utilisateurs rattachés '
            'devront être réassignés.'),
        actions: [
          TextButton(
              onPressed: () => Navigator.pop(context, false),
              child: const Text('Annuler')),
          FilledButton(
            style: FilledButton.styleFrom(backgroundColor: Colors.red),
            onPressed: () => Navigator.pop(context, true),
            child: const Text('Supprimer'),
          ),
        ],
      ),
    );
    if (ok != true) return;
    try {
      await ref.read(adminRepoProvider).deleteBranch(b['id'].toString());
      _reload();
      if (mounted) {
        ScaffoldMessenger.of(context)
            .showSnackBar(const SnackBar(content: Text('Agence supprimée.')));
      }
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context)
            .showSnackBar(SnackBar(content: Text('Erreur : $e')));
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Scaffold(
      appBar: AppBar(
        title: const Text('Agences'),
        leading: IconButton(
            icon: const Icon(Icons.arrow_back),
            onPressed: () => context.go('/parametres')),
        actions: [
          IconButton(icon: const Icon(Icons.refresh), onPressed: _reload),
        ],
      ),
      floatingActionButton: FloatingActionButton.extended(
        onPressed: () => _openForm(),
        icon: const Icon(Icons.add_business_outlined),
        label: const Text('Nouvelle agence'),
      ),
      body: FutureBuilder<List<Map<String, dynamic>>>(
        future: _future,
        builder: (context, snap) {
          if (snap.connectionState == ConnectionState.waiting) {
            return const Center(child: CircularProgressIndicator());
          }
          if (snap.hasError) {
            return Center(child: Text('Erreur : ${snap.error}'));
          }
          final rows = snap.data ?? const [];
          if (rows.isEmpty) {
            return const Center(child: Text('Aucune agence.'));
          }
          return RefreshIndicator(
            onRefresh: () async => _reload(),
            child: ListView.separated(
              padding: const EdgeInsets.fromLTRB(16, 16, 16, 96),
              itemCount: rows.length,
              separatorBuilder: (_, __) => const SizedBox(height: 8),
              itemBuilder: (_, i) {
                final b = rows[i];
                final name = (b['name'] ?? '—').toString();
                final code = (b['code'] ?? '').toString();
                final city = (b['city'] ?? '').toString();
                final phone = (b['phone'] ?? '').toString();
                final active = b['is_active'] != false;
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
                        width: 40,
                        height: 40,
                        decoration: BoxDecoration(
                          color: const Color(0xFFB8933F).withOpacity(0.12),
                          borderRadius: BorderRadius.circular(10),
                        ),
                        alignment: Alignment.center,
                        child: const Icon(Icons.business_outlined,
                            color: Color(0xFFB8933F), size: 20),
                      ),
                      const SizedBox(width: 12),
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Row(children: [
                              Expanded(
                                child: Text(name,
                                    style: const TextStyle(
                                        fontWeight: FontWeight.w900,
                                        fontSize: 14)),
                              ),
                              if (!active)
                                Container(
                                  padding: const EdgeInsets.symmetric(
                                      horizontal: 6, vertical: 2),
                                  decoration: BoxDecoration(
                                    color: Colors.grey.withOpacity(0.2),
                                    borderRadius: BorderRadius.circular(6),
                                  ),
                                  child: const Text('Inactif',
                                      style: TextStyle(
                                          fontSize: 10,
                                          fontWeight: FontWeight.w900)),
                                ),
                            ]),
                            const SizedBox(height: 2),
                            Text(
                              [
                                if (code.isNotEmpty) code,
                                if (city.isNotEmpty) city,
                                if (phone.isNotEmpty) phone,
                              ].join(' · '),
                              style: TextStyle(
                                  fontSize: 12,
                                  color: cs.onSurface.withOpacity(0.6)),
                            ),
                          ],
                        ),
                      ),
                      PopupMenuButton<String>(
                        onSelected: (v) {
                          if (v == 'edit') _openForm(branch: b);
                          if (v == 'delete') _delete(b);
                        },
                        itemBuilder: (_) => const [
                          PopupMenuItem(
                              value: 'edit',
                              child: ListTile(
                                  dense: true,
                                  leading: Icon(Icons.edit_outlined),
                                  title: Text('Modifier'))),
                          PopupMenuItem(
                              value: 'delete',
                              child: ListTile(
                                  dense: true,
                                  leading: Icon(Icons.delete_outline,
                                      color: Colors.red),
                                  title: Text('Supprimer',
                                      style: TextStyle(color: Colors.red)))),
                        ],
                      ),
                    ],
                  ),
                );
              },
            ),
          );
        },
      ),
    );
  }
}

class _BranchForm extends ConsumerStatefulWidget {
  const _BranchForm({this.branch});
  final Map<String, dynamic>? branch;
  @override
  ConsumerState<_BranchForm> createState() => _BranchFormState();
}

class _BranchFormState extends ConsumerState<_BranchForm> {
  final _formKey = GlobalKey<FormState>();
  final _code = TextEditingController();
  final _name = TextEditingController();
  final _city = TextEditingController();
  final _phone = TextEditingController();
  final _email = TextEditingController();
  bool _active = true;
  bool _saving = false;
  String? _error;

  bool get _isEdit => widget.branch != null;

  @override
  void initState() {
    super.initState();
    if (_isEdit) {
      _code.text = (widget.branch!['code'] ?? '').toString();
      _name.text = (widget.branch!['name'] ?? '').toString();
      _city.text = (widget.branch!['city'] ?? '').toString();
      _phone.text = (widget.branch!['phone'] ?? '').toString();
      _email.text = (widget.branch!['email'] ?? '').toString();
      _active = widget.branch!['is_active'] != false;
    }
  }

  @override
  void dispose() {
    for (final c in [_code, _name, _city, _phone, _email]) c.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (!(_formKey.currentState?.validate() ?? false)) return;
    setState(() { _saving = true; _error = null; });
    try {
      final payload = {
        'code': _code.text.trim(),
        'name': _name.text.trim(),
        if (_city.text.trim().isNotEmpty) 'city': _city.text.trim(),
        if (_phone.text.trim().isNotEmpty) 'phone': _phone.text.trim(),
        if (_email.text.trim().isNotEmpty) 'email': _email.text.trim(),
        'is_active': _active,
      };
      final repo = ref.read(adminRepoProvider);
      if (_isEdit) {
        await repo.updateBranch(widget.branch!['id'].toString(), payload);
      } else {
        await repo.createBranch(payload);
      }
      if (mounted) Navigator.pop(context, true);
    } catch (e) {
      setState(() => _error = e.toString());
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.fromLTRB(16, 16, 16, 20),
      child: Form(
        key: _formKey,
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text(_isEdit ? 'Modifier l\'agence' : 'Nouvelle agence',
                style: const TextStyle(
                    fontSize: 17, fontWeight: FontWeight.w900)),
            const SizedBox(height: 14),
            if (_error != null) ...[
              Container(
                padding: const EdgeInsets.all(10),
                decoration: BoxDecoration(
                  color: Colors.red.withOpacity(0.08),
                  borderRadius: BorderRadius.circular(8),
                ),
                child: Text(_error!,
                    style: const TextStyle(color: Colors.red, fontSize: 12)),
              ),
              const SizedBox(height: 10),
            ],
            Row(
              children: [
                Expanded(
                  child: TextFormField(
                    controller: _code,
                    decoration: const InputDecoration(
                        labelText: 'Code',
                        border: OutlineInputBorder(),
                        isDense: true),
                    validator: (v) =>
                        (v == null || v.trim().isEmpty) ? 'Requis' : null,
                  ),
                ),
                const SizedBox(width: 8),
                Expanded(
                  flex: 2,
                  child: TextFormField(
                    controller: _name,
                    decoration: const InputDecoration(
                        labelText: 'Nom',
                        border: OutlineInputBorder(),
                        isDense: true),
                    validator: (v) =>
                        (v == null || v.trim().isEmpty) ? 'Requis' : null,
                  ),
                ),
              ],
            ),
            const SizedBox(height: 10),
            TextFormField(
              controller: _city,
              decoration: const InputDecoration(
                  labelText: 'Ville',
                  border: OutlineInputBorder(),
                  isDense: true),
            ),
            const SizedBox(height: 10),
            Row(
              children: [
                Expanded(
                  child: TextFormField(
                    controller: _phone,
                    keyboardType: TextInputType.phone,
                    decoration: const InputDecoration(
                        labelText: 'Téléphone',
                        border: OutlineInputBorder(),
                        isDense: true),
                  ),
                ),
                const SizedBox(width: 8),
                Expanded(
                  child: TextFormField(
                    controller: _email,
                    keyboardType: TextInputType.emailAddress,
                    decoration: const InputDecoration(
                        labelText: 'E-mail',
                        border: OutlineInputBorder(),
                        isDense: true),
                  ),
                ),
              ],
            ),
            SwitchListTile(
              contentPadding: EdgeInsets.zero,
              value: _active,
              onChanged: (v) => setState(() => _active = v),
              title: const Text('Actif'),
            ),
            FilledButton.icon(
              onPressed: _saving ? null : _submit,
              icon: _saving
                  ? const SizedBox(
                      width: 18,
                      height: 18,
                      child: CircularProgressIndicator(
                          strokeWidth: 2, color: Colors.white))
                  : const Icon(Icons.save_outlined),
              label: Text(_saving
                  ? 'Enregistrement…'
                  : (_isEdit ? 'Mettre à jour' : 'Créer')),
              style: FilledButton.styleFrom(
                  minimumSize: const Size.fromHeight(50)),
            ),
          ],
        ),
      ),
    );
  }
}

// ---------------------------------------------------------------------------
// Véhicules — marques & modèles
// ---------------------------------------------------------------------------
class _BrandsScreen extends ConsumerStatefulWidget {
  const _BrandsScreen();
  @override
  ConsumerState<_BrandsScreen> createState() => _BrandsScreenState();
}

class _BrandsScreenState extends ConsumerState<_BrandsScreen> {
  late Future<List<Map<String, dynamic>>> _future;

  @override
  void initState() {
    super.initState();
    _future = ref.read(adminRepoProvider).listBrands();
  }

  void _reload() =>
      setState(() => _future = ref.read(adminRepoProvider).listBrands());

  Future<void> _promptName({
    required String title,
    required String label,
    required Future<void> Function(String) onSubmit,
  }) async {
    final ctrl = TextEditingController();
    final ok = await showDialog<bool>(
      context: context,
      builder: (_) => AlertDialog(
        title: Text(title),
        content: TextField(
          controller: ctrl,
          autofocus: true,
          decoration: InputDecoration(labelText: label),
        ),
        actions: [
          TextButton(
              onPressed: () => Navigator.pop(context, false),
              child: const Text('Annuler')),
          FilledButton(
              onPressed: () => Navigator.pop(context, true),
              child: const Text('Créer')),
        ],
      ),
    );
    if (ok == true && ctrl.text.trim().isNotEmpty) {
      try {
        await onSubmit(ctrl.text.trim());
        _reload();
      } catch (e) {
        if (mounted) {
          ScaffoldMessenger.of(context)
              .showSnackBar(SnackBar(content: Text('Erreur : $e')));
        }
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Scaffold(
      appBar: AppBar(
        title: const Text('Véhicules'),
        leading: IconButton(
            icon: const Icon(Icons.arrow_back),
            onPressed: () => context.go('/parametres')),
        actions: [
          IconButton(icon: const Icon(Icons.refresh), onPressed: _reload),
        ],
      ),
      floatingActionButton: FloatingActionButton.extended(
        onPressed: () => _promptName(
          title: 'Nouvelle marque',
          label: 'Nom de la marque',
          onSubmit: (name) =>
              ref.read(adminRepoProvider).createBrand(name).then((_) {}),
        ),
        icon: const Icon(Icons.add),
        label: const Text('Marque'),
      ),
      body: FutureBuilder<List<Map<String, dynamic>>>(
        future: _future,
        builder: (context, snap) {
          if (snap.connectionState == ConnectionState.waiting) {
            return const Center(child: CircularProgressIndicator());
          }
          if (snap.hasError) {
            return Center(child: Text('Erreur : ${snap.error}'));
          }
          final rows = snap.data ?? const [];
          if (rows.isEmpty) {
            return const Center(child: Text('Aucune marque.'));
          }
          return RefreshIndicator(
            onRefresh: () async => _reload(),
            child: ListView.separated(
              padding: const EdgeInsets.fromLTRB(16, 16, 16, 96),
              itemCount: rows.length,
              separatorBuilder: (_, __) => const SizedBox(height: 10),
              itemBuilder: (_, i) {
                final brand = rows[i];
                final brandId = (brand['id'] ?? '').toString();
                final name = (brand['name'] ?? '—').toString();
                final models = (brand['models'] as List?) ?? const [];
                return Container(
                  decoration: BoxDecoration(
                    color: cs.surface,
                    borderRadius: BorderRadius.circular(14),
                    border: Border.all(color: Theme.of(context).dividerColor),
                  ),
                  child: ExpansionTile(
                    tilePadding:
                        const EdgeInsets.symmetric(horizontal: 14, vertical: 2),
                    childrenPadding:
                        const EdgeInsets.fromLTRB(14, 0, 14, 10),
                    leading: Container(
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
                    title: Text(name,
                        style: const TextStyle(
                            fontWeight: FontWeight.w900, fontSize: 14)),
                    subtitle: Text(
                      '${models.length} modèle${models.length == 1 ? '' : 's'}',
                      style: TextStyle(
                          fontSize: 12,
                          color: cs.onSurface.withOpacity(0.6)),
                    ),
                    children: [
                      if (models.isEmpty)
                        Padding(
                          padding: const EdgeInsets.symmetric(vertical: 6),
                          child: Text(
                            'Aucun modèle pour cette marque.',
                            style: TextStyle(
                                fontSize: 12,
                                color: cs.onSurface.withOpacity(0.5)),
                          ),
                        ),
                      for (final m in models.whereType<Map>())
                        ListTile(
                          dense: true,
                          contentPadding: EdgeInsets.zero,
                          leading: const Icon(Icons.circle, size: 6),
                          title: Text(m['name']?.toString() ?? '—',
                              style: const TextStyle(fontSize: 13)),
                        ),
                      const SizedBox(height: 4),
                      OutlinedButton.icon(
                        onPressed: () => _promptName(
                          title: 'Ajouter un modèle',
                          label: 'Nom du modèle',
                          onSubmit: (name) => ref
                              .read(adminRepoProvider)
                              .createModel(brandId, name)
                              .then((_) {}),
                        ),
                        icon: const Icon(Icons.add, size: 16),
                        label: const Text('Ajouter un modèle'),
                      ),
                    ],
                  ),
                );
              },
            ),
          );
        },
      ),
    );
  }
}
