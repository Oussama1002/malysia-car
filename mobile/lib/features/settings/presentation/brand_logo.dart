import 'package:flutter/material.dart';

import '../../../core/config/app_config.dart';

/// Reproduit `BrandLogo` du web : essaie d'abord le logo téléversé par
/// l'agence (`logoUrl` relatif à l'API), puis le fichier statique livré
/// avec l'app (`/brands/<slug>.png`), puis retombe sur les initiales.
class BrandLogo extends StatefulWidget {
  const BrandLogo({
    super.key,
    required this.brand,
    this.uploadedUrl,
    this.size = 40,
  });

  final String? brand;
  /// URL retournée par l'API, typiquement `/v1/files/<id>`.
  final String? uploadedUrl;
  final double size;

  @override
  State<BrandLogo> createState() => _BrandLogoState();
}

class _BrandLogoState extends State<BrandLogo> {
  bool _failed = false;

  @override
  void didUpdateWidget(covariant BrandLogo old) {
    super.didUpdateWidget(old);
    if (old.brand != widget.brand || old.uploadedUrl != widget.uploadedUrl) {
      _failed = false;
    }
  }

  @override
  Widget build(BuildContext context) {
    final url = _resolveUrl();
    if (url == null || _failed) {
      return _initialsFallback();
    }
    return ClipRRect(
      borderRadius: BorderRadius.circular(8),
      child: Image.network(
        url,
        width: widget.size,
        height: widget.size,
        fit: BoxFit.contain,
        errorBuilder: (_, __, ___) {
          WidgetsBinding.instance.addPostFrameCallback((_) {
            if (mounted) setState(() => _failed = true);
          });
          return _initialsFallback();
        },
      ),
    );
  }

  String? _resolveUrl() {
    final uploaded = widget.uploadedUrl;
    if (uploaded != null && uploaded.isNotEmpty) {
      if (uploaded.startsWith('http')) return uploaded;
      // AppConfig.apiBaseUrl is '…/api/v1' and uploaded is '/v1/files/<id>' —
      // trim the trailing '/v1' so we don't end up with '/api/v1/v1/files/...'.
      final base = AppConfig.apiBaseUrl.endsWith('/v1')
          ? AppConfig.apiBaseUrl.substring(0, AppConfig.apiBaseUrl.length - 3)
          : AppConfig.apiBaseUrl;
      return '$base$uploaded';
    }
    final slug = _brandSlug(widget.brand);
    if (slug == null) return null;
    return '/brands/$slug.png';
  }

  Widget _initialsFallback() {
    final initials = (widget.brand ?? '?').trim();
    final short = initials.length >= 2
        ? initials.substring(0, 2).toUpperCase()
        : initials.toUpperCase();
    return Container(
      width: widget.size,
      height: widget.size,
      decoration: BoxDecoration(
        color: const Color(0xFFB8933F).withOpacity(0.12),
        borderRadius: BorderRadius.circular(8),
      ),
      alignment: Alignment.center,
      child: Text(
        short,
        style: TextStyle(
          color: const Color(0xFFB8933F),
          fontWeight: FontWeight.w900,
          fontSize: widget.size * 0.38,
        ),
      ),
    );
  }
}

// ---------------------------------------------------------------------------
// Slug resolution — kept 1:1 with frontend/modules/shared/brandLogo.ts.
// ---------------------------------------------------------------------------

const _available = <String>{
  'abarth', 'alfa-romeo', 'audi', 'bmw', 'chery', 'chevrolet', 'chrysler', 'citroen',
  'cupra', 'dacia', 'daihatsu', 'dfsk', 'dodge', 'ds', 'fiat', 'ford', 'foton', 'gaz',
  'honda', 'hummer', 'hyundai', 'isuzu', 'jaguar', 'jeep', 'kia', 'lancia', 'land-rover',
  'lexus', 'mahindra', 'maserati', 'mazda', 'mercedes', 'mini', 'mitsubishi', 'nissan',
  'opel', 'peugeot', 'porsche', 'renault', 'seat', 'skoda', 'ssangyong', 'subaru',
  'suzuki', 'tesla', 'toyota', 'volkswagen', 'volvo',
};

const _aliases = <String, String>{
  'mercedes-benz': 'mercedes',
  'mercedesbenz': 'mercedes',
  'mb': 'mercedes',
  'vw': 'volkswagen',
  'volks-wagen': 'volkswagen',
  'landrover': 'land-rover',
  'range-rover': 'land-rover',
  'rangerover': 'land-rover',
  'alfaromeo': 'alfa-romeo',
  'alfa': 'alfa-romeo',
  'ds-automobiles': 'ds',
  'citroën': 'citroen',
  'škoda': 'skoda',
  'ssang-yong': 'ssangyong',
};

String _slugify(String s) {
  final lower = s.toLowerCase();
  final buf = StringBuffer();
  var lastDash = true;
  for (final r in lower.runes) {
    final c = String.fromCharCode(r);
    final isAlpha = RegExp(r'[a-z0-9]').hasMatch(c);
    if (isAlpha) {
      buf.write(c);
      lastDash = false;
    } else {
      if (!lastDash) {
        buf.write('-');
        lastDash = true;
      }
    }
  }
  return buf.toString().replaceAll(RegExp(r'^-+|-+$'), '');
}

String? _brandSlug(String? brand) {
  if (brand == null || brand.trim().isEmpty) return null;
  final slug = _slugify(brand);
  if (slug.isEmpty) return null;
  final resolved = _aliases[slug] ?? slug;
  if (resolved.isEmpty) return null;
  if (_available.contains(resolved)) return resolved;
  final first = resolved.split('-').first;
  return _available.contains(first) ? first : null;
}
