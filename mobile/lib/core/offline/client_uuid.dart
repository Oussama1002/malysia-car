import 'dart:math';

/// UUID v4 pur Dart — assez pour servir d'identifiant client-side lors des
/// créations hors ligne. La probabilité de collision est négligeable à
/// notre échelle. On évite d'ajouter la dépendance `uuid` pour ne pas
/// toucher au pubspec.lock sur ce slice.
String clientUuid() {
  final r = Random.secure();
  final bytes = List<int>.generate(16, (_) => r.nextInt(256));
  // Set variant + version bits per RFC 4122 §4.4.
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;
  final b = bytes.map((x) => x.toRadixString(16).padLeft(2, '0')).join();
  return '${b.substring(0, 8)}-${b.substring(8, 12)}-${b.substring(12, 16)}-'
      '${b.substring(16, 20)}-${b.substring(20, 32)}';
}
