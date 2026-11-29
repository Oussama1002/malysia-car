import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';

/// Lit et écrit les paramètres de l'agence via /v1/company-settings.
/// Le backend répond sous la forme {"data": {"<group>": {key: value, ...}}}.
class SettingsRepo {
  SettingsRepo(this._api);
  final ApiClient _api;

  Future<Map<String, Map<String, String>>> fetchAll() async {
    final data = await _api.getData('/company-settings');
    if (data is! Map) return const {};
    final out = <String, Map<String, String>>{};
    data.forEach((group, values) {
      if (values is Map) {
        out[group.toString()] = {
          for (final e in values.entries)
            e.key.toString(): e.value?.toString() ?? '',
        };
      }
    });
    return out;
  }

  Future<void> updateGroup(String group, Map<String, String> values) async {
    await _api.putData('/company-settings', body: {group: values});
  }
}

final settingsRepoProvider = Provider<SettingsRepo>((ref) {
  return SettingsRepo(ref.watch(apiClientProvider));
});

final companySettingsProvider =
    FutureProvider<Map<String, Map<String, String>>>((ref) async {
  return ref.watch(settingsRepoProvider).fetchAll();
});
