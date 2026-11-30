import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart';

import '../../../core/api/api_client.dart';

/// Audit & traçabilité — vue mobile simple des 50 derniers logs
/// audit_logs via /v1/audit/logs.
class AuditScreen extends ConsumerStatefulWidget {
  const AuditScreen({super.key});

  @override
  ConsumerState<AuditScreen> createState() => _AuditScreenState();
}

class _AuditScreenState extends ConsumerState<AuditScreen> {
  late Future<List<Map<String, dynamic>>> _future;
  final _dateFmt = DateFormat('dd/MM/yyyy HH:mm', 'fr');

  @override
  void initState() {
    super.initState();
    _future = _load();
  }

  Future<List<Map<String, dynamic>>> _load() async {
    final api = ref.read(apiClientProvider);
    final data = await api.getData('/audit', query: {'per_page': 50});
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

  void _reload() => setState(() => _future = _load());

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Scaffold(
      appBar: AppBar(
        title: const Text('Audit & traçabilité'),
        leading: IconButton(
          icon: const Icon(Icons.arrow_back),
          onPressed: () => context.go('/parametres'),
        ),
        actions: [
          IconButton(icon: const Icon(Icons.refresh), onPressed: _reload),
        ],
      ),
      body: FutureBuilder<List<Map<String, dynamic>>>(
        future: _future,
        builder: (context, snap) {
          if (snap.connectionState == ConnectionState.waiting) {
            return const Center(child: CircularProgressIndicator());
          }
          if (snap.hasError) {
            return Padding(
              padding: const EdgeInsets.all(20),
              child: Center(
                child: Text('Impossible de charger les logs.\n${snap.error}',
                    textAlign: TextAlign.center,
                    style: TextStyle(color: cs.onSurface.withOpacity(0.7))),
              ),
            );
          }
          final rows = snap.data ?? const [];
          if (rows.isEmpty) {
            return Center(
              child: Padding(
                padding: const EdgeInsets.all(20),
                child: Text('Aucun log pour le moment.',
                    style: TextStyle(color: cs.onSurface.withOpacity(0.6))),
              ),
            );
          }
          return RefreshIndicator(
            onRefresh: () async => _reload(),
            child: ListView.separated(
              padding: const EdgeInsets.all(16),
              itemCount: rows.length,
              separatorBuilder: (_, __) => const SizedBox(height: 8),
              itemBuilder: (_, i) => _tile(rows[i], cs),
            ),
          );
        },
      ),
    );
  }

  Widget _tile(Map<String, dynamic> r, ColorScheme cs) {
    final label = (r['action_label'] ?? r['action'] ?? '—').toString();
    final module = (r['module'] ?? '').toString();
    final actor = (r['actor_email'] ?? r['user_id'] ?? '—').toString();
    final date = (r['occurred_at'] ?? '').toString();
    DateTime? d;
    try {
      d = DateTime.parse(date).toLocal();
    } catch (_) {
      d = null;
    }
    final legal = r['legal_significance'] == true;
    return Container(
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: cs.surface,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: Theme.of(context).dividerColor),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Expanded(
                child: Text(label,
                    style: const TextStyle(
                        fontWeight: FontWeight.w900, fontSize: 14),
                    maxLines: 2,
                    overflow: TextOverflow.ellipsis),
              ),
              if (legal)
                Container(
                  padding:
                      const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
                  decoration: BoxDecoration(
                    color: Colors.amber.withOpacity(0.2),
                    borderRadius: BorderRadius.circular(6),
                  ),
                  child: Text('Légal',
                      style: TextStyle(
                          fontSize: 10,
                          fontWeight: FontWeight.w900,
                          color: Colors.amber.shade900)),
                ),
            ],
          ),
          const SizedBox(height: 4),
          Text(
            [
              if (module.isNotEmpty) module,
              actor,
              if (d != null) _dateFmt.format(d),
            ].join(' · '),
            style: TextStyle(
                fontSize: 12, color: cs.onSurface.withOpacity(0.65)),
          ),
        ],
      ),
    );
  }
}
