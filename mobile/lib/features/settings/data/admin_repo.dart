import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';

/// Data layer pour les sections d'administration (branches, rôles,
/// marques & modèles de véhicules). Les méthodes retournent le payload
/// déjà déballé par ApiClient.
class AdminRepo {
  AdminRepo(this._api);
  final ApiClient _api;

  // ---- Branches ----------------------------------------------------------
  Future<List<Map<String, dynamic>>> listBranches() => _list('/branches');
  Future<Map<String, dynamic>> getBranch(String id) => _getOne('/branches/$id');
  Future<Map<String, dynamic>> getBranchDetail(String id) => _getOne('/branches/$id');
  Future<Map<String, dynamic>> createBranch(Map<String, dynamic> p) =>
      _postOne('/branches', p);
  Future<Map<String, dynamic>> updateBranch(String id, Map<String, dynamic> p) =>
      _putOne('/branches/$id', p);
  Future<void> deleteBranch(String id) async {
    await _api.raw.delete('/branches/$id');
  }

  // ---- Roles -------------------------------------------------------------
  Future<List<Map<String, dynamic>>> listRoles() => _list('/roles');
  Future<Map<String, dynamic>> createRole(Map<String, dynamic> p) =>
      _postOne('/roles', p);
  Future<Map<String, dynamic>> updateRole(String id, Map<String, dynamic> p) =>
      _putOne('/roles/$id', p);
  Future<void> deleteRole(String id) async {
    await _api.raw.delete('/roles/$id');
  }

  // ---- Vehicle brands & models ------------------------------------------
  Future<List<Map<String, dynamic>>> listBrands() => _list('/vehicle-brands');
  Future<Map<String, dynamic>> createBrand(String name) =>
      _postOne('/vehicle-brands', {'name': name});
  Future<Map<String, dynamic>> createModel(String brandId, String name) =>
      _postOne('/vehicle-models', {'brand_id': brandId, 'name': name});

  // ---- Helpers -----------------------------------------------------------
  Future<List<Map<String, dynamic>>> _list(String path) async {
    final data = await _api.getData(path);
    final list = data is List
        ? data
        : (data is Map && data['data'] is List
            ? (data['data'] as List)
            : const []);
    return list
        .whereType<Map>()
        .map((m) => m.map((k, v) => MapEntry(k.toString(), v)))
        .toList();
  }

  Future<Map<String, dynamic>> _getOne(String path) async {
    final d = await _api.getData(path);
    if (d is Map) return d.map((k, v) => MapEntry(k.toString(), v));
    return {};
  }

  Future<Map<String, dynamic>> _postOne(String path, Map<String, dynamic> p) async {
    final d = await _api.postData(path, body: p);
    if (d is Map) return d.map((k, v) => MapEntry(k.toString(), v));
    return {};
  }

  Future<Map<String, dynamic>> _putOne(String path, Map<String, dynamic> p) async {
    final d = await _api.putData(path, body: p);
    if (d is Map) return d.map((k, v) => MapEntry(k.toString(), v));
    return {};
  }
}

final adminRepoProvider = Provider<AdminRepo>((ref) {
  return AdminRepo(ref.watch(apiClientProvider));
});
