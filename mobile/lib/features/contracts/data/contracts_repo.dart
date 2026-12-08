import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/offline/offline_cache.dart';
import '../../customers/data/customer_dto.dart';
import '../../customers/data/customers_repo.dart';
import '../../vehicles/data/vehicle_dto.dart';
import '../../vehicles/data/vehicles_repo.dart';
import 'contract_detail_dto.dart';
import 'contract_dto.dart';

class ContractsRepo {
  ContractsRepo(this._api, {this.cache, this.onOffline, this.onOnline});
  final ApiClient _api;
  final OfflineCache? cache;
  final void Function(DateTime cachedAt, String label)? onOffline;
  final void Function()? onOnline;

  Future<List<ContractDto>> list({
    int perPage = 100,
    String? type,
    String? status,
  }) async {
    final query = <String, dynamic>{'per_page': perPage};
    if (type != null && type.isNotEmpty) query['type'] = type;
    if (status != null && status.isNotEmpty) query['status'] = status;
    final cacheKey = 'contracts.list.${type ?? ''}.${status ?? ''}.$perPage';
    try {
      final data = await _api.getData('/contracts', query: query);
      final list = data is List ? data : const [];
      cache?.writeJson(cacheKey, list);
      onOnline?.call();
      return list
          .whereType<Map<String, dynamic>>()
          .map(ContractDto.fromJson)
          .toList();
    } catch (e) {
      if (!OfflineCache.isOfflineError(e)) rethrow;
      final hit = cache?.readJson(cacheKey);
      if (hit == null) rethrow;
      onOffline?.call(hit.at, 'Contrats');
      final list = hit.payload is List ? hit.payload as List : const [];
      return list
          .whereType<Map>()
          .map((m) => m.map((k, v) => MapEntry(k.toString(), v)))
          .map(ContractDto.fromJson)
          .toList();
    }
  }

  Future<ContractDetailDto> fetchDetail(String id) async {
    // Le serveur renvoie {contract: {...}, history: [...], linked_reservation_id: ...}
    // — on prend la fiche sous `contract` ET on garde l'`history` métier
    // (changements de statut, actions clés) pour l'onglet Historique, comme
    // sur le web qui lit cette même liste depuis la même enveloppe.
    final cacheKey = 'contracts.detail.$id';
    dynamic data;
    try {
      data = await _api.getData('/contracts/$id');
      cache?.writeJson(cacheKey, data);
      onOnline?.call();
    } catch (e) {
      if (!OfflineCache.isOfflineError(e)) rethrow;
      final hit = cache?.readJson(cacheKey);
      if (hit == null) rethrow;
      onOffline?.call(hit.at, 'Contrat');
      data = hit.payload;
    }
    final envelope = data is Map
        ? data.map((k, v) => MapEntry(k.toString(), v))
        : <String, dynamic>{};
    final rawContract = envelope['contract'] ?? envelope;
    final contractMap = rawContract is Map
        ? rawContract.map((k, v) => MapEntry(k.toString(), v))
        : <String, dynamic>{};
    final rawHistory = envelope['history'];
    final history = rawHistory is List
        ? rawHistory
            .whereType<Map>()
            .map((m) => m.map((k, v) => MapEntry(k.toString(), v)))
            .map(ContractHistoryEntryDto.fromJson)
            .toList()
        : <ContractHistoryEntryDto>[];
    return ContractDetailDto.fromJson(contractMap).withHistory(history);
  }

  Future<List<ContractInstallmentDto>> fetchInstallments(String id) async {
    try {
      final data = await _api.getData('/contracts/$id/installments');
      if (data is! List) return const [];
      return data
          .whereType<Map<String, dynamic>>()
          .map(ContractInstallmentDto.fromJson)
          .toList();
    } catch (_) {
      return const [];
    }
  }

  /// Audit log complet d'une entité (contrat ici) — même source que la
  /// `EntityAuditTimeline` du web, qui tape `/entities/{type}/{id}/audit`.
  /// L'ancien `fetchAudit` tapait `/contracts/{id}/audit`, route qui n'existe
  /// pas côté backend — d'où l'historique vide en permanence sur mobile.
  Future<List<EntityAuditEntryDto>> fetchEntityAudit(String id) async {
    try {
      final data =
          await _api.getData('/entities/contract/$id/audit', query: {
        'per_page': 100,
      });
      if (data is! List) return const [];
      return data
          .whereType<Map<String, dynamic>>()
          .map(EntityAuditEntryDto.fromJson)
          .toList();
    } catch (_) {
      return const [];
    }
  }

  /// `approve` (draft/pending → signed), `activate` (signed → active).
  /// Pour les autres transitions on retombe sur `PATCH /contracts/{id}` avec
  /// `status` dans le corps (suspendre, clôturer, ré-ouvrir brouillon, …).
  Future<void> changeStatus(String id, String status) async {
    switch (status) {
      case 'signed':
      case 'approved':
        await _api.raw.post('/contracts/$id/approve');
        return;
      case 'active':
      case 'activate':
        await _api.raw.post('/contracts/$id/activate');
        return;
      default:
        // Suspendre / Clôturer / Draft : passer par le PATCH générique.
        await _api.raw.patch('/contracts/$id', data: {'status': status});
        return;
    }
  }

  /// Prolongation en 1 clic : `POST /contracts/{id}/extend` avec `extra_days`.
  /// Renvoie le delta appliqué (montant supplémentaire à encaisser) et le
  /// tarif journalier calculé par le serveur — utiles pour afficher un
  /// toast parlant à l'agent.
  Future<({double delta, double dailyRate})> extend(
    String id, {
    required int extraDays,
    String? notes,
  }) async {
    final res = await _api.raw.post('/contracts/$id/extend', data: {
      'extra_days': extraDays,
      if (notes != null && notes.isNotEmpty) 'notes': notes,
    });
    final data = res.data is Map && (res.data as Map).containsKey('data')
        ? (res.data as Map)['data']
        : res.data;
    double d(dynamic v) {
      if (v == null) return 0;
      if (v is num) return v.toDouble();
      return double.tryParse(v.toString()) ?? 0;
    }
    final map = data is Map ? data : const {};
    return (delta: d(map['delta']), dailyRate: d(map['daily_rate']));
  }

  /// Résiliation : POST /contracts/{id}/terminate avec un motif requis par
  /// le backend (StoreContractRequest-like validation). Sans motif le
  /// serveur renvoie 422 et le bouton "Résilier" paraît cassé.
  Future<void> terminate(String id,
      {required String reason, bool earlyReturn = false, String? note}) async {
    await _api.raw.post('/contracts/$id/terminate', data: {
      'reason': reason,
      if (note != null && note.isNotEmpty) 'note': note,
      if (earlyReturn) 'early_return': true,
    });
  }

  /// Suppression définitive. Le serveur refuse (422) si le contrat est
  /// actif ou signé — il faut le résilier d'abord.
  Future<void> delete(String id) async {
    await _api.raw.delete('/contracts/$id');
  }
}

final contractsRepoProvider = Provider<ContractsRepo>((ref) {
  final cache = ref.watch(offlineCacheProvider);
  final api = ref.watch(apiClientProvider);
  return ContractsRepo(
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
  );
});

/// Filtres partagés par la liste et le dropdown d'actualisation.
class ContractListFilters {
  const ContractListFilters({this.type = '', this.status = ''});
  final String type;
  final String status;

  ContractListFilters copyWith({String? type, String? status}) {
    return ContractListFilters(
      type: type ?? this.type,
      status: status ?? this.status,
    );
  }

  @override
  bool operator ==(Object other) =>
      other is ContractListFilters && other.type == type && other.status == status;

  @override
  int get hashCode => type.hashCode ^ status.hashCode;
}

final contractListFiltersProvider = StateProvider<ContractListFilters>(
    (ref) => const ContractListFilters());

final contractsListProvider = FutureProvider<List<ContractDto>>((ref) async {
  final f = ref.watch(contractListFiltersProvider);
  // On enrichit chaque contrat avec le nom du client et le libellé du
  // véhicule à partir des listes déjà en cache. Comme ça, même quand
  // `ContractResource` renvoie `clientName: null` (relation customer non
  // chargée), on affiche quand même les bonnes infos.
  final results = await Future.wait([
    ref
        .watch(contractsRepoProvider)
        .list(type: f.type, status: f.status),
    ref.watch(customersListProvider.future),
    ref.watch(vehiclesListProvider.future),
  ]);
  final contracts = results[0] as List<ContractDto>;
  final customers = results[1] as List<CustomerDto>;
  final vehicles = results[2] as List<VehicleDto>;
  final customersById = {for (final c in customers) c.id: c};
  final vehiclesById = {for (final v in vehicles) v.id: v};
  return contracts.map((c) {
    final cust = customersById[c.customerId];
    final veh = vehiclesById[c.vehicleId];
    return c.withJoined(
      customerName: (c.customerName == null || c.customerName!.isEmpty)
          ? cust?.displayName
          : c.customerName,
      vehicleLabel: (c.vehicleLabel == null || c.vehicleLabel!.isEmpty) &&
              veh != null
          ? '${veh.label} · ${veh.registration}'
          : c.vehicleLabel,
    );
  }).toList();
});

final contractDetailProvider =
    FutureProvider.family<ContractDetailDto, String>((ref, id) async {
  final results = await Future.wait([
    ref.watch(contractsRepoProvider).fetchDetail(id),
    ref.watch(customersListProvider.future),
    ref.watch(vehiclesListProvider.future),
  ]);
  final detail = results[0] as ContractDetailDto;
  final customers = results[1] as List<CustomerDto>;
  final vehicles = results[2] as List<VehicleDto>;
  final cust = detail.contract.customerId != null
      ? customers.where((c) => c.id == detail.contract.customerId).firstOrNull
      : null;
  final veh = detail.contract.vehicleId != null
      ? vehicles.where((v) => v.id == detail.contract.vehicleId).firstOrNull
      : null;
  final enrichedContract = detail.contract.withJoined(
    customerName:
        (detail.contract.customerName == null ||
                detail.contract.customerName!.isEmpty)
            ? cust?.displayName
            : detail.contract.customerName,
    vehicleLabel:
        (detail.contract.vehicleLabel == null ||
                    detail.contract.vehicleLabel!.isEmpty) &&
                veh != null
            ? '${veh.label} · ${veh.registration}'
            : detail.contract.vehicleLabel,
  );
  return ContractDetailDto(
    contract: enrichedContract,
    monthlyAmount: detail.monthlyAmount,
    deposit: detail.deposit,
    firstRent: detail.firstRent,
    residualValue: detail.residualValue,
    rate: detail.rate,
    durationMonths: detail.durationMonths,
    kmPerYear: detail.kmPerYear,
    signatureStatus: detail.signatureStatus,
    paymentStatus: detail.paymentStatus,
    clientPhone: detail.clientPhone,
    clientEmail: detail.clientEmail,
    notes: detail.notes,
    paymentMethod: detail.paymentMethod,
    expectedPaymentDay: detail.expectedPaymentDay,
    paymentTerms: detail.paymentTerms,
    bankReference: detail.bankReference,
    chequeNumber: detail.chequeNumber,
    history: detail.history,
  );
});

final contractInstallmentsProvider =
    FutureProvider.family<List<ContractInstallmentDto>, String>(
        (ref, id) => ref.watch(contractsRepoProvider).fetchInstallments(id));

/// Audit log (actions utilisateur) — alimente la section « Audit & traçabilité »
/// de l'onglet Historique.
final contractEntityAuditProvider =
    FutureProvider.family<List<EntityAuditEntryDto>, String>(
        (ref, id) => ref.watch(contractsRepoProvider).fetchEntityAudit(id));
