import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../contracts/data/contract_dto.dart';
import 'sinistre_dto.dart';

class SinistresRepo {
  SinistresRepo(this._api);
  final ApiClient _api;

  /// `mine` (spec §11.4) : l'agent terrain ne voit que les sinistres qu'il a
  /// déclarés, où il est conducteur, ou rattachés à ses contrats.
  Future<List<SinistreDto>> list({String? status, String? vehicleId, bool mine = false}) async {
    final data = await _api.getData('/accidents', query: {
      'per_page': 100,
      if (mine) 'mine': 1,
      if (status != null && status.isNotEmpty) 'status': status,
      if (vehicleId != null && vehicleId.isNotEmpty) 'vehicle_id': vehicleId,
    });
    if (data is! List) return const [];
    return data
        .whereType<Map>()
        .map((e) => SinistreDto.fromJson(e.map((k, v) => MapEntry(k.toString(), v))))
        .toList();
  }

  Future<SinistreDto> show(String id) async {
    final data = await _api.getData('/accidents/$id');
    final map = data is Map
        ? data.map((k, v) => MapEntry(k.toString(), v))
        : <String, dynamic>{};
    return SinistreDto.fromJson(map);
  }

  /// Declare a new accident for a vehicle. Returns the created sinistre.
  Future<SinistreDto> declare({
    required String vehicleId,
    required DateTime accidentDate,
    required String severity,
    String? location,
    String? description,
    String? responsibleParty,
    String? contractId,
    String? policeReportNumber,
    double? estimatedDamageCost,
    String? thirdPartyName,
    String? thirdPartyCin,
    String? thirdPartyInsurer,
    String? thirdPartyPolicyNumber,
    String? thirdPartyLicensePlate,
    double? locationLat,
    double? locationLng,
  }) async {
    final res = await _api.raw.post('/vehicles/$vehicleId/accidents', data: {
      'accident_date': accidentDate.toIso8601String().split('T').first,
      'severity': severity,
      if (location != null && location.isNotEmpty) 'location': location,
      if (description != null && description.isNotEmpty) 'description': description,
      if (responsibleParty != null && responsibleParty.isNotEmpty)
        'responsible_party': responsibleParty,
      if (contractId != null && contractId.isNotEmpty) 'contract_id': contractId,
      if (policeReportNumber != null && policeReportNumber.isNotEmpty)
        'police_report_number': policeReportNumber,
      if (estimatedDamageCost != null) 'estimated_damage_cost': estimatedDamageCost,
      if (thirdPartyName != null && thirdPartyName.isNotEmpty)
        'third_party_name': thirdPartyName,
      if (thirdPartyCin != null && thirdPartyCin.isNotEmpty)
        'third_party_cin': thirdPartyCin,
      if (thirdPartyInsurer != null && thirdPartyInsurer.isNotEmpty)
        'third_party_insurer': thirdPartyInsurer,
      if (thirdPartyPolicyNumber != null && thirdPartyPolicyNumber.isNotEmpty)
        'third_party_policy_number': thirdPartyPolicyNumber,
      if (thirdPartyLicensePlate != null && thirdPartyLicensePlate.isNotEmpty)
        'third_party_license_plate': thirdPartyLicensePlate,
      if (locationLat != null) 'location_lat': locationLat,
      if (locationLng != null) 'location_lng': locationLng,
    });
    final body = res.data is Map ? (res.data as Map)['data'] : null;
    return SinistreDto.fromJson(
      body is Map ? body.map((k, v) => MapEntry(k.toString(), v)) : <String, dynamic>{},
    );
  }

  /// Multi-photo upload (max 10, 10 MB each). Phase can be `on_site` or omitted.
  Future<void> uploadPhotos(
    String accidentId, {
    required List<MultipartFile> files,
    double? latitude,
    double? longitude,
  }) async {
    final form = FormData();
    if (latitude != null) form.fields.add(MapEntry('latitude', latitude.toString()));
    if (longitude != null) form.fields.add(MapEntry('longitude', longitude.toString()));
    for (final f in files) {
      form.files.add(MapEntry('files[]', f));
    }
    await _api.raw.post('/accidents/$accidentId/photos', data: form);
  }

  /// Single-document upload (constat, PV police, devis, etc.).
  /// `type` must be one of photo|amicable_report|police_report|expert_report|
  /// repair_quote|repair_invoice|insurer_decision|other.
  Future<void> uploadDocument(
    String accidentId, {
    required MultipartFile file,
    required String type,
    DateTime? capturedAt,
    double? latitude,
    double? longitude,
  }) async {
    final form = FormData();
    form.fields.add(MapEntry('type', type));
    if (capturedAt != null) {
      form.fields.add(MapEntry('captured_at', capturedAt.toIso8601String()));
    }
    if (latitude != null) form.fields.add(MapEntry('latitude', latitude.toString()));
    if (longitude != null) form.fields.add(MapEntry('longitude', longitude.toString()));
    form.files.add(MapEntry('file', file));
    await _api.raw.post('/accidents/$accidentId/documents', data: form);
  }

  /// Move the accident forward in the workflow. Also used to stamp the
  /// insurer-declaration moment (to_status: documented + note).
  Future<SinistreDto> transition(
    String accidentId, {
    required String toStatus,
    String? note,
    String? insuranceClaimNumber,
    double? finalCost,
  }) async {
    final res = await _api.raw.post('/accidents/$accidentId/transition', data: {
      'to_status': toStatus,
      if (note != null && note.isNotEmpty) 'note': note,
      if (insuranceClaimNumber != null && insuranceClaimNumber.isNotEmpty)
        'insurance_claim_number': insuranceClaimNumber,
      if (finalCost != null) 'final_cost': finalCost,
    });
    final body = res.data is Map ? (res.data as Map)['data'] : null;
    return SinistreDto.fromJson(
      body is Map ? body.map((k, v) => MapEntry(k.toString(), v)) : <String, dynamic>{},
    );
  }

  /// Patch fields that aren't workflow — notably `declared_to_insurer_at`
  /// + `insurance_claim_number` when the agent assigns the file to the
  /// insurer from the field.
  Future<SinistreDto> patch(
    String accidentId,
    Map<String, dynamic> fields,
  ) async {
    final res = await _api.raw.patch('/accidents/$accidentId', data: fields);
    final body = res.data is Map ? (res.data as Map)['data'] : null;
    return SinistreDto.fromJson(
      body is Map ? body.map((k, v) => MapEntry(k.toString(), v)) : <String, dynamic>{},
    );
  }

  /// GET /accidents/{id}/pdf — génère (et archive) la déclaration assureur
  /// (`declaration`) ou le dossier interne (`summary`) et renvoie les octets.
  Future<Uint8List> pdfBytes(String accidentId, {String layout = 'declaration'}) async {
    final res = await _api.raw.get(
      '/accidents/$accidentId/pdf',
      queryParameters: {'layout': layout},
      options: Options(responseType: ResponseType.bytes),
    );
    final data = res.data;
    if (data is! List<int>) {
      throw Exception('Téléchargement : format octets inattendu.');
    }
    return Uint8List.fromList(data);
  }

  /// Contrat en cours sur un véhicule (pour rattacher le sinistre au client
  /// qui l'avait au moment du choc). Null s'il n'y en a pas.
  Future<ContractDto?> activeContractForVehicle(String vehicleId) async {
    final data = await _api.getData('/contracts', query: {
      'vehicle_id': vehicleId,
      'per_page': 20,
    });
    if (data is! List) return null;
    const live = {'active', 'approved', 'signed'};
    for (final m in data.whereType<Map>()) {
      final c = ContractDto.fromJson(m.map((k, v) => MapEntry(k.toString(), v)));
      if (live.contains(c.status.toLowerCase())) return c;
    }
    return null;
  }
}

final sinistresRepoProvider = Provider<SinistresRepo>(
  (ref) => SinistresRepo(ref.watch(apiClientProvider)),
);

/// Liste complète (onglet véhicule, back-office).
final sinistresListProvider =
    FutureProvider.autoDispose<List<SinistreDto>>((ref) async {
  return ref.watch(sinistresRepoProvider).list();
});

/// Liste du module Sinistres : `mine` = vue restreinte agent terrain.
final sinistresModuleListProvider =
    FutureProvider.autoDispose.family<List<SinistreDto>, bool>((ref, mine) async {
  return ref.watch(sinistresRepoProvider).list(mine: mine);
});

final sinistreDetailProvider =
    FutureProvider.autoDispose.family<SinistreDto, String>((ref, id) async {
  return ref.watch(sinistresRepoProvider).show(id);
});
