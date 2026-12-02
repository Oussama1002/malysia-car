import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';

/// API fine pour gérer les utilisateurs côté mobile — mêmes endpoints que
/// l'ERP web (/v1/users, …). Toutes les méthodes renvoient le payload
/// déjà déballé par ApiClient.
class UsersRepo {
  UsersRepo(this._api);
  final ApiClient _api;

  Future<List<Map<String, dynamic>>> list({String search = ''}) async {
    final q = <String, dynamic>{'per_page': 100};
    if (search.trim().isNotEmpty) q['search'] = search.trim();
    final data = await _api.getData('/users', query: q);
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

  Future<Map<String, dynamic>> get(String id) async {
    final d = await _api.getData('/users/$id');
    if (d is Map) return d.map((k, v) => MapEntry(k.toString(), v));
    return {};
  }

  Future<Map<String, dynamic>> create(Map<String, dynamic> payload) async {
    final d = await _api.postData('/users', body: payload);
    if (d is Map) return d.map((k, v) => MapEntry(k.toString(), v));
    return {};
  }

  Future<Map<String, dynamic>> update(String id, Map<String, dynamic> payload) async {
    final d = await _api.putData('/users/$id', body: payload);
    if (d is Map) return d.map((k, v) => MapEntry(k.toString(), v));
    return {};
  }

  Future<void> delete(String id) async {
    await _api.raw.delete('/users/$id');
  }

  Future<void> activate(String id) async {
    await _api.postData('/users/$id/activate');
  }

  Future<void> deactivate(String id) async {
    await _api.postData('/users/$id/deactivate');
  }

  Future<List<Map<String, dynamic>>> listRoles() async {
    final data = await _api.getData('/roles');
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

  Future<List<Map<String, dynamic>>> listBranches() async {
    final data = await _api.getData('/branches');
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
}

final usersRepoProvider = Provider<UsersRepo>((ref) {
  return UsersRepo(ref.watch(apiClientProvider));
});
