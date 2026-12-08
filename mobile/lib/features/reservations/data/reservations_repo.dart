import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/offline/client_uuid.dart';
import '../../../core/offline/offline_cache.dart';
import '../../contracts/data/contract_dto.dart';
import '../../contracts/data/contracts_repo.dart';
import '../../customers/data/customer_dto.dart';
import '../../customers/data/customers_repo.dart';
import '../../vehicles/data/vehicle_dto.dart';
import '../../vehicles/data/vehicles_repo.dart';
import 'reservation_detail_dto.dart';
import 'reservation_dto.dart';

class ReservationsRepo {
  ReservationsRepo(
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

  /// Rejoue le POST/DELETE sinon enfile si hors ligne. Renvoie vrai
  /// quand l'action a été acceptée (soit exécutée côté serveur, soit mise
  /// en file pour synchronisation). Les erreurs applicatives remontent
  /// comme avant.
  Future<bool> _queueable({
    required String method,
    required String path,
    required String label,
    Map<String, dynamic>? body,
  }) =>
      OfflineCache.runOrQueue(
        dio: _api.raw,
        method: method,
        path: path,
        label: label,
        body: body,
        enqueueOp: enqueueOp,
        onOnline: onOnline,
      );

  Future<Map<String, dynamic>> checkAvailability({
    required String vehicleId,
    required String startAt,
    required String endAt,
    String? ignoreReservationId,
  }) async {
    final query = <String, dynamic>{
      'vehicle_id': vehicleId,
      'start_at': startAt,
      'end_at': endAt,
      if (ignoreReservationId != null)
        'ignore_reservation_id': ignoreReservationId,
    };
    final data = await _api.getData('/rentals/availability', query: query);
    if (data is Map<String, dynamic>) return data;
    if (data is Map) return data.map((k, v) => MapEntry(k.toString(), v));
    return const {};
  }

  Future<Map<String, dynamic>> createReservation(Map<String, dynamic> body) async {
    // Toujours stamper un UUID client avant d'appeler l'API : si le POST
    // réussit, le backend accepte cet id (idempotent) ; s'il échoue sur
    // un fault réseau, on enfile l'op avec le même id et le flush
    // produira la ligne serveur sous exactement cette clé.
    final payload = Map<String, dynamic>.from(body);
    final cid = (payload['id']?.toString().isNotEmpty ?? false)
        ? payload['id'].toString()
        : clientUuid();
    payload['id'] = cid;
    try {
      final data = await _api.postData('/reservations', body: payload);
      onOnline?.call();
      if (data is Map<String, dynamic>) return data;
      if (data is Map) return data.map((k, v) => MapEntry(k.toString(), v));
      return {'id': cid, ...payload};
    } catch (e) {
      if (!OfflineCache.isOfflineError(e) || enqueueOp == null) rethrow;
      // Optimistic snapshot : ce qu'on va afficher dans la liste tant que
      // le flush n'a pas eu lieu (statut 'draft', marquage pending).
      final optimistic = <String, dynamic>{
        'id': cid,
        'status': payload['is_draft'] == true ? 'draft' : 'reserved',
        'reservation_number': 'LOCAL-${cid.substring(0, 6).toUpperCase()}',
        'customer_id': payload['customer_id'],
        'vehicle_id': payload['vehicle_id'],
        'reservation_type': payload['reservation_type'],
        'desired_start_at': payload['desired_start_at'],
        'desired_end_at': payload['desired_end_at'],
        'estimated_price': payload['estimated_price'],
        '_pending_sync': true,
      };
      await enqueueOp!.call(PendingOp(
        id: cid,
        method: 'POST',
        path: '/reservations',
        enqueuedAt: DateTime.now(),
        body: payload,
        label: 'Création réservation ${optimistic['reservation_number']}',
        entityKind: 'reservation',
        optimistic: optimistic,
      ));
      return optimistic;
    }
  }

  Future<ReservationDetailDto> fetchDetail(String id) async {
    final cacheKey = 'reservations.detail.$id';
    dynamic data;
    try {
      data = await _api.getData('/reservations/$id');
      cache?.writeJson(cacheKey, data);
      onOnline?.call();
    } catch (e) {
      if (!OfflineCache.isOfflineError(e)) rethrow;
      final hit = cache?.readJson(cacheKey);
      if (hit == null) rethrow;
      onOffline?.call(hit.at, 'Réservation');
      data = hit.payload;
    }
    final map = data is Map<String, dynamic>
        ? data
        : (data as Map).map((k, v) => MapEntry(k.toString(), v));
    return ReservationDetailDto.fromJson(map);
  }

  Future<List<ReservationDto>> list({int perPage = 50}) async {
    final cacheKey = 'reservations.list.$perPage';
    try {
      final data = await _api.getData('/reservations', query: {'per_page': perPage});
      final list = data is List ? data : const [];
      cache?.writeJson(cacheKey, list);
      onOnline?.call();
      return list
          .whereType<Map<String, dynamic>>()
          .map(ReservationDto.fromJson)
          .toList();
    } catch (e) {
      if (!OfflineCache.isOfflineError(e)) rethrow;
      final hit = cache?.readJson(cacheKey);
      if (hit == null) rethrow;
      onOffline?.call(hit.at, 'Réservations');
      final list = hit.payload is List ? hit.payload as List : const [];
      return list
          .whereType<Map>()
          .map((m) => m.map((k, v) => MapEntry(k.toString(), v)))
          .map(ReservationDto.fromJson)
          .toList();
    }
  }

  // ---------------------------------------------------------------------------
  // Actions (POST) — toutes identiques à `opsApi` côté web.
  // ---------------------------------------------------------------------------

  Future<void> validateReservation(String id, {String? vehicleId}) async {
    await _queueable(
      method: 'POST',
      path: '/reservations/$id/validate',
      body: vehicleId != null ? {'vehicle_id': vehicleId} : null,
      label: 'Validation réservation $id',
    );
  }

  Future<void> confirmReservation(String id) async {
    await _queueable(
      method: 'POST',
      path: '/reservations/$id/confirm',
      label: 'Confirmation réservation $id',
    );
  }

  Future<void> cancelReservation(String id) async {
    await _queueable(
      method: 'POST',
      path: '/reservations/$id/cancel',
      label: 'Annulation réservation $id',
    );
  }

  Future<void> deleteReservation(String id) async {
    await _queueable(
      method: 'DELETE',
      path: '/reservations/$id',
      label: 'Suppression réservation $id',
    );
  }

  Future<void> handoverPickup(String id, Map<String, dynamic> body) async {
    await _queueable(
      method: 'POST',
      path: '/reservations/$id/handover-pickup',
      body: body,
      label: 'Remise véhicule $id',
    );
  }

  Future<void> handoverReturn(String id, Map<String, dynamic> body) async {
    await _queueable(
      method: 'POST',
      path: '/reservations/$id/handover-return',
      body: body,
      label: 'Restitution véhicule $id',
    );
  }

  Future<void> requestExtension(String id, Map<String, dynamic> body) async {
    await _queueable(
      method: 'POST',
      path: '/reservations/$id/request-extension',
      body: body,
      label: 'Demande prolongation $id',
    );
  }

  Future<void> damageReport(String id, Map<String, dynamic> body) async {
    await _queueable(
      method: 'POST',
      path: '/reservations/$id/damage-report',
      body: body,
      label: 'Déclaration dommages $id',
    );
  }

  Future<Map<String, dynamic>> closeBilling(
      String id, Map<String, dynamic> body) async {
    try {
      final res = await _api.raw.post('/reservations/$id/close-billing', data: body);
      onOnline?.call();
      final body0 = res.data is Map ? (res.data as Map) : const {};
      return body0.map((k, v) => MapEntry(k.toString(), v));
    } catch (e) {
      if (!OfflineCache.isOfflineError(e) || enqueueOp == null) rethrow;
      await enqueueOp!.call(PendingOp(
        id: '${DateTime.now().microsecondsSinceEpoch}',
        method: 'POST',
        path: '/reservations/$id/close-billing',
        enqueuedAt: DateTime.now(),
        body: body,
        label: 'Clôture facturation $id',
      ));
      // Pas de retour serveur : on renvoie un placeholder pour que
      // l'écran continue sans erreur.
      return {'queued': true};
    }
  }

  // ---------------------------------------------------------------------------
  // Vehicle swap — même endpoints que le web (/vehicle-swaps/*).
  // ---------------------------------------------------------------------------

  Future<Map<String, dynamic>> swapEligibleVehicles({
    String? reservationId,
    String? contractId,
  }) async {
    final data = await _api.getData('/vehicle-swaps/eligible-vehicles', query: {
      if (reservationId != null) 'reservation_id': reservationId,
      if (contractId != null) 'contract_id': contractId,
    });
    if (data is Map<String, dynamic>) return data;
    if (data is Map) return data.map((k, v) => MapEntry(k.toString(), v));
    return const {};
  }

  Future<void> instantVehicleSwap({
    String? reservationId,
    String? contractId,
    required String newVehicleId,
    String? reason,
    double? newRate,
    String? financialAction,
    bool createMissions = true,
    bool oldVehicleRecovered = false,
  }) async {
    await _api.raw.post('/vehicle-swaps/instant', data: {
      if (reservationId != null) 'reservation_id': reservationId,
      if (contractId != null) 'contract_id': contractId,
      'new_vehicle_id': newVehicleId,
      if (reason != null) 'reason': reason,
      if (newRate != null) 'new_rate': newRate,
      if (financialAction != null) 'financial_action': financialAction,
      'create_missions': createMissions,
      'old_vehicle_recovered': oldVehicleRecovered,
    });
  }

  /// Dépose une demande de changement (statut pending) — pendant de
  /// `opsApi.requestVehicleSwap()` côté web.
  Future<void> requestVehicleSwap({
    String? reservationId,
    String? contractId,
    required String newVehicleId,
    String? reason,
  }) async {
    await _api.raw.post('/vehicle-swaps', data: {
      if (reservationId != null) 'reservation_id': reservationId,
      if (contractId != null) 'contract_id': contractId,
      'new_vehicle_id': newVehicleId,
      if (reason != null) 'reason': reason,
    });
  }

  /// Historique des changements liés à la réservation ou au contrat.
  Future<List<Map<String, dynamic>>> vehicleSwaps({
    String? reservationId,
    String? contractId,
  }) async {
    final data = await _api.getData('/vehicle-swaps', query: {
      if (reservationId != null) 'reservation_id': reservationId,
      if (contractId != null) 'contract_id': contractId,
    });
    if (data is! List) return const [];
    return data
        .whereType<Map>()
        .map((e) => e.map((k, v) => MapEntry(k.toString(), v)))
        .toList();
  }
}

final reservationsRepoProvider = Provider<ReservationsRepo>((ref) {
  final cache = ref.watch(offlineCacheProvider);
  final api = ref.watch(apiClientProvider);
  return ReservationsRepo(
    api,
    cache: cache,
    onOffline: (at, label) =>
        ref.read(offlineStatusProvider.notifier).markOffline(at, label),
    onOnline: () {
      ref.read(offlineStatusProvider.notifier).markOnline();
      // Opportunistic flush: a successful GET is proof the network is
      // back, so try to drain queued writes right away. Fire-and-forget;
      // the queue's state notifier will refresh when it finishes.
      final pending = ref.read(pendingQueueProvider);
      if (pending.isNotEmpty) {
        ref.read(pendingQueueProvider.notifier).flush(api.raw);
      }
    },
    enqueueOp: (op) => ref.read(pendingQueueProvider.notifier).enqueue(op),
  );
});

final reservationsListProvider = FutureProvider<List<ReservationDto>>((ref) async {
  final list = await ref.watch(reservationsRepoProvider).list();
  // Injection des créations hors ligne en attente : tant qu'elles n'ont
  // pas été flushées, le serveur ne les connaît pas — on les montre
  // quand même dans la liste avec un flag `_pending_sync`, pour que
  // l'agent voie la réservation qu'il vient de créer dans le parking.
  final pending = ref.watch(pendingQueueProvider);
  if (pending.isEmpty) return list;
  final seen = {for (final r in list) r.id};
  final optimistic = pending
      .where((op) => op.entityKind == 'reservation' && op.optimistic != null)
      .where((op) => !seen.contains(op.id))
      .map((op) => ReservationDto.fromJson(op.optimistic!))
      .toList();
  return [...optimistic, ...list];
});

final reservationDetailProvider =
    FutureProvider.family<ReservationDetailDto, String>((ref, id) {
  return ref.watch(reservationsRepoProvider).fetchDetail(id);
});

final enrichedReservationsProvider =
    FutureProvider<List<ReservationDto>>((ref) async {
  final results = await Future.wait([
    ref.watch(reservationsListProvider.future),
    ref.watch(customersListProvider.future),
    ref.watch(vehiclesListProvider.future),
    ref.watch(contractsListProvider.future),
  ]);
  final reservations = results[0] as List<ReservationDto>;
  final customers = results[1] as List<CustomerDto>;
  final vehicles = results[2] as List<VehicleDto>;
  final contracts = results[3] as List<ContractDto>;
  final customersById = {for (final c in customers) c.id: c};
  final vehiclesById = {for (final v in vehicles) v.id: v};
  // Index client-side des contrats actifs par (customer_id, vehicle_id),
  // identique a la sous-requete `has_contract` du backend. Garantit que
  // le mobile detecte l'existence d'un contrat meme si le flag n'est pas
  // renvoye correctement par l'API.
  final contractKeys = <String>{};
  for (final c in contracts) {
    final s = c.status.toLowerCase();
    if (s == 'cancelled' || s == 'terminated') continue;
    if (c.customerId == null || c.vehicleId == null) continue;
    contractKeys.add('${c.customerId}|${c.vehicleId}');
  }
  return reservations.map((r) {
    final c = customersById[r.customerId];
    final v = vehiclesById[r.vehicleId];
    final hasLinked = (r.customerId != null && r.vehicleId != null)
        ? contractKeys.contains('${r.customerId}|${r.vehicleId}')
        : false;
    return r.withJoined(
      customerName: c?.displayName,
      vehicleLabel: v != null ? '${v.label} · ${v.registration}' : null,
      hasContract: r.hasContract || hasLinked,
    );
  }).toList();
});
