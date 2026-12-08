import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/offline/client_uuid.dart';
import '../../../core/offline/offline_cache.dart';
import 'customer_detail_dto.dart';
import 'customer_dossier_dto.dart';
import 'customer_dto.dart';

class CustomersRepo {
  CustomersRepo(
    this._api, {
    this.cache,
    this.onOffline,
    this.onOnline,
    this.enqueueOp,
  });
  final ApiClient _api;
  final OfflineCache? cache;
  final void Function(DateTime cachedAt, String label)? onOffline;
  final void Function()? onOnline;
  final Future<void> Function(PendingOp op)? enqueueOp;

  Future<List<CustomerDto>> list({
    int perPage = 100,
    String? type,
    String? kycStatus,
    String? riskLevel,
    bool? isBlacklisted,
    String? branchId,
  }) async {
    final query = <String, dynamic>{'per_page': perPage};
    if (type != null && type.isNotEmpty) query['type'] = type;
    if (kycStatus != null && kycStatus.isNotEmpty) {
      query['kyc_status'] = kycStatus;
    }
    if (riskLevel != null && riskLevel.isNotEmpty) {
      query['risk_level'] = riskLevel;
    }
    if (isBlacklisted != null) {
      query['is_blacklisted'] = isBlacklisted ? 'true' : 'false';
    }
    if (branchId != null && branchId.isNotEmpty) query['branch_id'] = branchId;
    final cacheKey = 'customers.list.${type ?? ''}.${kycStatus ?? ''}.${riskLevel ?? ''}.${isBlacklisted ?? ''}.${branchId ?? ''}.$perPage';
    try {
      final data = await _api.getData('/customers', query: query);
      final list = data is List ? data : const [];
      cache?.writeJson(cacheKey, list);
      onOnline?.call();
      return list
          .whereType<Map<String, dynamic>>()
          .map(CustomerDto.fromJson)
          .toList();
    } catch (e) {
      if (!OfflineCache.isOfflineError(e)) rethrow;
      final hit = cache?.readJson(cacheKey);
      if (hit == null) rethrow;
      onOffline?.call(hit.at, 'Clients');
      final list = hit.payload is List ? hit.payload as List : const [];
      return list
          .whereType<Map>()
          .map((m) => m.map((k, v) => MapEntry(k.toString(), v)))
          .map(CustomerDto.fromJson)
          .toList();
    }
  }

  /// Dossier complet d'un client : adresses, contacts, KYC, blacklist, notes,
  /// contrats, paiements, risque — tout en un appel.
  Future<CustomerDossierDto> fetchDossier(String id) async {
    final data = await _api.getData('/customers/$id/dossier');
    final map = data is Map<String, dynamic>
        ? data
        : (data as Map).map((k, v) => MapEntry(k.toString(), v));
    return CustomerDossierDto.fromJson(map);
  }

  Future<void> addNote(String customerId, String body) async {
    await _api.raw.post('/customers/$customerId/notes', data: {
      'body': body,
    });
  }

  Future<CustomerDetailDto> fetchDetail(String id) async {
    final data = await _api.getData('/customers/$id');
    final map = data is Map<String, dynamic>
        ? data
        : (data as Map).map((k, v) => MapEntry(k.toString(), v));
    final detail = CustomerDetailDto.fromJson(map);
    // Le solde arrive sur un endpoint séparé pour ne pas alourdir la fiche —
    // on le charge en parallèle, et on tolère son échec (403 par exemple).
    try {
      final b = await _api.getData('/customers/$id/balance');
      if (b is Map) {
        final bm = b is Map<String, dynamic>
            ? b
            : b.map((k, v) => MapEntry(k.toString(), v));
        return detail.copyWith(balance: CustomerBalanceDto.fromJson(bm));
      }
    } catch (_) {
      // Pas de solde affiché, pas de blocage.
    }
    return detail;
  }

  /// Cherche un client déjà en base à partir d'un numéro de pièce. Évite les
  /// doublons quand on scanne la CIN d'un client qui est déjà client.
  Future<CustomerDto?> lookup({String? cin, String? license}) async {
    final params = <String, dynamic>{};
    if (cin != null && cin.isNotEmpty) params['national_id_number'] = cin;
    if (license != null && license.isNotEmpty) {
      params['driving_license_number'] = license;
    }
    if (params.isEmpty) return null;
    try {
      final data = await _api.getData('/customers/lookup', query: params);
      if (data is Map) {
        final m = data is Map<String, dynamic>
            ? data
            : data.map((k, v) => MapEntry(k.toString(), v));
        if (m['id'] != null) return CustomerDto.fromJson(m);
      }
    } catch (_) {}
    return null;
  }

  Future<CustomerDto> create({
    required Map<String, dynamic> body,
  }) async {
    final payload = Map<String, dynamic>.from(body);
    final cid = (payload['id']?.toString().isNotEmpty ?? false)
        ? payload['id'].toString()
        : clientUuid();
    payload['id'] = cid;
    try {
      final data = await _api.postData('/customers', body: payload);
      onOnline?.call();
      final m = data is Map<String, dynamic>
          ? data
          : (data as Map).map((k, v) => MapEntry(k.toString(), v));
      return CustomerDto.fromJson(m);
    } catch (e) {
      if (!OfflineCache.isOfflineError(e) || enqueueOp == null) rethrow;
      final ind = payload['individual_profile'];
      final comp = payload['company_profile'];
      final name = ind is Map
          ? [ind['first_name'], ind['last_name']].where((e) => e != null && '$e'.isNotEmpty).join(' ').trim()
          : (comp is Map
              ? (comp['trade_name'] ?? comp['legal_name'] ?? '').toString()
              : '');
      final optimistic = <String, dynamic>{
        'id': cid,
        'customer_code': 'LOCAL-${cid.substring(0, 6).toUpperCase()}',
        'customer_type': payload['customer_type'],
        'status': payload['status'] ?? 'active',
        'risk_level': payload['risk_level'] ?? 'normal',
        'display_name': name,
        if (ind is Map) 'individual_profile': ind,
        if (comp is Map) 'company_profile': comp,
        '_pending_sync': true,
      };
      await enqueueOp!.call(PendingOp(
        id: cid,
        method: 'POST',
        path: '/customers',
        enqueuedAt: DateTime.now(),
        body: payload,
        label: 'Création client ${optimistic['customer_code']}',
        entityKind: 'customer',
        optimistic: optimistic,
      ));
      return CustomerDto.fromJson(optimistic);
    }
  }

  /// Lance l'OCR sur un fichier et attend le résultat.
  /// Sur mobile on peut passer `filePath` (dart:io dispo) ; sur le web il
  /// faut passer `fileBytes` + `fileName` (dart:io absent — MultipartFile.
  /// fromFile throw sinon).
  Future<Map<String, dynamic>> scanDocument({
    String? filePath,
    List<int>? fileBytes,
    String? fileName,
    /// Type d'indication envoyé au parser. `null` ou vide laisse le parser
    /// détecter la nature du document (CIN vs passeport, par exemple).
    String? type,
  }) async {
    final MultipartFile multipart;
    if (fileBytes != null) {
      multipart = MultipartFile.fromBytes(
        fileBytes,
        filename: fileName ?? 'upload.jpg',
      );
    } else if (filePath != null) {
      multipart = await MultipartFile.fromFile(filePath);
    } else {
      throw ArgumentError('scanDocument: filePath or fileBytes is required');
    }
    final uploadForm = <String, dynamic>{'file': multipart};
    if (type != null && type.isNotEmpty) uploadForm['document_type'] = type;
    final upload = await _api.raw.post(
      '/document-reader/uploads',
      data: FormData.fromMap(uploadForm),
    );
    final uploadData = upload.data['data'] ?? upload.data;
    final docId = (uploadData is Map ? uploadData['id'] : null)?.toString();
    if (docId == null) {
      throw Exception('Réponse upload sans identifiant.');
    }

    // Déclenche l'OCR en mode synchrone (comme le web : évite les
    // faux négatifs si le worker de file tombe) puis on interroge jusqu'à
    // ce que le serveur ait fini.
    final extractBody = <String, dynamic>{'sync': true};
    if (type != null && type.isNotEmpty) extractBody['document_type'] = type;
    await _api.raw.post('/document-reader/documents/$docId/extract',
        data: extractBody);

    const maxTries = 60;
    for (var i = 0; i < maxTries; i++) {
      await Future<void>.delayed(
          Duration(seconds: i < 10 ? 1 : 3));
      final poll = await _api.getData('/document-reader/documents/$docId');
      if (poll is Map) {
        final p = poll is Map<String, dynamic>
            ? poll
            : poll.map((k, v) => MapEntry(k.toString(), v));
        final status = p['status']?.toString();
        if (status == 'extracted' || status == 'validated') {
          final extraction = p['extraction'];
          final data = extraction is Map ? extraction['extracted_data'] : null;
          return {
            'document_id': docId,
            // Le backend met à jour `document_type` avec le type détecté
            // (ex. : scan passeport déposé sans indication).
            'document_type': p['document_type']?.toString(),
            'fields': data is Map ? Map<String, dynamic>.from(data) : {},
          };
        }
        if (status == 'failed') {
          throw Exception(p['error_message']?.toString() ?? 'OCR en échec.');
        }
      }
    }
    throw Exception('OCR trop long — réessayez.');
  }

  Future<void> linkDocument({
    required String documentId,
    required String customerId,
  }) async {
    await _api.raw.post(
      '/document-reader/documents/$documentId/link',
      data: {
        'entity_type': 'customer',
        'entity_id': customerId,
      },
    );
  }
}

final customersRepoProvider = Provider<CustomersRepo>((ref) {
  final cache = ref.watch(offlineCacheProvider);
  final api = ref.watch(apiClientProvider);
  return CustomersRepo(
    api,
    cache: cache,
    onOffline: (at, label) =>
        ref.read(offlineStatusProvider.notifier).markOffline(at, label),
    onOnline: () {
      ref.read(offlineStatusProvider.notifier).markOnline();
      final pending = ref.read(pendingQueueProvider);
      if (pending.isNotEmpty) {
        ref.read(pendingQueueProvider.notifier).flush(api.raw);
      }
    },
    enqueueOp: (op) => ref.read(pendingQueueProvider.notifier).enqueue(op),
  );
});

final customersListProvider = FutureProvider<List<CustomerDto>>((ref) async {
  final f = ref.watch(customerListFiltersProvider);
  final list = await ref.watch(customersRepoProvider).list(
        type: f.type,
        kycStatus: f.kycStatus,
        riskLevel: f.riskLevel,
        isBlacklisted: f.isBlacklisted,
      );
  // Fusion des créations hors ligne en attente de synchro, comme pour
  // les réservations : tant que le flush n'a pas eu lieu, l'agent voit
  // le client qu'il vient d'enregistrer, marqué `_pending_sync`.
  final pending = ref.watch(pendingQueueProvider);
  if (pending.isEmpty) return list;
  final seen = {for (final c in list) c.id};
  final optimistic = pending
      .where((op) => op.entityKind == 'customer' && op.optimistic != null)
      .where((op) => !seen.contains(op.id))
      .map((op) => CustomerDto.fromJson(op.optimistic!))
      .toList();
  return [...optimistic, ...list];
});

final customerDetailProvider =
    FutureProvider.family<CustomerDetailDto, String>((ref, id) {
  return ref.watch(customersRepoProvider).fetchDetail(id);
});

/// Filtres de la liste des clients, partagés par l'écran et le provider.
class CustomerListFilters {
  const CustomerListFilters({
    this.type = '',
    this.kycStatus = '',
    this.riskLevel = '',
    this.isBlacklisted,
  });

  final String type;
  final String kycStatus;
  final String riskLevel;
  final bool? isBlacklisted;

  CustomerListFilters copyWith({
    String? type,
    String? kycStatus,
    String? riskLevel,
    Object? isBlacklisted = _unset,
  }) {
    return CustomerListFilters(
      type: type ?? this.type,
      kycStatus: kycStatus ?? this.kycStatus,
      riskLevel: riskLevel ?? this.riskLevel,
      isBlacklisted: isBlacklisted == _unset
          ? this.isBlacklisted
          : isBlacklisted as bool?,
    );
  }

  @override
  bool operator ==(Object other) =>
      other is CustomerListFilters &&
      other.type == type &&
      other.kycStatus == kycStatus &&
      other.riskLevel == riskLevel &&
      other.isBlacklisted == isBlacklisted;

  @override
  int get hashCode =>
      Object.hash(type, kycStatus, riskLevel, isBlacklisted);
}

const _unset = Object();

final customerListFiltersProvider =
    StateProvider<CustomerListFilters>((ref) => const CustomerListFilters());

final customerDossierProvider =
    FutureProvider.family<CustomerDossierDto, String>(
        (ref, id) => ref.watch(customersRepoProvider).fetchDossier(id));
