import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:image_picker/image_picker.dart';
import 'package:intl/intl.dart';

import '../../../core/widgets/module_scaffold.dart';
import '../../documents/presentation/document_viewer_screen.dart';
import '../../missions/data/missions_repo.dart' show friendlyError;
import '../data/sinistre_dto.dart';
import '../data/sinistres_repo.dart';
import 'sinistre_pdf_screen.dart';

class SinistreDetailScreen extends ConsumerStatefulWidget {
  const SinistreDetailScreen({super.key, required this.id});
  final String id;

  @override
  ConsumerState<SinistreDetailScreen> createState() => _SinistreDetailScreenState();
}

class _SinistreDetailScreenState extends ConsumerState<SinistreDetailScreen> {
  bool _busy = false;
  String? _error;

  @override
  Widget build(BuildContext context) {
    final async = ref.watch(sinistreDetailProvider(widget.id));
    return Scaffold(
      appBar: AppBar(
        title: const Text('Sinistre'),
        actions: [
          PopupMenuButton<String>(
            tooltip: 'PDF',
            icon: const Icon(Icons.picture_as_pdf_outlined),
            onSelected: (layout) => Navigator.of(context).push(MaterialPageRoute(
              builder: (_) => SinistrePdfScreen(accidentId: widget.id, layout: layout),
            )),
            itemBuilder: (_) => const [
              PopupMenuItem(value: 'declaration', child: Text('Déclaration assureur')),
              PopupMenuItem(value: 'summary', child: Text('Dossier sinistre')),
            ],
          ),
          IconButton(
            icon: const Icon(Icons.refresh),
            onPressed: () => ref.invalidate(sinistreDetailProvider(widget.id)),
          ),
        ],
      ),
      body: ModuleBackground(
        child: async.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (e, _) => ModuleErrorView(message: friendlyError(e)),
          data: (s) => RefreshIndicator(
            onRefresh: () async => ref.invalidate(sinistreDetailProvider(widget.id)),
            child: ListView(
              padding: const EdgeInsets.all(16),
              children: [
                _Header(s: s),
                const SizedBox(height: 12),
                _MetaCard(s: s),
                const SizedBox(height: 12),
                _ActionsCard(
                  s: s,
                  busy: _busy,
                  onBusy: (v) => setState(() => _busy = v),
                  onError: (e) => setState(() => _error = e),
                  onDone: () => ref.invalidate(sinistreDetailProvider(widget.id)),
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
                        style: const TextStyle(color: Colors.red, fontWeight: FontWeight.w700)),
                  ),
                ],
                const SizedBox(height: 12),
                _DocumentsCard(
                  s: s,
                  busy: _busy,
                  onBusy: (v) => setState(() => _busy = v),
                  onError: (e) => setState(() => _error = e),
                  onDone: () => ref.invalidate(sinistreDetailProvider(widget.id)),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

class _Header extends StatelessWidget {
  const _Header({required this.s});
  final SinistreDto s;

  @override
  Widget build(BuildContext context) {
    return ModuleCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(children: [
            Expanded(
              child: Text(
                s.vehicleRegistration ?? 'Véhicule',
                style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w900),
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
            ModuleStatusChip(
              label: s.severityLabel,
              tone: s.severity == 'total_loss'
                  ? ModuleStatusTone.danger
                  : s.severity == 'major'
                      ? ModuleStatusTone.warning
                      : ModuleStatusTone.neutral,
            ),
            const SizedBox(width: 8),
            Text(_fmtDate(s.accidentDate), style: const TextStyle(fontWeight: FontWeight.w700)),
          ]),
          if ((s.location ?? '').isNotEmpty) ...[
            const SizedBox(height: 6),
            Text(s.location!, style: const TextStyle(color: Colors.black87)),
          ],
          if ((s.description ?? '').isNotEmpty) ...[
            const SizedBox(height: 6),
            Text(s.description!, style: const TextStyle(fontSize: 13)),
          ],
        ],
      ),
    );
  }
}

class _MetaCard extends StatelessWidget {
  const _MetaCard({required this.s});
  final SinistreDto s;

  @override
  Widget build(BuildContext context) {
    final rows = <Widget>[
      if ((s.policeReportNumber ?? '').isNotEmpty)
        ModuleKV(label: 'N° PV police', value: s.policeReportNumber!),
      if ((s.insuranceClaimNumber ?? '').isNotEmpty)
        ModuleKV(label: 'N° sinistre assureur', value: s.insuranceClaimNumber!),
      if (s.declaredToInsurerAt != null)
        ModuleKV(label: 'Déclaré à l\'assureur', value: _fmtDateTime(s.declaredToInsurerAt!)),
      if (s.estimatedDamageCost != null)
        ModuleKV(label: 'Coût estimé', value: _mad(s.estimatedDamageCost)),
      if (s.finalCost != null)
        ModuleKV(label: 'Coût final', value: _mad(s.finalCost)),
      if ((s.thirdPartyName ?? '').isNotEmpty)
        ModuleKV(label: 'Tiers', value: s.thirdPartyName!),
      if ((s.thirdPartyInsurer ?? '').isNotEmpty)
        ModuleKV(label: 'Assureur tiers', value: s.thirdPartyInsurer!),
      if ((s.thirdPartyLicensePlate ?? '').isNotEmpty)
        ModuleKV(label: 'Immat. tiers', value: s.thirdPartyLicensePlate!),
    ];
    if (rows.isEmpty) return const SizedBox.shrink();
    return ModuleCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const Text('Détails', style: TextStyle(fontWeight: FontWeight.w900)),
          const SizedBox(height: 6),
          ...rows,
        ],
      ),
    );
  }
}

class _ActionsCard extends ConsumerStatefulWidget {
  const _ActionsCard({
    required this.s,
    required this.busy,
    required this.onBusy,
    required this.onError,
    required this.onDone,
  });
  final SinistreDto s;
  final bool busy;
  final ValueChanged<bool> onBusy;
  final ValueChanged<String?> onError;
  final VoidCallback onDone;

  @override
  ConsumerState<_ActionsCard> createState() => _ActionsCardState();
}

class _ActionsCardState extends ConsumerState<_ActionsCard> {
  Future<void> _assignToInsurer() async {
    final num = await _askClaimNumber(context);
    if (num == null) return;
    widget.onError(null);
    widget.onBusy(true);
    try {
      await ref.read(sinistresRepoProvider).patch(widget.s.id, {
        'declared_to_insurer_at': DateTime.now().toIso8601String(),
        if (num.isNotEmpty) 'insurance_claim_number': num,
      });
      // Then move the workflow to `documented` so the status chip reflects it.
      if (widget.s.status == 'declared') {
        await ref.read(sinistresRepoProvider).transition(widget.s.id,
            toStatus: 'documented', note: 'Dossier transmis à l\'assureur');
      }
      widget.onDone();
    } catch (e) {
      widget.onError(friendlyError(e));
    } finally {
      widget.onBusy(false);
    }
  }

  Future<void> _transition(String to, {String? note}) async {
    widget.onError(null);
    widget.onBusy(true);
    try {
      await ref.read(sinistresRepoProvider).transition(widget.s.id, toStatus: to, note: note);
      widget.onDone();
    } catch (e) {
      widget.onError(friendlyError(e));
    } finally {
      widget.onBusy(false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final s = widget.s;
    final actions = <Widget>[];

    if (s.declaredToInsurerAt == null) {
      actions.add(FilledButton.icon(
        onPressed: widget.busy ? null : _assignToInsurer,
        icon: const Icon(Icons.verified_user_outlined),
        label: const Text("Assigner à l'assureur"),
      ));
    }

    final next = _nextStatuses(s.status);
    for (final n in next) {
      actions.add(OutlinedButton.icon(
        onPressed: widget.busy ? null : () => _transition(n.$1, note: n.$2),
        icon: const Icon(Icons.arrow_forward),
        label: Text(n.$3),
      ));
    }

    if (actions.isEmpty) return const SizedBox.shrink();
    return ModuleCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const Text('Actions', style: TextStyle(fontWeight: FontWeight.w900)),
          const SizedBox(height: 8),
          Wrap(spacing: 8, runSpacing: 8, children: actions),
        ],
      ),
    );
  }

  Future<String?> _askClaimNumber(BuildContext context) {
    final ctrl = TextEditingController();
    return showDialog<String>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text("Assigner à l'assureur"),
        content: TextField(
          controller: ctrl,
          decoration: const InputDecoration(
            labelText: 'N° de sinistre (optionnel)',
            border: OutlineInputBorder(),
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx), child: const Text('Annuler')),
          FilledButton(
              onPressed: () => Navigator.pop(ctx, ctrl.text.trim()),
              child: const Text('Transmettre')),
        ],
      ),
    );
  }

  /// Tuple of (to_status, note, button label) for the transitions available
  /// from the current state. Walks the AccidentService workflow.
  List<(String, String?, String)> _nextStatuses(String current) {
    return switch (current) {
      'declared' => [('documented', null, 'Marquer documenté')],
      'documented' => [('quoted', null, 'Devis reçu')],
      'quoted' => [('under_repair', null, 'Entrer en réparation')],
      'under_repair' => [('repaired', null, 'Marquer réparé')],
      'repaired' => [('invoiced_insurer', null, 'Facturer assureur')],
      'invoiced_insurer' => [('closed', null, 'Clôturer')],
      _ => const [],
    };
  }
}

class _DocumentsCard extends ConsumerStatefulWidget {
  const _DocumentsCard({
    required this.s,
    required this.busy,
    required this.onBusy,
    required this.onError,
    required this.onDone,
  });
  final SinistreDto s;
  final bool busy;
  final ValueChanged<bool> onBusy;
  final ValueChanged<String?> onError;
  final VoidCallback onDone;

  @override
  ConsumerState<_DocumentsCard> createState() => _DocumentsCardState();
}

class _DocumentsCardState extends ConsumerState<_DocumentsCard> {
  Future<void> _addPhotos({required ImageSource source}) async {
    widget.onError(null);
    try {
      final picker = ImagePicker();
      final List<XFile> picked;
      if (source == ImageSource.camera) {
        final one = await picker.pickImage(source: ImageSource.camera, imageQuality: 70);
        picked = one == null ? const [] : [one];
      } else {
        picked = await picker.pickMultiImage(imageQuality: 70);
      }
      if (picked.isEmpty) return;
      widget.onBusy(true);
      final files = <MultipartFile>[];
      for (final x in picked.take(10)) {
        final bytes = await x.readAsBytes();
        files.add(MultipartFile.fromBytes(bytes, filename: x.name));
      }
      await ref.read(sinistresRepoProvider).uploadPhotos(widget.s.id, files: files);
      widget.onDone();
    } catch (e) {
      widget.onError(friendlyError(e));
    } finally {
      widget.onBusy(false);
    }
  }

  Future<void> _addDocument(String type) async {
    widget.onError(null);
    try {
      final picker = ImagePicker();
      final x = await picker.pickImage(source: ImageSource.camera, imageQuality: 85);
      if (x == null) return;
      widget.onBusy(true);
      final bytes = await x.readAsBytes();
      await ref.read(sinistresRepoProvider).uploadDocument(
            widget.s.id,
            file: MultipartFile.fromBytes(bytes, filename: x.name),
            type: type,
            capturedAt: DateTime.now(),
          );
      widget.onDone();
    } catch (e) {
      widget.onError(friendlyError(e));
    } finally {
      widget.onBusy(false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final docs = widget.s.documents;
    return ModuleCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(children: [
            const Expanded(
                child: Text('Documents & photos',
                    style: TextStyle(fontWeight: FontWeight.w900))),
            Text('${docs.length}', style: const TextStyle(fontWeight: FontWeight.w800)),
          ]),
          const SizedBox(height: 8),
          Wrap(spacing: 8, runSpacing: 8, children: [
            OutlinedButton.icon(
              onPressed: widget.busy ? null : () => _addPhotos(source: ImageSource.camera),
              icon: const Icon(Icons.photo_camera, size: 16),
              label: const Text('Photo'),
            ),
            OutlinedButton.icon(
              onPressed: widget.busy ? null : () => _addPhotos(source: ImageSource.gallery),
              icon: const Icon(Icons.image_outlined, size: 16),
              label: const Text('Galerie'),
            ),
            OutlinedButton.icon(
              onPressed: widget.busy ? null : () => _addDocument('amicable_report'),
              icon: const Icon(Icons.description_outlined, size: 16),
              label: const Text('Constat'),
            ),
            OutlinedButton.icon(
              onPressed: widget.busy ? null : () => _addDocument('police_report'),
              icon: const Icon(Icons.local_police_outlined, size: 16),
              label: const Text('PV police'),
            ),
            OutlinedButton.icon(
              onPressed: widget.busy ? null : () => _addDocument('repair_quote'),
              icon: const Icon(Icons.request_quote_outlined, size: 16),
              label: const Text('Devis'),
            ),
          ]),
          if (docs.isEmpty) ...[
            const SizedBox(height: 12),
            const Text('Aucun document téléversé.',
                style: TextStyle(color: Colors.black54)),
          ] else ...[
            const SizedBox(height: 12),
            ...docs.map((d) => InkWell(
                  onTap: () => Navigator.of(context).push(MaterialPageRoute(
                    builder: (_) => DocumentViewerScreen(
                      id: 'acd-${d.id}',
                      title: d.typeLabel,
                      mimeType: d.mimeType,
                    ),
                  )),
                  child: Padding(
                  padding: const EdgeInsets.symmetric(vertical: 4),
                  child: Row(children: [
                    const Icon(Icons.attach_file, size: 18),
                    const SizedBox(width: 6),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(d.typeLabel, style: const TextStyle(fontWeight: FontWeight.w700)),
                          Text(d.filename,
                              style: const TextStyle(fontSize: 11, color: Colors.black54),
                              overflow: TextOverflow.ellipsis),
                        ],
                      ),
                    ),
                    if (d.capturedAt != null)
                      Text(_fmtDate(d.capturedAt!),
                          style: const TextStyle(fontSize: 11, color: Colors.black54)),
                    const Icon(Icons.chevron_right, size: 18, color: Colors.black38),
                  ]),
                ),
                )),
          ],
        ],
      ),
    );
  }
}

final _dateFmt = DateFormat('dd/MM/yyyy', 'fr');
final _dateTimeFmt = DateFormat('dd/MM/yyyy HH:mm', 'fr');
final _money = NumberFormat.decimalPattern('fr');

String _fmtDate(String iso) {
  final d = DateTime.tryParse(iso);
  return d == null ? iso : _dateFmt.format(d);
}

String _fmtDateTime(String iso) {
  final d = DateTime.tryParse(iso);
  return d == null ? iso : _dateTimeFmt.format(d);
}

String _mad(double? v) => v == null ? '—' : '${_money.format(v)} MAD';
