import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../api/api_client.dart';
import 'offline_cache.dart';

/// Bannière orange discrète en haut d'un écran :
///   * si le dernier chargement vient du cache → "Mode hors ligne · <label>
///     du <date>" (tap pour effacer le statut) ;
///   * si des actions sont en file d'attente → "Synchro en attente · N
///     action(s)" avec un bouton Synchroniser qui tente un flush.
/// Les deux états sont indépendants : ils peuvent coexister.
class OfflineBanner extends ConsumerWidget {
  const OfflineBanner({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final status = ref.watch(offlineStatusProvider);
    final pending = ref.watch(pendingQueueProvider);
    if (!status.active && pending.isEmpty) return const SizedBox.shrink();
    return Column(
      children: [
        if (status.active) _OfflineRow(status: status),
        if (pending.isNotEmpty) _PendingRow(count: pending.length),
      ],
    );
  }
}

class _OfflineRow extends ConsumerWidget {
  const _OfflineRow({required this.status});
  final OfflineStatus status;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final at = status.lastOfflineAt!;
    final label = status.lastSourceLabel ?? 'Données';
    final asOf = _formatAsOf(at);
    return Material(
      color: const Color(0xFFFFF4E5),
      child: InkWell(
        onTap: () => ref.read(offlineStatusProvider.notifier).markOnline(),
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 8),
          child: Row(
            children: [
              const Icon(Icons.cloud_off, size: 16, color: Color(0xFFB45309)),
              const SizedBox(width: 8),
              Expanded(
                child: Text(
                  'Mode hors ligne · $label du $asOf',
                  style: const TextStyle(
                    fontSize: 12,
                    fontWeight: FontWeight.w600,
                    color: Color(0xFF7C2D12),
                  ),
                ),
              ),
              const Icon(Icons.close, size: 14, color: Color(0xFFB45309)),
            ],
          ),
        ),
      ),
    );
  }
}

class _PendingRow extends ConsumerStatefulWidget {
  const _PendingRow({required this.count});
  final int count;

  @override
  ConsumerState<_PendingRow> createState() => _PendingRowState();
}

class _PendingRowState extends ConsumerState<_PendingRow> {
  bool _busy = false;

  Future<void> _sync() async {
    if (_busy) return;
    setState(() => _busy = true);
    try {
      final dio = ref.read(apiClientProvider).raw;
      final result =
          await ref.read(pendingQueueProvider.notifier).flush(dio);
      if (!mounted) return;
      final messenger = ScaffoldMessenger.maybeOf(context);
      if (result.flushed > 0) {
        messenger?.showSnackBar(
          SnackBar(content: Text('Synchro : ${result.flushed} action(s) appliquée(s).')),
        );
      }
      for (final err in result.errors) {
        messenger?.showSnackBar(SnackBar(content: Text(err)));
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Material(
      color: const Color(0xFFEFF6FF),
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 6),
        child: Row(
          children: [
            const Icon(Icons.cloud_sync, size: 16, color: Color(0xFF1D4ED8)),
            const SizedBox(width: 8),
            Expanded(
              child: Text(
                widget.count == 1
                    ? 'Synchro en attente · 1 action'
                    : 'Synchro en attente · ${widget.count} actions',
                style: const TextStyle(
                  fontSize: 12,
                  fontWeight: FontWeight.w600,
                  color: Color(0xFF1E3A8A),
                ),
              ),
            ),
            TextButton(
              onPressed: _busy ? null : _sync,
              child: Text(_busy ? '…' : 'Synchroniser'),
            ),
          ],
        ),
      ),
    );
  }
}

String _formatAsOf(DateTime at) {
  String two(int v) => v.toString().padLeft(2, '0');
  return '${two(at.day)}/${two(at.month)}/${at.year} '
      '${two(at.hour)}:${two(at.minute)}';
}
