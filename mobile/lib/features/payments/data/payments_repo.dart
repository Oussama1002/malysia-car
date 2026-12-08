import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/offline/client_uuid.dart';
import '../../../core/offline/offline_cache.dart';
import '../../contracts/data/contract_dto.dart';
import '../../contracts/data/contracts_repo.dart';
import '../../reservations/data/reservation_dto.dart';
import '../../reservations/data/reservations_repo.dart';
import '../../vehicles/data/vehicle_dto.dart';
import '../../vehicles/data/vehicles_repo.dart';
import 'payment_dto.dart';

class PaymentsRepo {
  PaymentsRepo(this._api, {this.enqueueOp, this.onOnline});
  final ApiClient _api;
  final Future<void> Function(PendingOp op)? enqueueOp;
  final void Function()? onOnline;

  Future<List<PaymentDto>> list(PaymentFilters f) async {
    final q = <String, dynamic>{'per_page': 100};
    if (f.search.isNotEmpty) q['search'] = f.search;
    if (f.status.isNotEmpty) q['status'] = f.status;
    if (f.method.isNotEmpty) q['payment_method'] = f.method;
    if (f.from != null) q['from'] = f.from!.toIso8601String().split('T').first;
    if (f.to != null) q['to'] = f.to!.toIso8601String().split('T').first;
    final data = await _api.getData('/payments', query: q);
    if (data is! List) return const [];
    return data
        .whereType<Map>()
        .map((m) =>
            PaymentDto.fromJson(m.map((k, v) => MapEntry(k.toString(), v))))
        .toList();
  }

  Future<PaymentDto> fetch(String id) async {
    final data = await _api.getData('/payments/$id');
    final m = data is Map
        ? data.map((k, v) => MapEntry(k.toString(), v))
        : <String, dynamic>{};
    return PaymentDto.fromJson(m);
  }

  Future<void> allocate(String id, List<Map<String, dynamic>> allocations) async {
    await OfflineCache.runOrQueue(
      dio: _api.raw,
      method: 'POST',
      path: '/payments/$id/allocate',
      label: 'Allocation paiement $id',
      body: {'allocations': allocations},
      enqueueOp: enqueueOp,
      onOnline: onOnline,
    );
  }

  /// Liste les paiements d'un contrat précis (via `?contract_id=...`).
  Future<List<PaymentDto>> listForContract(String contractId) async {
    final data = await _api.getData('/payments',
        query: {'per_page': 100, 'contract_id': contractId});
    if (data is! List) return const [];
    return data
        .whereType<Map>()
        .map((m) =>
            PaymentDto.fromJson(m.map((k, v) => MapEntry(k.toString(), v))))
        .toList();
  }

  Future<PaymentDto> create(Map<String, dynamic> payload) async {
    final body = Map<String, dynamic>.from(payload);
    final cid = (body['id']?.toString().isNotEmpty ?? false)
        ? body['id'].toString()
        : clientUuid();
    body['id'] = cid;
    try {
      final res = await _api.raw.post('/payments', data: body);
      onOnline?.call();
      final raw = res.data is Map && (res.data as Map).containsKey('data')
          ? (res.data as Map)['data']
          : res.data;
      final map = raw is Map
          ? raw.map((k, v) => MapEntry(k.toString(), v))
          : <String, dynamic>{};
      return PaymentDto.fromJson(map);
    } catch (e) {
      if (!OfflineCache.isOfflineError(e) || enqueueOp == null) rethrow;
      final optimistic = <String, dynamic>{
        'id': cid,
        'payment_number': 'LOCAL-${cid.substring(0, 6).toUpperCase()}',
        'customer_id': body['customer_id'],
        'contract_id': body['contract_id'],
        'reservation_id': body['reservation_id'],
        'amount': body['amount'],
        'payment_method': body['payment_method'],
        'payment_type': body['payment_type'],
        'payment_date': body['payment_date'],
        'status': 'pending_sync',
        '_pending_sync': true,
      };
      await enqueueOp!.call(PendingOp(
        id: cid,
        method: 'POST',
        path: '/payments',
        enqueuedAt: DateTime.now(),
        body: body,
        label: 'Encaissement ${optimistic['payment_number']}',
        entityKind: 'payment',
        optimistic: optimistic,
      ));
      return PaymentDto.fromJson(optimistic);
    }
  }
}

class PaymentFilters {
  const PaymentFilters({
    this.search = '',
    this.status = '',
    this.method = '',
    this.from,
    this.to,
  });
  final String search;
  final String status;
  final String method;
  final DateTime? from;
  final DateTime? to;

  PaymentFilters copyWith({
    String? search,
    String? status,
    String? method,
    DateTime? from,
    DateTime? to,
    bool clearFrom = false,
    bool clearTo = false,
  }) =>
      PaymentFilters(
        search: search ?? this.search,
        status: status ?? this.status,
        method: method ?? this.method,
        from: clearFrom ? null : (from ?? this.from),
        to: clearTo ? null : (to ?? this.to),
      );

  @override
  bool operator ==(Object other) =>
      other is PaymentFilters &&
      other.search == search &&
      other.status == status &&
      other.method == method &&
      other.from == from &&
      other.to == to;

  @override
  int get hashCode =>
      search.hashCode ^ status.hashCode ^ method.hashCode ^ from.hashCode ^ to.hashCode;
}

final paymentsRepoProvider = Provider<PaymentsRepo>((ref) {
  final api = ref.watch(apiClientProvider);
  return PaymentsRepo(
    api,
    enqueueOp: (op) => ref.read(pendingQueueProvider.notifier).enqueue(op),
    onOnline: () {
      ref.read(offlineStatusProvider.notifier).markOnline();
      final pending = ref.read(pendingQueueProvider);
      if (pending.isNotEmpty) {
        ref.read(pendingQueueProvider.notifier).flush(api.raw);
      }
    },
  );
});

final paymentFiltersProvider =
    StateProvider<PaymentFilters>((ref) => const PaymentFilters());

final paymentsListProvider = FutureProvider<List<PaymentDto>>((ref) async {
  final f = ref.watch(paymentFiltersProvider);
  // On enrichit chaque paiement avec le libelle du vehicule : on
  // retrouve le vehicle_id via le contrat ou la reservation liee, puis
  // on resout le vehicule dans la liste flotte deja en cache. Comme ca
  // la carte paiement affiche la voiture concernee, pas juste le client.
  final results = await Future.wait([
    ref.watch(paymentsRepoProvider).list(f),
    ref.watch(contractsListProvider.future),
    ref.watch(reservationsListProvider.future),
    ref.watch(vehiclesListProvider.future),
  ]);
  final payments = results[0] as List<PaymentDto>;
  final contracts = results[1] as List<ContractDto>;
  final reservations = results[2] as List<ReservationDto>;
  final vehicles = results[3] as List<VehicleDto>;
  final vehiclesById = {for (final v in vehicles) v.id: v};
  final contractVehicleById = <String, String?>{
    for (final c in contracts) c.id: c.vehicleId,
  };
  final reservationVehicleById = <String, String?>{
    for (final r in reservations) r.id: r.vehicleId,
  };
  String? labelFromVehicle(String? vehicleId) {
    if (vehicleId == null) return null;
    final v = vehiclesById[vehicleId];
    return v == null ? null : '${v.label} · ${v.registration}';
  }

  return payments.map((p) {
    String? vid;
    if (p.contractId != null) vid = contractVehicleById[p.contractId!];
    vid ??= p.reservationId != null
        ? reservationVehicleById[p.reservationId!]
        : null;
    return p.withVehicle(labelFromVehicle(vid));
  }).toList();
});

final paymentDetailProvider = FutureProvider.family<PaymentDto, String>(
    (ref, id) => ref.watch(paymentsRepoProvider).fetch(id));

final contractPaymentsProvider =
    FutureProvider.family<List<PaymentDto>, String>(
        (ref, contractId) =>
            ref.watch(paymentsRepoProvider).listForContract(contractId));
