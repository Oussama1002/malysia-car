import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';

/// Un snapshot « côté agent » d'une demande de signature, tel que renvoyé par
/// `GET /v1/contracts/{id}/signature-requests`. Pas de proxy complet : on
/// garde ce que l'écran du contrat et le flow de signature utilisent.
class SignatureRequestDto {
  const SignatureRequestDto({
    required this.id,
    required this.status,
    this.token,
    this.signerName,
    this.signerPhone,
    this.signingUrl,
    this.signedAt,
    this.signedDocumentId,
    this.otpVerifiedAt,
  });

  final String id;
  final String status; // sent_for_signature | signed | rejected | expired
  final String? token;
  final String? signerName;
  final String? signerPhone;
  final String? signingUrl;
  final DateTime? signedAt;
  final String? signedDocumentId;
  final DateTime? otpVerifiedAt;

  bool get isSignable =>
      status == 'sent_for_signature' && (token != null && token!.isNotEmpty);

  factory SignatureRequestDto.fromJson(Map<String, dynamic> j) {
    DateTime? d(dynamic v) =>
        v == null ? null : DateTime.tryParse(v.toString());
    return SignatureRequestDto(
      id: j['id']?.toString() ?? '',
      status: j['status']?.toString() ?? 'sent_for_signature',
      token: j['token']?.toString(),
      signerName: j['signer_name']?.toString(),
      signerPhone: j['signer_phone']?.toString(),
      signingUrl: j['signing_url']?.toString(),
      signedAt: d(j['signed_at']),
      signedDocumentId: j['signed_document_id']?.toString(),
      otpVerifiedAt: d(j['otp_verified_at']),
    );
  }
}

/// La vue côté signeur (`GET /v1/public/signature/{token}`) : masque et
/// expose seulement ce que l'UI de signature a besoin de savoir pour
/// orchestrer OTP + signature.
class PublicSignatureView {
  const PublicSignatureView({
    required this.status,
    required this.isSignable,
    required this.isExpired,
    required this.otpRequired,
    required this.otpVerified,
    this.signerName,
    this.signerPhoneHint,
    this.hasSignedPdf = false,
    this.expiresAt,
    this.contractNumber,
  });

  final String status;
  final bool isSignable;
  final bool isExpired;
  final bool otpRequired;
  final bool otpVerified;
  final String? signerName;
  final String? signerPhoneHint;
  final bool hasSignedPdf;
  final DateTime? expiresAt;
  final String? contractNumber;

  factory PublicSignatureView.fromJson(Map<String, dynamic> j) {
    final contract = j['contract'];
    return PublicSignatureView(
      status: j['status']?.toString() ?? 'sent_for_signature',
      isSignable: j['is_signable'] == true,
      isExpired: j['is_expired'] == true,
      otpRequired: j['otp_required'] == true,
      otpVerified: j['otp_verified'] == true,
      signerName: j['signer_name']?.toString(),
      signerPhoneHint: j['signer_phone_hint']?.toString(),
      hasSignedPdf: j['has_signed_pdf'] == true,
      expiresAt: j['expires_at'] == null
          ? null
          : DateTime.tryParse(j['expires_at'].toString()),
      contractNumber: contract is Map
          ? contract['contract_number']?.toString()
          : null,
    );
  }
}

class SignatureRepo {
  SignatureRepo(this._api);
  final ApiClient _api;

  /// Liste les demandes de signature d'un contrat (ordre décroissant).
  Future<List<SignatureRequestDto>> list(String contractId) async {
    final data = await _api.getData('/contracts/$contractId/signature-requests');
    if (data is! List) return const [];
    return data
        .whereType<Map>()
        .map((m) => m.map((k, v) => MapEntry(k.toString(), v)))
        .map(SignatureRequestDto.fromJson)
        .toList();
  }

  /// Crée une demande de signature pour un contrat (serveur renvoie le token).
  Future<SignatureRequestDto> create({
    required String contractId,
    String? signerName,
    String? signerPhone,
    String? signerEmail,
    int expiresInDays = 7,
  }) async {
    final res = await _api.raw.post(
      '/contracts/$contractId/signature-requests',
      data: {
        if (signerName != null && signerName.isNotEmpty) 'signer_name': signerName,
        if (signerPhone != null && signerPhone.isNotEmpty) 'signer_phone': signerPhone,
        if (signerEmail != null && signerEmail.isNotEmpty) 'signer_email': signerEmail,
        'expires_in_days': expiresInDays,
      },
    );
    final raw = res.data is Map && (res.data as Map).containsKey('data')
        ? (res.data as Map)['data']
        : res.data;
    final m = raw is Map
        ? raw.map((k, v) => MapEntry(k.toString(), v))
        : <String, dynamic>{};
    return SignatureRequestDto.fromJson(m);
  }

  // ─── Public (token-driven) endpoints ────────────────────────────────────
  //
  // Mêmes endpoints que ceux consommés par le web PublicSignaturePage.
  // L'intercepteur Dio y attache l'Authorization — Laravel l'ignore pour
  // les routes publiques, ça ne gêne rien.

  Future<PublicSignatureView> publicShow(String token) async {
    final data = await _api.getData('/public/signature/$token');
    final m = data is Map
        ? data.map((k, v) => MapEntry(k.toString(), v))
        : <String, dynamic>{};
    return PublicSignatureView.fromJson(m);
  }

  Future<void> sendOtp(String token) async {
    await _api.raw.post('/public/signature/$token/send-otp');
  }

  Future<void> verifyOtp(String token, String code) async {
    await _api.raw.post('/public/signature/$token/verify-otp', data: {
      'code': code,
    });
  }

  /// Signe. `signatureDataUri` doit être une data-URL "data:image/png;base64,…".
  Future<Map<String, dynamic>> sign(
    String token, {
    required String signerName,
    required String signatureDataUri,
  }) async {
    final res = await _api.raw.post('/public/signature/$token/sign', data: {
      'signer_name': signerName,
      'signature_image': signatureDataUri,
      'accept': true,
    });
    final raw = res.data is Map && (res.data as Map).containsKey('data')
        ? (res.data as Map)['data']
        : res.data;
    return raw is Map
        ? raw.map((k, v) => MapEntry(k.toString(), v))
        : <String, dynamic>{};
  }

  Future<void> reject(String token, {String? reason}) async {
    await _api.raw.post('/public/signature/$token/reject', data: {
      if (reason != null && reason.isNotEmpty) 'reason': reason,
    });
  }
}

final signatureRepoProvider = Provider<SignatureRepo>((ref) {
  return SignatureRepo(ref.watch(apiClientProvider));
});

final contractSignatureRequestsProvider =
    FutureProvider.family<List<SignatureRequestDto>, String>(
        (ref, contractId) =>
            ref.watch(signatureRepoProvider).list(contractId));
