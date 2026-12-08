import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../api/api_client.dart';

/// Cache JSON + file d'écritures différées pour le mode hors ligne.
///
/// Deux responsabilités :
///   * lecture : écrire une copie de la dernière réponse réussie du backend
///     et la relire quand le réseau est tombé (contrats et réservations du
///     jour, listes clients / véhicules) ;
///   * écriture : si une mutation POST/PATCH/DELETE échoue parce que le
///     réseau n'est pas joignable, l'enfiler dans une queue ordonnée que
///     l'application rejoue à la prochaine occasion (prochain appel réussi
///     ou appel explicite à [flushPending]).
///
/// Volontairement limité à `shared_preferences` — la taille combinée des
/// données du jour d'une agence tient très largement dedans et évite
/// d'ajouter Hive / SQLite au `pubspec.yaml`.
class CachedEntry {
  const CachedEntry({required this.at, required this.payload});
  final DateTime at;
  final dynamic payload;
}

class PendingOp {
  const PendingOp({
    required this.id,
    required this.method,
    required this.path,
    required this.enqueuedAt,
    this.body,
    this.label,
    this.entityKind,
    this.optimistic,
  });

  final String id;
  final String method; // GET-less: POST / PATCH / PUT / DELETE
  final String path;   // chemin relatif après /api (ex: /reservations/<id>/validate)
  final DateTime enqueuedAt;
  final dynamic body;
  final String? label;

  /// Nom métier de l'entité créée par cette op : 'reservation', 'payment'…
  /// Permet aux list providers d'injecter l'entité en attente dans la liste
  /// locale tant que la synchro n'a pas abouti.
  final String? entityKind;

  /// Snapshot DTO-like de l'entité créée côté client, présenté dans la liste
  /// avec un chip "en attente de synchro" en attendant le flush.
  final Map<String, dynamic>? optimistic;

  Map<String, dynamic> toJson() => {
        'id': id,
        'method': method,
        'path': path,
        'enqueuedAt': enqueuedAt.toIso8601String(),
        if (body != null) 'body': body,
        if (label != null) 'label': label,
        if (entityKind != null) 'entityKind': entityKind,
        if (optimistic != null) 'optimistic': optimistic,
      };

  factory PendingOp.fromJson(Map<String, dynamic> j) => PendingOp(
        id: j['id']?.toString() ?? '',
        method: j['method']?.toString() ?? 'POST',
        path: j['path']?.toString() ?? '',
        enqueuedAt:
            DateTime.tryParse(j['enqueuedAt']?.toString() ?? '') ?? DateTime.now(),
        body: j['body'],
        label: j['label']?.toString(),
        entityKind: j['entityKind']?.toString(),
        optimistic: j['optimistic'] is Map
            ? (j['optimistic'] as Map).map((k, v) => MapEntry(k.toString(), v))
            : null,
      );
}

class OfflineCache {
  OfflineCache(this._prefs);
  final SharedPreferences _prefs;

  static const _prefix = 'df.offline.';
  static const _queueKey = 'df.offline.__queue';

  // ── Cache de lecture ────────────────────────────────────────────────────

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

  // ── Queue d'écritures différées ─────────────────────────────────────────

  List<PendingOp> pending() {
    final raw = _prefs.getString(_queueKey);
    if (raw == null || raw.isEmpty) return const [];
    try {
      final list = jsonDecode(raw);
      if (list is! List) return const [];
      return list
          .whereType<Map>()
          .map((m) => m.map((k, v) => MapEntry(k.toString(), v)))
          .map(PendingOp.fromJson)
          .toList();
    } catch (_) {
      return const [];
    }
  }

  Future<void> enqueue(PendingOp op) async {
    final list = [...pending(), op];
    await _prefs.setString(_queueKey, jsonEncode(list.map((o) => o.toJson()).toList()));
  }

  Future<void> replaceQueue(List<PendingOp> list) async {
    if (list.isEmpty) {
      await _prefs.remove(_queueKey);
      return;
    }
    await _prefs.setString(_queueKey, jsonEncode(list.map((o) => o.toJson()).toList()));
  }

  // ── Détection d'erreur réseau ──────────────────────────────────────────

  /// Execute un POST/PATCH/DELETE ; si le réseau n'est pas joignable et
  /// qu'une file [enqueueOp] est fournie, l'opération est enfilée pour
  /// rejeu ultérieur et renvoie `true`. Les erreurs applicatives (4xx,
  /// 5xx, timeout du serveur) remontent telles quelles.
  ///
  /// Partagé entre tous les repos qui veulent offliner une transition :
  /// handover, allocation de paiement, clôture de facturation, missions.
  static Future<bool> runOrQueue({
    required Dio dio,
    required String method,
    required String path,
    required String label,
    Map<String, dynamic>? body,
    String? entityKind,
    Map<String, dynamic>? optimistic,
    String? idForQueue,
    Future<void> Function(PendingOp op)? enqueueOp,
    void Function()? onOnline,
  }) async {
    try {
      switch (method.toUpperCase()) {
        case 'POST':
          await dio.post(path, data: body);
          break;
        case 'PATCH':
          await dio.patch(path, data: body);
          break;
        case 'PUT':
          await dio.put(path, data: body);
          break;
        case 'DELETE':
          await dio.delete(path, data: body);
          break;
        default:
          await dio.request(path, data: body, options: Options(method: method));
      }
      onOnline?.call();
      return true;
    } catch (e) {
      if (!isOfflineError(e) || enqueueOp == null) rethrow;
      await enqueueOp(PendingOp(
        id: idForQueue ?? '${DateTime.now().microsecondsSinceEpoch}',
        method: method.toUpperCase(),
        path: path,
        enqueuedAt: DateTime.now(),
        body: body,
        label: label,
        entityKind: entityKind,
        optimistic: optimistic,
      ));
      return true;
    }
  }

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

final offlineCacheProvider = Provider<OfflineCache?>((ref) {
  final prefs = ref.watch(sharedPreferencesProvider);
  return prefs.whenOrNull(data: (p) => OfflineCache(p));
});

// ── Statut hors ligne ────────────────────────────────────────────────────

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

// ── Queue : controller + flush ───────────────────────────────────────────

class PendingQueueController extends StateNotifier<List<PendingOp>> {
  PendingQueueController(this._cache) : super(_cache?.pending() ?? const []);

  final OfflineCache? _cache;

  void refresh() {
    state = _cache?.pending() ?? const [];
  }

  Future<void> enqueue(PendingOp op) async {
    if (_cache == null) return;
    await _cache!.enqueue(op);
    refresh();
  }

  Future<void> clearAll() async {
    if (_cache == null) return;
    await _cache!.replaceQueue(const []);
    refresh();
  }

  /// Rejouer la file dans l'ordre. S'arrête au premier échec hors-ligne
  /// (réseau toujours KO) et renvoie le nombre d'actions appliquées. Les
  /// actions qui échouent avec une erreur serveur (4xx / 5xx) sont
  /// considérées perdues : on les retire de la file et on laisse
  /// remonter dans [errors] pour que l'écran les montre à l'agent.
  Future<({int flushed, List<String> errors})> flush(Dio dio) async {
    final cache = _cache;
    if (cache == null) return (flushed: 0, errors: <String>[]);
    final queue = [...cache.pending()];
    if (queue.isEmpty) return (flushed: 0, errors: <String>[]);
    final errors = <String>[];
    int done = 0;
    while (queue.isNotEmpty) {
      final op = queue.first;
      try {
        switch (op.method.toUpperCase()) {
          case 'POST':
            await dio.post(op.path, data: op.body);
            break;
          case 'PATCH':
            await dio.patch(op.path, data: op.body);
            break;
          case 'PUT':
            await dio.put(op.path, data: op.body);
            break;
          case 'DELETE':
            await dio.delete(op.path, data: op.body);
            break;
          default:
            // Méthode inconnue : on retire pour ne pas bloquer la file.
            errors.add('${op.method} ${op.path} — méthode non supportée.');
        }
        queue.removeAt(0);
        done++;
      } catch (e) {
        if (OfflineCache.isOfflineError(e)) {
          // Toujours hors ligne : on garde la file telle quelle et on sort.
          break;
        }
        // 4xx/5xx : on documente et on retire pour ne pas boucler.
        errors.add(_formatError(op, e));
        queue.removeAt(0);
      }
    }
    await cache.replaceQueue(queue);
    refresh();
    return (flushed: done, errors: errors);
  }

  String _formatError(PendingOp op, Object e) {
    final msg = e is DioException ? (e.response?.data?.toString() ?? e.message ?? '$e') : '$e';
    return '${op.label ?? "${op.method} ${op.path}"} — $msg';
  }
}

final pendingQueueProvider =
    StateNotifierProvider<PendingQueueController, List<PendingOp>>((ref) {
  final cache = ref.watch(offlineCacheProvider);
  return PendingQueueController(cache);
});
