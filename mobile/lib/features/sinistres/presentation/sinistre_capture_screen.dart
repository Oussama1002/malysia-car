import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:image_picker/image_picker.dart';
import 'package:intl/intl.dart';

import '../data/sinistre_dto.dart';
import '../data/sinistres_repo.dart';
import '../../missions/data/missions_repo.dart' show friendlyError;
import 'sinistre_detail_screen.dart';

/// 3-step capture flow for an accident :
///   1. Infos — date / severity / lieu / description / responsabilité.
///   2. Photos — 1..10 clichés du véhicule et de la scène.
///   3. Constat & tiers — PDF/photo du constat amiable + PV police + données
///      tiers (nom, assureur, police, immat.).
///
/// Le POST initial crée le sinistre (status: declared). Les uploads se font
/// contre l'id renvoyé. À la fin, on redirige vers le détail.
class SinistreCaptureScreen extends ConsumerStatefulWidget {
  const SinistreCaptureScreen({
    super.key,
    required this.vehicleId,
    this.vehicleRegistration,
    this.contractId,
  });

  final String vehicleId;
  final String? vehicleRegistration;
  final String? contractId;

  @override
  ConsumerState<SinistreCaptureScreen> createState() => _SinistreCaptureScreenState();
}

class _SinistreCaptureScreenState extends ConsumerState<SinistreCaptureScreen> {
  int _step = 0;
  bool _busy = false;
  String? _error;

  // Step 1 — Infos
  DateTime _date = DateTime.now();
  String _severity = 'minor';
  String _responsible = '';
  final _locationCtrl = TextEditingController();
  final _descCtrl = TextEditingController();
  final _estCostCtrl = TextEditingController();

  // Step 2 — Photos (held locally until creation, then uploaded)
  final List<XFile> _photos = [];

  // Step 3 — Documents + tiers
  XFile? _amicable;
  XFile? _police;
  final _policeNumCtrl = TextEditingController();
  final _tpNameCtrl = TextEditingController();
  final _tpCinCtrl = TextEditingController();
  final _tpInsurerCtrl = TextEditingController();
  final _tpPolicyCtrl = TextEditingController();
  final _tpPlateCtrl = TextEditingController();

  SinistreDto? _created;

  @override
  void dispose() {
    _locationCtrl.dispose();
    _descCtrl.dispose();
    _estCostCtrl.dispose();
    _policeNumCtrl.dispose();
    _tpNameCtrl.dispose();
    _tpCinCtrl.dispose();
    _tpInsurerCtrl.dispose();
    _tpPolicyCtrl.dispose();
    _tpPlateCtrl.dispose();
    super.dispose();
  }

  Future<void> _pickPhotos({required ImageSource source}) async {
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
      setState(() {
        final remaining = 10 - _photos.length;
        _photos.addAll(picked.take(remaining));
      });
    } catch (e) {
      setState(() => _error = friendlyError(e));
    }
  }

  Future<void> _pickDocument({required bool police}) async {
    try {
      final picker = ImagePicker();
      final x = await picker.pickImage(source: ImageSource.camera, imageQuality: 85);
      if (x == null) return;
      setState(() {
        if (police) {
          _police = x;
        } else {
          _amicable = x;
        }
      });
    } catch (e) {
      setState(() => _error = friendlyError(e));
    }
  }

  Future<void> _submit() async {
    FocusScope.of(context).unfocus();
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final repo = ref.read(sinistresRepoProvider);
      final created = _created ??
          await repo.declare(
            vehicleId: widget.vehicleId,
            accidentDate: _date,
            severity: _severity,
            location: _locationCtrl.text.trim().isEmpty ? null : _locationCtrl.text.trim(),
            description: _descCtrl.text.trim().isEmpty ? null : _descCtrl.text.trim(),
            responsibleParty: _responsible.isEmpty ? null : _responsible,
            contractId: widget.contractId,
            policeReportNumber:
                _policeNumCtrl.text.trim().isEmpty ? null : _policeNumCtrl.text.trim(),
            estimatedDamageCost: double.tryParse(_estCostCtrl.text.replaceAll(',', '.')),
            thirdPartyName: _tpNameCtrl.text.trim().isEmpty ? null : _tpNameCtrl.text.trim(),
            thirdPartyCin: _tpCinCtrl.text.trim().isEmpty ? null : _tpCinCtrl.text.trim(),
            thirdPartyInsurer:
                _tpInsurerCtrl.text.trim().isEmpty ? null : _tpInsurerCtrl.text.trim(),
            thirdPartyPolicyNumber:
                _tpPolicyCtrl.text.trim().isEmpty ? null : _tpPolicyCtrl.text.trim(),
            thirdPartyLicensePlate:
                _tpPlateCtrl.text.trim().isEmpty ? null : _tpPlateCtrl.text.trim(),
          );
      _created = created;

      if (_photos.isNotEmpty) {
        final files = <MultipartFile>[];
        for (final x in _photos) {
          final bytes = await x.readAsBytes();
          files.add(MultipartFile.fromBytes(bytes, filename: x.name));
        }
        await repo.uploadPhotos(created.id, files: files);
      }

      if (_amicable != null) {
        final bytes = await _amicable!.readAsBytes();
        await repo.uploadDocument(
          created.id,
          file: MultipartFile.fromBytes(bytes, filename: _amicable!.name),
          type: 'amicable_report',
          capturedAt: DateTime.now(),
        );
      }
      if (_police != null) {
        final bytes = await _police!.readAsBytes();
        await repo.uploadDocument(
          created.id,
          file: MultipartFile.fromBytes(bytes, filename: _police!.name),
          type: 'police_report',
          capturedAt: DateTime.now(),
        );
      }

      if (!mounted) return;
      ref.invalidate(sinistresListProvider);
      ref.invalidate(sinistresModuleListProvider);
      Navigator.of(context).pushReplacement(MaterialPageRoute(
        builder: (_) => SinistreDetailScreen(id: created.id),
      ));
    } catch (e) {
      setState(() => _error = friendlyError(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text('Déclarer un sinistre'),
        bottom: PreferredSize(
          preferredSize: const Size.fromHeight(44),
          child: _StepBar(step: _step),
        ),
      ),
      body: SafeArea(
        child: Column(
          children: [
            Expanded(
              child: AnimatedSwitcher(
                duration: const Duration(milliseconds: 180),
                child: KeyedSubtree(
                  key: ValueKey(_step),
                  child: switch (_step) {
                    0 => _buildStepInfos(),
                    1 => _buildStepPhotos(),
                    _ => _buildStepDocs(),
                  },
                ),
              ),
            ),
            if (_error != null)
              Container(
                width: double.infinity,
                padding: const EdgeInsets.all(12),
                color: Colors.red.withOpacity(0.08),
                child: Text(_error!,
                    style: const TextStyle(color: Colors.red, fontWeight: FontWeight.w700)),
              ),
            _BottomNav(
              step: _step,
              busy: _busy,
              canNext: _canNext,
              onBack: _step == 0 ? null : () => setState(() => _step -= 1),
              onNext: () => setState(() => _step += 1),
              onSubmit: _submit,
            ),
          ],
        ),
      ),
    );
  }

  bool get _canNext {
    if (_step == 0) {
      return _severity.isNotEmpty;
    }
    if (_step == 1) {
      return _photos.isNotEmpty;
    }
    return true;
  }

  Widget _buildStepInfos() {
    final dateFmt = DateFormat('dd/MM/yyyy', 'fr');
    return ListView(
      padding: const EdgeInsets.all(16),
      children: [
        if (widget.vehicleRegistration != null)
          _Row(label: 'Véhicule', value: widget.vehicleRegistration!),
        const SizedBox(height: 12),
        _FieldLabel('Date du sinistre *'),
        OutlinedButton.icon(
          onPressed: _busy
              ? null
              : () async {
                  final picked = await showDatePicker(
                    context: context,
                    initialDate: _date,
                    firstDate: DateTime(2020),
                    lastDate: DateTime.now().add(const Duration(days: 1)),
                    locale: const Locale('fr'),
                  );
                  if (picked != null) setState(() => _date = picked);
                },
          icon: const Icon(Icons.calendar_month),
          label: Text(dateFmt.format(_date)),
        ),
        const SizedBox(height: 16),
        _FieldLabel('Gravité *'),
        Wrap(
          spacing: 8,
          children: [
            _choice('Mineur', 'minor'),
            _choice('Majeur', 'major'),
            _choice('Perte totale', 'total_loss'),
          ],
        ),
        const SizedBox(height: 16),
        _FieldLabel('Responsabilité'),
        Wrap(
          spacing: 8,
          children: [
            _respChoice('—', ''),
            _respChoice('Client', 'client'),
            _respChoice('Tiers', 'third_party'),
            _respChoice('Entreprise', 'company'),
            _respChoice('Assurance', 'insurance'),
          ],
        ),
        const SizedBox(height: 16),
        TextField(
          controller: _locationCtrl,
          decoration: const InputDecoration(
            labelText: 'Lieu',
            border: OutlineInputBorder(),
          ),
        ),
        const SizedBox(height: 12),
        TextField(
          controller: _descCtrl,
          minLines: 3,
          maxLines: 6,
          decoration: const InputDecoration(
            labelText: 'Description',
            hintText: "Circonstances, dommages apparents, témoins…",
            border: OutlineInputBorder(),
          ),
        ),
        const SizedBox(height: 12),
        TextField(
          controller: _estCostCtrl,
          keyboardType: const TextInputType.numberWithOptions(decimal: true),
          decoration: const InputDecoration(
            labelText: 'Coût estimé (MAD)',
            border: OutlineInputBorder(),
          ),
        ),
      ],
    );
  }

  Widget _choice(String label, String val) {
    return ChoiceChip(
      label: Text(label),
      selected: _severity == val,
      onSelected: _busy ? null : (_) => setState(() => _severity = val),
    );
  }

  Widget _respChoice(String label, String val) {
    return ChoiceChip(
      label: Text(label),
      selected: _responsible == val,
      onSelected: _busy ? null : (_) => setState(() => _responsible = val),
    );
  }

  Widget _buildStepPhotos() {
    return ListView(
      padding: const EdgeInsets.all(16),
      children: [
        Text(
          'Photographiez les dégâts (véhicule, scène, plaque). ${_photos.length}/10',
          style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w600),
        ),
        const SizedBox(height: 12),
        Row(children: [
          Expanded(
            child: OutlinedButton.icon(
              onPressed: _busy || _photos.length >= 10
                  ? null
                  : () => _pickPhotos(source: ImageSource.camera),
              icon: const Icon(Icons.photo_camera),
              label: const Text('Prendre photo'),
            ),
          ),
          const SizedBox(width: 8),
          Expanded(
            child: OutlinedButton.icon(
              onPressed: _busy || _photos.length >= 10
                  ? null
                  : () => _pickPhotos(source: ImageSource.gallery),
              icon: const Icon(Icons.image_outlined),
              label: const Text('Galerie'),
            ),
          ),
        ]),
        const SizedBox(height: 16),
        if (_photos.isEmpty)
          Container(
            padding: const EdgeInsets.all(24),
            decoration: BoxDecoration(
              color: Colors.grey.withOpacity(0.08),
              borderRadius: BorderRadius.circular(12),
            ),
            child: const Center(child: Text('Aucune photo — minimum 1 pour continuer.')),
          )
        else
          Wrap(
            spacing: 8,
            runSpacing: 8,
            children: [
              for (int i = 0; i < _photos.length; i++)
                _PhotoThumb(
                  file: _photos[i],
                  onRemove: _busy ? null : () => setState(() => _photos.removeAt(i)),
                ),
            ],
          ),
      ],
    );
  }

  Widget _buildStepDocs() {
    return ListView(
      padding: const EdgeInsets.all(16),
      children: [
        const Text('Constat amiable',
            style: TextStyle(fontWeight: FontWeight.w800, fontSize: 14)),
        const SizedBox(height: 8),
        _DocCapture(
          file: _amicable,
          onPick: _busy ? null : () => _pickDocument(police: false),
          onClear: _busy ? null : () => setState(() => _amicable = null),
          placeholder: 'Photographier le constat amiable',
        ),
        const SizedBox(height: 20),
        const Text('PV police (facultatif)',
            style: TextStyle(fontWeight: FontWeight.w800, fontSize: 14)),
        const SizedBox(height: 8),
        _DocCapture(
          file: _police,
          onPick: _busy ? null : () => _pickDocument(police: true),
          onClear: _busy ? null : () => setState(() => _police = null),
          placeholder: 'Photographier le PV',
        ),
        const SizedBox(height: 8),
        TextField(
          controller: _policeNumCtrl,
          decoration: const InputDecoration(
            labelText: 'N° PV police',
            border: OutlineInputBorder(),
          ),
        ),
        const SizedBox(height: 24),
        const Text('Partie adverse',
            style: TextStyle(fontWeight: FontWeight.w800, fontSize: 14)),
        const SizedBox(height: 8),
        TextField(
          controller: _tpNameCtrl,
          decoration: const InputDecoration(
            labelText: 'Nom du conducteur',
            border: OutlineInputBorder(),
          ),
        ),
        const SizedBox(height: 8),
        TextField(
          controller: _tpCinCtrl,
          decoration: const InputDecoration(
            labelText: 'CIN / passeport',
            border: OutlineInputBorder(),
          ),
        ),
        const SizedBox(height: 8),
        TextField(
          controller: _tpPlateCtrl,
          decoration: const InputDecoration(
            labelText: 'Immatriculation',
            border: OutlineInputBorder(),
          ),
        ),
        const SizedBox(height: 8),
        TextField(
          controller: _tpInsurerCtrl,
          decoration: const InputDecoration(
            labelText: 'Assureur',
            border: OutlineInputBorder(),
          ),
        ),
        const SizedBox(height: 8),
        TextField(
          controller: _tpPolicyCtrl,
          decoration: const InputDecoration(
            labelText: 'N° police tiers',
            border: OutlineInputBorder(),
          ),
        ),
      ],
    );
  }
}

class _StepBar extends StatelessWidget {
  const _StepBar({required this.step});
  final int step;

  @override
  Widget build(BuildContext context) {
    const labels = ['Infos', 'Photos', 'Constat & tiers'];
    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
      child: Row(
        children: List.generate(labels.length, (i) {
          final active = i <= step;
          return Expanded(
            child: Column(
              children: [
                Container(
                  height: 4,
                  margin: const EdgeInsets.symmetric(horizontal: 2),
                  decoration: BoxDecoration(
                    color: active ? const Color(0xFFB8933F) : Colors.grey.shade300,
                    borderRadius: BorderRadius.circular(2),
                  ),
                ),
                const SizedBox(height: 4),
                Text(labels[i],
                    style: TextStyle(
                        fontSize: 11,
                        fontWeight: active ? FontWeight.w800 : FontWeight.w500,
                        color: active ? const Color(0xFFB8933F) : Colors.black54)),
              ],
            ),
          );
        }),
      ),
    );
  }
}

class _BottomNav extends StatelessWidget {
  const _BottomNav({
    required this.step,
    required this.busy,
    required this.canNext,
    required this.onBack,
    required this.onNext,
    required this.onSubmit,
  });
  final int step;
  final bool busy;
  final bool canNext;
  final VoidCallback? onBack;
  final VoidCallback onNext;
  final VoidCallback onSubmit;

  @override
  Widget build(BuildContext context) {
    final isLast = step == 2;
    return SafeArea(
      top: false,
      child: Padding(
        padding: const EdgeInsets.all(12),
        child: Row(children: [
          Expanded(
            child: OutlinedButton(
              onPressed: busy ? null : onBack,
              style: OutlinedButton.styleFrom(minimumSize: const Size.fromHeight(48)),
              child: const Text('Précédent'),
            ),
          ),
          const SizedBox(width: 10),
          Expanded(
            child: FilledButton(
              onPressed: busy || !canNext ? null : (isLast ? onSubmit : onNext),
              style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(48)),
              child: busy
                  ? const SizedBox(
                      width: 20,
                      height: 20,
                      child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
                  : Text(isLast ? 'Enregistrer' : 'Suivant'),
            ),
          ),
        ]),
      ),
    );
  }
}

class _PhotoThumb extends StatelessWidget {
  const _PhotoThumb({required this.file, required this.onRemove});
  final XFile file;
  final VoidCallback? onRemove;

  @override
  Widget build(BuildContext context) {
    final size = (MediaQuery.of(context).size.width - 32 - 24) / 3;
    return Stack(children: [
      ClipRRect(
        borderRadius: BorderRadius.circular(10),
        child: FutureBuilder(
          future: file.readAsBytes(),
          builder: (ctx, s) {
            if (!s.hasData) {
              return Container(
                width: size,
                height: size,
                color: Colors.grey.shade200,
                child: const Center(child: CircularProgressIndicator(strokeWidth: 2)),
              );
            }
            return Image.memory(s.data!, width: size, height: size, fit: BoxFit.cover);
          },
        ),
      ),
      if (onRemove != null)
        Positioned(
          top: 2,
          right: 2,
          child: InkWell(
            onTap: onRemove,
            child: Container(
              decoration: const BoxDecoration(
                color: Colors.black54,
                shape: BoxShape.circle,
              ),
              padding: const EdgeInsets.all(4),
              child: const Icon(Icons.close, color: Colors.white, size: 14),
            ),
          ),
        ),
    ]);
  }
}

class _DocCapture extends StatelessWidget {
  const _DocCapture({
    required this.file,
    required this.onPick,
    required this.onClear,
    required this.placeholder,
  });
  final XFile? file;
  final VoidCallback? onPick;
  final VoidCallback? onClear;
  final String placeholder;

  @override
  Widget build(BuildContext context) {
    if (file == null) {
      return InkWell(
        onTap: onPick,
        borderRadius: BorderRadius.circular(12),
        child: Container(
          padding: const EdgeInsets.symmetric(vertical: 24, horizontal: 16),
          decoration: BoxDecoration(
            border: Border.all(color: Colors.grey.shade400, style: BorderStyle.solid),
            borderRadius: BorderRadius.circular(12),
          ),
          child: Row(children: [
            const Icon(Icons.photo_camera_outlined),
            const SizedBox(width: 10),
            Expanded(child: Text(placeholder)),
          ]),
        ),
      );
    }
    return Row(children: [
      Expanded(
        child: Container(
          padding: const EdgeInsets.all(12),
          decoration: BoxDecoration(
            color: Colors.green.withOpacity(0.08),
            borderRadius: BorderRadius.circular(12),
          ),
          child: Row(children: [
            const Icon(Icons.check_circle, color: Colors.green),
            const SizedBox(width: 10),
            Expanded(child: Text(file!.name, overflow: TextOverflow.ellipsis)),
          ]),
        ),
      ),
      IconButton(onPressed: onClear, icon: const Icon(Icons.close)),
    ]);
  }
}

class _FieldLabel extends StatelessWidget {
  const _FieldLabel(this.text);
  final String text;
  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.only(bottom: 6),
        child: Text(text,
            style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w800)),
      );
}

class _Row extends StatelessWidget {
  const _Row({required this.label, required this.value});
  final String label;
  final String value;
  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.only(bottom: 4),
        child: Row(children: [
          SizedBox(
              width: 110,
              child: Text(label, style: const TextStyle(fontWeight: FontWeight.w700))),
          Expanded(child: Text(value)),
        ]),
      );
}
