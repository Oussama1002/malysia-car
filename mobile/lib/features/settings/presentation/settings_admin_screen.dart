import 'package:flutter/material.dart';
import 'package:go_router/go_router.dart';

/// Section Administration — pour l'instant, redirige l'admin vers l'ERP web
/// pour la gestion fine (Utilisateurs, Rôles, Véhicules, Agences). Chaque
/// carte du landing arrive ici avec son code et son titre.
class SettingsAdminScreen extends StatelessWidget {
  const SettingsAdminScreen({super.key, required this.code});
  final String code;

  @override
  Widget build(BuildContext context) {
    final meta = _adminMeta[code] ?? const _AdminMeta(
      title: 'Administration',
      subtitle: '',
      icon: Icons.admin_panel_settings_outlined,
      webPath: '/settings',
    );
    final cs = Theme.of(context).colorScheme;

    return Scaffold(
      appBar: AppBar(
        title: Text(meta.title),
        leading: IconButton(
          icon: const Icon(Icons.arrow_back),
          onPressed: () => context.go('/parametres'),
        ),
      ),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          Container(
            padding: const EdgeInsets.all(20),
            decoration: BoxDecoration(
              color: cs.surface,
              borderRadius: BorderRadius.circular(16),
              border: Border.all(color: Theme.of(context).dividerColor),
            ),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Row(
                  children: [
                    Container(
                      width: 48,
                      height: 48,
                      decoration: BoxDecoration(
                        color: const Color(0xFFB8933F).withOpacity(0.12),
                        borderRadius: BorderRadius.circular(12),
                      ),
                      alignment: Alignment.center,
                      child: Icon(meta.icon,
                          color: const Color(0xFFB8933F), size: 26),
                    ),
                    const SizedBox(width: 12),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(meta.title,
                              style: const TextStyle(
                                  fontSize: 17,
                                  fontWeight: FontWeight.w900)),
                          const SizedBox(height: 2),
                          Text(meta.subtitle,
                              style: TextStyle(
                                  fontSize: 12,
                                  color: cs.onSurface.withOpacity(0.6))),
                        ],
                      ),
                    ),
                  ],
                ),
                const SizedBox(height: 18),
                Text(
                  'La gestion complète (création, édition, suppression) se fait '
                  'depuis l\'ERP web — mobile ne gère pas encore cette section.',
                  style: TextStyle(
                      fontSize: 13, color: cs.onSurface.withOpacity(0.75)),
                ),
                const SizedBox(height: 12),
                Container(
                  padding: const EdgeInsets.all(10),
                  decoration: BoxDecoration(
                    color: const Color(0xFFB8933F).withOpacity(0.08),
                    borderRadius: BorderRadius.circular(10),
                  ),
                  child: Row(
                    children: [
                      const Icon(Icons.open_in_new,
                          size: 18, color: Color(0xFFB8933F)),
                      const SizedBox(width: 8),
                      Expanded(
                        child: Text('ERP web : ${meta.webPath}',
                            style: const TextStyle(
                                fontSize: 12, fontFamily: 'monospace')),
                      ),
                    ],
                  ),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

class _AdminMeta {
  const _AdminMeta({
    required this.title,
    required this.subtitle,
    required this.icon,
    required this.webPath,
  });
  final String title;
  final String subtitle;
  final IconData icon;
  final String webPath;
}

const _adminMeta = <String, _AdminMeta>{
  'users': _AdminMeta(
    title: 'Utilisateurs',
    subtitle: 'Comptes staff, rôles, affectations',
    icon: Icons.people_outline,
    webPath: '/settings/users',
  ),
  'roles': _AdminMeta(
    title: 'Rôles & permissions',
    subtitle: 'Matrice de droits par module',
    icon: Icons.lock_outline,
    webPath: '/settings/roles',
  ),
  'vehicles': _AdminMeta(
    title: 'Véhicules',
    subtitle: 'Marques & modèles du parc',
    icon: Icons.directions_car_outlined,
    webPath: '/settings/vehicles',
  ),
  'branches': _AdminMeta(
    title: 'Agences',
    subtitle: 'Points de vente & structure',
    icon: Icons.business_outlined,
    webPath: '/settings/branches',
  ),
};
