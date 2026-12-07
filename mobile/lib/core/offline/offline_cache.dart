import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:shared_preferences/shared_preferences.dart';

/// Cache JSON minimal pour le mode hors ligne : on écrit une copie de la
/// dernière réponse réussie du backend sous une clé stable, et on sait
/// la relire quand le réseau est tombé. Volontairement limité à
/// `shared_preferences` — pas de Hive, pas de SQLite — parce que les
/// agents n'ont besoin que de leurs contrats/réservations du jour pour
/// finir une remise à l'aéroport.
class CachedEntry {
  const CachedEntry({required this.at, required this.payload});
  final DateTime at;
  final dynamic payload;
}

class OfflineCache {
  OfflineCache(this._prefs);
  final SharedPreferences _prefs;

  static const _prefix = 'df.offline.';

  Future<void> writeJson(String key, dynamic payload) async {
    final blob = jsonEncode({
      'at': DateTime.now().toIso8601String(),
      'payload': payload,
    });
    await _prefs.setString('$_prefix$key', blob);
  }

  CachedEntry? readJson(String key) {
    final raw = _prefs.getString('$_prefix$key');
    if (raw == null || raw.isEmpty) return null;
    try {
      final map = jsonDecode(raw);
      if (map is! Map) return null;
      final at = DateTime.tryParse(map['at']?.toString() ?? '');
      if (at == null) return null;
      return CachedEntry(at: at, payload: map['payload']);
    } catch (_) {
      return null;
    }
  }

  Future<void> remove(String key) => _prefs.remove('$_prefix$key');

  /// Vrai quand une DioException ressemble à "pas de réseau". On garde
  /// large pour couvrir 4G coupée, serveur injoignable, DNS raté et
  /// timeout — tout ce qui ne vient pas d'un 4xx/5xx applicatif.
  static bool isOfflineError(Object e) {
    if (e is! DioException) return false;
    switch (e.type) {
      case DioExceptionType.connectionTimeout:
      case DioExceptionType.sendTimeout:
      case DioExceptionType.receiveTimeout:
      case DioExceptionType.connectionError:
      case DioExceptionType.unknown:
        return e.response == null;
      default:
        return false;
    }
  }
}

final sharedPreferencesProvider = FutureProvider<SharedPreferences>((ref) {
  return SharedPreferences.getInstance();
});

/// Null tant que les prefs ne sont pas chargées — les repos savent faire
/// un passage direct au réseau en attendant.
final offlineCacheProvider = Provider<OfflineCache?>((ref) {
  final prefs = ref.watch(sharedPreferencesProvider);
  return prefs.whenOrNull(data: (p) => OfflineCache(p));
});

/// Dernier événement hors-ligne observé — les écrans écoutent ça pour
/// afficher une bannière "Données du <date>".
class OfflineStatus {
  const OfflineStatus({this.lastOfflineAt, this.lastSourceLabel});
  final DateTime? lastOfflineAt;
  final String? lastSourceLabel;

  bool get active => lastOfflineAt != null;
}

class OfflineStatusController extends StateNotifier<OfflineStatus> {
  OfflineStatusController() : super(const OfflineStatus());

  void markOffline(DateTime cachedAt, String sourceLabel) {
    state = OfflineStatus(lastOfflineAt: cachedAt, lastSourceLabel: sourceLabel);
  }

  void markOnline() {
    if (state.active) state = const OfflineStatus();
  }
}

final offlineStatusProvider =
    StateNotifierProvider<OfflineStatusController, OfflineStatus>(
        (ref) => OfflineStatusController());
