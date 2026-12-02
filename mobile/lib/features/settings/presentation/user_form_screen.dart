import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../data/users_repo.dart';

/// Formulaire mobile de création / édition d'utilisateur. Mêmes champs que
/// le web : prénom, nom, email, téléphone, mot de passe (optionnel en
/// édition), langue, statut, rôles (multi), agences (multi + principale),
/// plage de connexion autorisée.
class UserFormScreen extends ConsumerStatefulWidget {
  const UserFormScreen({super.key, this.userId});
  final String? userId;

  @override
  ConsumerState<UserFormScreen> createState() => _UserFormScreenState();
}

class _UserFormScreenState extends ConsumerState<UserFormScreen> {
  final _formKey = GlobalKey<FormState>();
  final _firstName = TextEditingController();
  final _lastName = TextEditingController();
  final _email = TextEditingController();
  final _phone = TextEditingController();
  final _password = TextEditingController();
  final _loginStart = TextEditingController();
  final _loginEnd = TextEditingController();
  String _locale = 'fr';
  String _status = 'active';
  final Set<int> _roleIds = {};
  final Set<String> _branchIds = {};
  String? _primaryBranchId;

  bool _loading = true;
  bool _saving = false;
  String? _error;

  List<Map<String, dynamic>> _roles = [];
  List<Map<String, dynamic>> _branches = [];

  bool get _isEdit => widget.userId != null;

  @override
  void initState() {
    super.initState();
    _bootstrap();
  }

  @override
  void dispose() {
    for (final c in [_firstName, _lastName, _email, _phone, _password, _loginStart, _loginEnd]) {
      c.dispose();
    }
    super.dispose();
  }

  Future<void> _bootstrap() async {
    try {
      final repo = ref.read(usersRepoProvider);
      final roles = await repo.listRoles();
      final branches = await repo.listBranches();
      _roles = roles.where((r) => r['is_active'] != false).toList();
      _branches = branches;
      if (_isEdit) {
        final u = await repo.get(widget.userId!);
        _firstName.text = (u['first_name'] ?? '').toString();
        _lastName.text = (u['last_name'] ?? '').toString();
        _email.text = (u['email'] ?? '').toString();
        _phone.text = (u['phone'] ?? '').toString();
        _locale = (u['locale'] ?? 'fr').toString();
        _status = (u['status'] ?? 'active').toString();
        _loginStart.text = (u['login_window_start'] ?? '').toString();
        _loginEnd.text = (u['login_window_end'] ?? '').toString();
        final uRoles = (u['roles'] as List?) ?? const [];
        for (final r in uRoles) {
          if (r is Map && r['id'] is int) _roleIds.add(r['id'] as int);
        }
        final uBranches = (u['branches'] as List?) ?? const [];
        for (final b in uBranches) {
          if (b is Map) {
            final id = b['id']?.toString();
            if (id != null) _branchIds.add(id);
            if (b['is_primary'] == true) _primaryBranchId = id;
          }
        }
      }
    } catch (e) {
      _error = e.toString();
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _pickTime(TextEditingController ctrl) async {
    final now = TimeOfDay.now();
    TimeOfDay initial = now;
    if (ctrl.text.isNotEmpty) {
      final parts = ctrl.text.split(':');
      if (parts.length >= 2) {
        initial = TimeOfDay(
            hour: int.tryParse(parts[0]) ?? now.hour,
            minute: int.tryParse(parts[1]) ?? now.minute);
      }
    }
    final picked = await showTimePicker(
        context: context, initialTime: initial);
    if (picked != null) {
      ctrl.text =
          '${picked.hour.toString().padLeft(2, '0')}:${picked.minute.toString().padLeft(2, '0')}';
      setState(() {});
    }
  }

  Future<void> _submit() async {
    if (!(_formKey.currentState?.validate() ?? false)) return;
    if (_roleIds.isEmpty) {
      setState(() => _error = 'Sélectionnez au moins un rôle.');
      return;
    }
    if (_branchIds.isEmpty) {
      setState(() => _error = 'Sélectionnez au moins une agence.');
      return;
    }
    final startFilled = _loginStart.text.trim().isNotEmpty;
    final endFilled = _loginEnd.text.trim().isNotEmpty;
    if (startFilled != endFilled) {
      setState(() => _error =
          'Renseignez le début ET la fin de la plage de connexion, ou laissez les deux vides.');
      return;
    }
    setState(() { _saving = true; _error = null; });
    try {
      final payload = <String, dynamic>{
        'email': _email.text.trim(),
        'first_name': _firstName.text.trim(),
        'last_name': _lastName.text.trim(),
        if (_phone.text.trim().isNotEmpty) 'phone': _phone.text.trim(),
        'locale': _locale,
        'status': _status,
        'role_ids': _roleIds.toList(),
        'branch_ids': _branchIds.toList(),
        'primary_branch_id': _primaryBranchId ?? _branchIds.first,
        'login_window_start': startFilled ? _loginStart.text.trim() : null,
        'login_window_end': endFilled ? _loginEnd.text.trim() : null,
      };
      if (!_isEdit || _password.text.isNotEmpty) {
        payload['password'] = _password.text;
      }
      final repo = ref.read(usersRepoProvider);
      if (_isEdit) {
        await repo.update(widget.userId!, payload);
      } else {
        await repo.create(payload);
      }
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text(_isEdit ? 'Utilisateur mis à jour.' : 'Utilisateur créé.')),
      );
      context.go('/parametres/admin/users');
    } catch (e) {
      setState(() => _error = e.toString());
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: Text(_isEdit ? 'Modifier l\'utilisateur' : 'Nouvel utilisateur'),
        leading: IconButton(
          icon: const Icon(Icons.arrow_back),
          onPressed: () => context.go('/parametres/admin/users'),
        ),
      ),
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : Form(
              key: _formKey,
              child: ListView(
                padding: const EdgeInsets.all(16),
                children: [
                  if (_error != null) ...[
                    Container(
                      padding: const EdgeInsets.all(12),
                      decoration: BoxDecoration(
                        color: Colors.red.withOpacity(0.08),
                        borderRadius: BorderRadius.circular(10),
                      ),
                      child: Text(_error!,
                          style: const TextStyle(color: Colors.red)),
                    ),
                    const SizedBox(height: 12),
                  ],
                  Row(
                    children: [
                      Expanded(child: _text(_firstName, 'Prénom', required: true)),
                      const SizedBox(width: 8),
                      Expanded(child: _text(_lastName, 'Nom', required: true)),
                    ],
                  ),
                  const SizedBox(height: 10),
                  _text(_email, 'E-mail',
                      required: true, keyboard: TextInputType.emailAddress),
                  const SizedBox(height: 10),
                  Row(
                    children: [
                      Expanded(child: _text(_phone, 'Téléphone')),
                      const SizedBox(width: 8),
                      Expanded(
                        child: _text(
                          _password,
                          _isEdit ? 'Mot de passe (vide = inchangé)' : 'Mot de passe',
                          required: !_isEdit,
                          obscure: true,
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 10),
                  Row(
                    children: [
                      Expanded(
                        child: DropdownButtonFormField<String>(
                          value: _locale,
                          decoration: const InputDecoration(
                              labelText: 'Langue',
                              border: OutlineInputBorder(),
                              isDense: true),
                          items: const [
                            DropdownMenuItem(value: 'fr', child: Text('Français')),
                            DropdownMenuItem(value: 'en', child: Text('English')),
                            DropdownMenuItem(value: 'ar', child: Text('العربية')),
                          ],
                          onChanged: (v) => setState(() => _locale = v ?? 'fr'),
                        ),
                      ),
                      const SizedBox(width: 8),
                      Expanded(
                        child: DropdownButtonFormField<String>(
                          value: _status,
                          decoration: const InputDecoration(
                              labelText: 'Statut',
                              border: OutlineInputBorder(),
                              isDense: true),
                          items: const [
                            DropdownMenuItem(value: 'active', child: Text('Actif')),
                            DropdownMenuItem(value: 'inactive', child: Text('Inactif')),
                            DropdownMenuItem(value: 'suspended', child: Text('Suspendu')),
                          ],
                          onChanged: (v) => setState(() => _status = v ?? 'active'),
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 16),
                  _sectionHeader('Plage de connexion autorisée'),
                  const SizedBox(height: 4),
                  Text(
                    'En dehors de cette plage, la connexion est bloquée et requiert une validation administrateur. Laissez les deux champs vides pour autoriser 24h/24.',
                    style: TextStyle(
                        fontSize: 12,
                        color: Theme.of(context).colorScheme.onSurface.withOpacity(0.65)),
                  ),
                  const SizedBox(height: 8),
                  Row(
                    children: [
                      Expanded(child: _timeField(_loginStart, 'Début')),
                      const SizedBox(width: 8),
                      Expanded(child: _timeField(_loginEnd, 'Fin')),
                    ],
                  ),
                  const SizedBox(height: 16),
                  _sectionHeader('Rôles'),
                  const SizedBox(height: 8),
                  Wrap(
                    spacing: 6,
                    runSpacing: 6,
                    children: _roles.map((r) {
                      final id = r['id'] as int?;
                      if (id == null) return const SizedBox.shrink();
                      final name = (r['name'] ?? r['code'] ?? '').toString();
                      final on = _roleIds.contains(id);
                      return FilterChip(
                        label: Text(name),
                        selected: on,
                        onSelected: (v) => setState(() {
                          if (v) {
                            _roleIds.add(id);
                          } else {
                            _roleIds.remove(id);
                          }
                        }),
                      );
                    }).toList(),
                  ),
                  const SizedBox(height: 16),
                  _sectionHeader('Agences'),
                  const SizedBox(height: 8),
                  for (final b in _branches)
                    _branchRow(b),
                  const SizedBox(height: 24),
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
                      minimumSize: const Size.fromHeight(52),
                    ),
                  ),
                ],
              ),
            ),
    );
  }

  Widget _text(TextEditingController c, String label,
      {bool required = false, bool obscure = false, TextInputType? keyboard}) {
    return TextFormField(
      controller: c,
      obscureText: obscure,
      keyboardType: keyboard,
      decoration: InputDecoration(
        labelText: label,
        border: const OutlineInputBorder(),
        isDense: true,
      ),
      validator: (v) => required && (v == null || v.trim().isEmpty)
          ? 'Requis'
          : null,
    );
  }

  Widget _timeField(TextEditingController c, String label) {
    return TextFormField(
      controller: c,
      readOnly: true,
      onTap: () => _pickTime(c),
      decoration: InputDecoration(
        labelText: label,
        border: const OutlineInputBorder(),
        isDense: true,
        suffixIcon: const Icon(Icons.schedule, size: 20),
      ),
    );
  }

  Widget _sectionHeader(String text) {
    final cs = Theme.of(context).colorScheme;
    return Text(text,
        style: TextStyle(
            fontSize: 12,
            fontWeight: FontWeight.w900,
            letterSpacing: 1.1,
            color: cs.onSurface.withOpacity(0.6)));
  }

  Widget _branchRow(Map<String, dynamic> b) {
    final id = (b['id'] ?? '').toString();
    final name = (b['name'] ?? '').toString();
    final code = (b['code'] ?? '').toString();
    final on = _branchIds.contains(id);
    return Padding(
      padding: const EdgeInsets.only(bottom: 6),
      child: Container(
        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
        decoration: BoxDecoration(
          borderRadius: BorderRadius.circular(10),
          border: Border.all(color: Theme.of(context).dividerColor),
        ),
        child: Row(
          children: [
            Checkbox(
              value: on,
              onChanged: (v) => setState(() {
                if (v == true) {
                  _branchIds.add(id);
                } else {
                  _branchIds.remove(id);
                  if (_primaryBranchId == id) _primaryBranchId = null;
                }
              }),
            ),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(name,
                      style: const TextStyle(fontWeight: FontWeight.w800)),
                  if (code.isNotEmpty)
                    Text(code,
                        style: TextStyle(
                            fontSize: 11,
                            color: Theme.of(context).colorScheme.onSurface.withOpacity(0.6))),
                ],
              ),
            ),
            Row(
              mainAxisSize: MainAxisSize.min,
              children: [
                Radio<String?>(
                  value: id,
                  groupValue: _primaryBranchId,
                  onChanged: on
                      ? (v) => setState(() => _primaryBranchId = v)
                      : null,
                ),
                const Text('Principale', style: TextStyle(fontSize: 11)),
              ],
            ),
          ],
        ),
      ),
    );
  }
}
