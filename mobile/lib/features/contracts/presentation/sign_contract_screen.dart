import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../data/signature_repo.dart';
import 'signature_pad.dart';

/// Écran de signature « sur ce téléphone » : l'agent passe le téléphone au
/// client pour qu'il signe en direct. Flow identique à la page web
/// PublicSignaturePage :
///   1. Récupère la vue publique (`GET /public/signature/{token}`)
///   2. Si OTP requis → envoyer + saisir le code
///   3. Dessiner la signature → valider
///   4. Télécharger le contrat signé (optionnel, bouton après)
class SignContractScreen extends ConsumerStatefulWidget {
  const SignContractScreen({
    super.key,
    required this.token,
    this.defaultSignerName,
  });

  final String token;
  final String? defaultSignerName;

  @override
  ConsumerState<SignContractScreen> createState() => _SignContractScreenState();
}

class _SignContractScreenState extends ConsumerState<SignContractScreen> {
  final GlobalKey<SignaturePadState> _padKey = GlobalKey<SignaturePadState>();
  final TextEditingController _nameCtl = TextEditingController();
  final TextEditingController _otpCtl = TextEditingController();

  PublicSignatureView? _view;
  bool _loading = true;
  String? _error;
  bool _busy = false;
  bool _hasStrokes = false;
  bool _otpSent = false;
  bool _signed = false;

  @override
  void initState() {
    super.initState();
    _nameCtl.text = widget.defaultSignerName ?? '';
    _load();
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final v = await ref.read(signatureRepoProvider).publicShow(widget.token);
      setState(() {
        _view = v;
        if ((_nameCtl.text).isEmpty && v.signerName != null) {
          _nameCtl.text = v.signerName!;
        }
      });
    } catch (e) {
      setState(() => _error = 'Impossible d\'ouvrir la demande : $e');
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _sendOtp() async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await ref.read(signatureRepoProvider).sendOtp(widget.token);
      setState(() => _otpSent = true);
      ScaffoldMessenger.of(context).showSnackBar(const SnackBar(
        content: Text('Code envoyé par SMS.'),
      ));
    } catch (e) {
      setState(() => _error = _friendly(e, 'Envoi du code impossible.'));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _verifyOtp() async {
    final code = _otpCtl.text.trim();
    if (code.length < 4) {
      setState(() => _error = 'Saisissez le code à 6 chiffres.');
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await ref.read(signatureRepoProvider).verifyOtp(widget.token, code);
      await _load();
    } catch (e) {
      setState(() => _error = _friendly(e, 'Code refusé.'));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _submit() async {
    final name = _nameCtl.text.trim();
    if (name.isEmpty) {
      setState(() => _error = 'Saisissez le nom du signataire.');
      return;
    }
    final png = await _padKey.currentState?.exportPng();
    if (png == null) {
      setState(() => _error = 'La signature est vide — tracez votre signature.');
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final dataUri = 'data:image/png;base64,${base64Encode(png)}';
      await ref.read(signatureRepoProvider).sign(
            widget.token,
            signerName: name,
            signatureDataUri: dataUri,
          );
      setState(() => _signed = true);
    } catch (e) {
      setState(() => _error = _friendly(e, 'Signature refusée.'));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  String _friendly(Object e, String fallback) {
    final msg = e.toString();
    // DioException expose message serveur dans e.response.data.message/errors.
    final match = RegExp(r'"message"\s*:\s*"([^"]+)"').firstMatch(msg);
    return match?.group(1) ?? fallback;
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('Signature électronique')),
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : _signed
              ? _buildSigned()
              : _buildForm(),
    );
  }

  Widget _buildSigned() {
    return Center(
      child: Padding(
        padding: const EdgeInsets.all(24),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            const Icon(Icons.check_circle,
                size: 88, color: Color(0xFF059669)),
            const SizedBox(height: 16),
            const Text(
              'Contrat signé',
              style: TextStyle(fontSize: 20, fontWeight: FontWeight.w800),
            ),
            const SizedBox(height: 8),
            const Text(
              'Merci. La preuve de signature et le contrat signé sont disponibles côté agent.',
              textAlign: TextAlign.center,
              style: TextStyle(color: Colors.black54),
            ),
            const SizedBox(height: 24),
            FilledButton(
              onPressed: () => Navigator.of(context).pop(true),
              child: const Text('Fermer'),
            ),
          ],
        ),
      ),
    );
  }

  Widget _buildForm() {
    final v = _view;
    if (v == null) {
      return Center(child: Text(_error ?? 'Lien invalide.'));
    }
    if (v.isExpired || !v.isSignable) {
      return Center(
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              const Icon(Icons.lock_clock,
                  size: 72, color: Colors.redAccent),
              const SizedBox(height: 12),
              Text(
                v.isExpired
                    ? 'Ce lien de signature a expiré.'
                    : 'Ce lien n\'est pas signable (état : ${v.status}).',
                textAlign: TextAlign.center,
                style: const TextStyle(
                    fontWeight: FontWeight.w700, fontSize: 15),
              ),
              const SizedBox(height: 8),
              const Text(
                'Génère une nouvelle demande depuis la fiche du contrat.',
                textAlign: TextAlign.center,
                style: TextStyle(color: Colors.black54),
              ),
            ],
          ),
        ),
      );
    }

    final otpNeeded = v.otpRequired && !v.otpVerified;
    return ListView(
      padding: const EdgeInsets.all(16),
      children: [
        if (v.contractNumber != null) ...[
          Text('Contrat ${v.contractNumber}',
              style: const TextStyle(
                  fontWeight: FontWeight.w800, fontSize: 15)),
          const SizedBox(height: 10),
        ],
        const Text(
          'En signant, vous acceptez les termes du contrat tels qu\'ils vous ont été présentés. '
          'Un horodatage et votre adresse IP sont enregistrés pour preuve.',
          style: TextStyle(fontSize: 12.5, color: Colors.black54),
        ),
        const SizedBox(height: 16),

        // OTP ───────────────────────────────────────────────────────────
        if (otpNeeded) ...[
          Container(
            padding: const EdgeInsets.all(14),
            decoration: BoxDecoration(
              color: const Color(0xFFFFFBEB),
              border: Border.all(color: const Color(0xFFF59E0B)),
              borderRadius: BorderRadius.circular(12),
            ),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  'Vérification par code SMS requise' +
                      (v.signerPhoneHint != null && v.signerPhoneHint!.isNotEmpty
                          ? ' (${v.signerPhoneHint})'
                          : ''),
                  style: const TextStyle(fontWeight: FontWeight.w800),
                ),
                const SizedBox(height: 8),
                if (!_otpSent)
                  FilledButton.icon(
                    onPressed: _busy ? null : _sendOtp,
                    icon: const Icon(Icons.sms),
                    label: const Text('Recevoir le code par SMS'),
                  )
                else ...[
                  TextField(
                    controller: _otpCtl,
                    keyboardType: TextInputType.number,
                    maxLength: 6,
                    decoration: const InputDecoration(
                      labelText: 'Code à 6 chiffres',
                      border: OutlineInputBorder(),
                      isDense: true,
                      counterText: '',
                    ),
                  ),
                  const SizedBox(height: 8),
                  Row(
                    children: [
                      Expanded(
                        child: FilledButton(
                          onPressed: _busy ? null : _verifyOtp,
                          child: const Text('Vérifier'),
                        ),
                      ),
                      const SizedBox(width: 8),
                      TextButton(
                        onPressed: _busy ? null : _sendOtp,
                        child: const Text('Renvoyer'),
                      ),
                    ],
                  ),
                ],
              ],
            ),
          ),
          const SizedBox(height: 16),
        ],

        // Nom du signataire + pad ──────────────────────────────────────
        TextField(
          controller: _nameCtl,
          enabled: !_busy && !otpNeeded,
          decoration: const InputDecoration(
            labelText: 'Nom complet du signataire',
            border: OutlineInputBorder(),
            isDense: true,
          ),
        ),
        const SizedBox(height: 12),
        Opacity(
          opacity: otpNeeded ? 0.45 : 1,
          child: IgnorePointer(
            ignoring: otpNeeded,
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const Text('Tracez votre signature ci-dessous',
                    style: TextStyle(fontSize: 12.5, color: Colors.black54)),
                const SizedBox(height: 6),
                SignaturePad(
                  key: _padKey,
                  height: 180,
                  onChanged: (hasStrokes) =>
                      setState(() => _hasStrokes = hasStrokes),
                ),
                const SizedBox(height: 6),
                Align(
                  alignment: Alignment.centerRight,
                  child: TextButton.icon(
                    onPressed: _busy
                        ? null
                        : () {
                            _padKey.currentState?.clear();
                            setState(() => _hasStrokes = false);
                          },
                    icon: const Icon(Icons.restart_alt, size: 16),
                    label: const Text('Effacer'),
                  ),
                ),
              ],
            ),
          ),
        ),

        if (_error != null) ...[
          const SizedBox(height: 10),
          Text(_error!,
              style: const TextStyle(
                  color: Colors.red, fontWeight: FontWeight.w700)),
        ],

        const SizedBox(height: 14),
        FilledButton.icon(
          onPressed: _busy || otpNeeded || !_hasStrokes ? null : _submit,
          icon: const Icon(Icons.verified),
          label: _busy
              ? const Text('Enregistrement…')
              : const Text('Confirmer et signer'),
          style: FilledButton.styleFrom(
            minimumSize: const Size.fromHeight(50),
            backgroundColor: const Color(0xFF059669),
          ),
        ),
      ],
    );
  }
}
