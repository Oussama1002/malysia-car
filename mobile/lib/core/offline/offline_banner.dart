import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'offline_cache.dart';

/// Bannière orange discrète en haut d'un écran quand le dernier chargement
/// provient du cache hors ligne. Elle affiche le libellé de l'élément
/// (Contrats, Réservation…) et l'horodatage des données servies, en
/// format français court.
class OfflineBanner extends ConsumerWidget {
  const OfflineBanner({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final status = ref.watch(offlineStatusProvider);
    if (!status.active) return const SizedBox.shrink();
    final at = status.lastOfflineAt!;
    final label = status.lastSourceLabel ?? 'Données';
    final asOf = _formatAsOf(at);
    return Material(
      color: const Color(0xFFFFF4E5),
      child: InkWell(
        onTap: () =>
            ref.read(offlineStatusProvider.notifier).markOnline(),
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

  static String _formatAsOf(DateTime at) {
    String two(int v) => v.toString().padLeft(2, '0');
    return '${two(at.day)}/${two(at.month)}/${at.year} '
        '${two(at.hour)}:${two(at.minute)}';
  }
}
