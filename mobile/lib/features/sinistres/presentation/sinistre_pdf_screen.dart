import 'dart:typed_data';

import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:pdfx/pdfx.dart';

import '../../contracts/presentation/contract_pdf_download_stub.dart'
    if (dart.library.html) '../../contracts/presentation/contract_pdf_download_web.dart';
import '../../missions/data/missions_repo.dart' show friendlyError;
import '../data/sinistres_repo.dart';

/// Aperçu plein écran d'un PDF sinistre (spec §10) :
///   - `declaration` : déclaration à transmettre à l'assureur ;
///   - `summary`     : dossier interne (récap financier + historique).
/// Le PDF est généré et archivé côté serveur à chaque ouverture. En Flutter
/// web, un bouton Télécharger pousse les octets au navigateur.
class SinistrePdfScreen extends ConsumerStatefulWidget {
  const SinistrePdfScreen({
    super.key,
    required this.accidentId,
    this.layout = 'declaration',
  });

  final String accidentId;
  final String layout;

  @override
  ConsumerState<SinistrePdfScreen> createState() => _SinistrePdfScreenState();
}

class _SinistrePdfScreenState extends ConsumerState<SinistrePdfScreen> {
  Uint8List? _bytes;
  PdfController? _controller;
  String? _error;
  bool _loading = true;

  bool get _isSummary => widget.layout == 'summary';

  String get _title => _isSummary ? 'Dossier sinistre' : 'Déclaration de sinistre';

  String get _fileName =>
      '${_isSummary ? 'dossier' : 'declaration'}-sinistre-${widget.accidentId}.pdf';

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    _controller?.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    try {
      final bytes = await ref
          .read(sinistresRepoProvider)
          .pdfBytes(widget.accidentId, layout: widget.layout);
      final controller = PdfController(document: PdfDocument.openData(bytes));
      if (!mounted) {
        controller.dispose();
        return;
      }
      setState(() {
        _bytes = bytes;
        _controller = controller;
        _loading = false;
      });
    } catch (e) {
      if (mounted) {
        setState(() {
          _error = friendlyError(e);
          _loading = false;
        });
      }
    }
  }

  void _download() {
    final bytes = _bytes;
    if (bytes == null) return;
    try {
      saveBytesAsFile(bytes, _fileName);
    } catch (e) {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text('Téléchargement impossible : $e')),
      );
    }
  }

  @override
  Widget build(BuildContext context) {
    final canDownload = kIsWeb && _bytes != null;
    return Scaffold(
      appBar: AppBar(
        title: Text(_title),
        actions: [
          if (canDownload)
            IconButton(
              tooltip: 'Télécharger le PDF',
              icon: const Icon(Icons.download_outlined),
              onPressed: _download,
            ),
        ],
      ),
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : _error != null
              ? Padding(
                  padding: const EdgeInsets.all(24),
                  child: Center(
                    child: Column(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        const Icon(Icons.error_outline, size: 48, color: Colors.redAccent),
                        const SizedBox(height: 12),
                        const Text('Impossible de générer le PDF.',
                            style: TextStyle(fontWeight: FontWeight.w800)),
                        const SizedBox(height: 6),
                        Text(_error!, textAlign: TextAlign.center),
                        const SizedBox(height: 16),
                        OutlinedButton(
                          onPressed: () {
                            setState(() {
                              _loading = true;
                              _error = null;
                            });
                            _load();
                          },
                          child: const Text('Réessayer'),
                        ),
                      ],
                    ),
                  ),
                )
              : PdfView(controller: _controller!),
    );
  }
}
