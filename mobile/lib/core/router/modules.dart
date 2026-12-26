import 'package:flutter/material.dart';

/// Descripteur d'un module : son chemin d'URL, son libellé et son style.
/// Partagé par la grille de l'accueil et le drawer pour garantir que les
/// deux listes restent identiques et pointent vers les mêmes routes.
class ModuleDescriptor {
  const ModuleDescriptor({
    required this.path,
    required this.label,
    required this.icon,
    required this.color,
  });

  final String path;
  final String label;
  final IconData icon;
  final Color color;
}

/// Modules visibles pour le rôle COMPTABLE sur mobile. Reflète le périmètre
/// web (`finance`, `contracts`, `sinistres`, `documents`, `subRentals`, chat) : pas de
/// flotte, clients, GPS ni réservations.
const Set<String> kComptableModulePaths = {
  '/paiements',
  '/contrats',
  '/sinistres',
  '/documents',
  '/sous-location',
  '/discussions',
};

/// Modules réservés aux administrateurs (hidden for everyone else).
const Set<String> kAdminOnlyModulePaths = {
  '/parametres',
};

/// Retourne la liste de modules autorisés pour un code de rôle donné.
/// Un rôle inconnu / non filtré conserve l'accès complet, mais les
/// modules admin-only restent cachés tant que le rôle n'est pas ADMIN.
List<ModuleDescriptor> modulesForRole(String? roleCode) {
  final code = (roleCode ?? '').trim().toUpperCase();
  if (code == 'COMPTABLE') {
    return [
      for (final m in kModules)
        if (kComptableModulePaths.contains(m.path)) m,
    ];
  }
  if (code == 'ADMIN') {
    return kModules;
  }
  return [
    for (final m in kModules)
      if (!kAdminOnlyModulePaths.contains(m.path)) m,
  ];
}

const List<ModuleDescriptor> kModules = [
  ModuleDescriptor(
      path: '/reservations',
      label: 'Réservations',
      icon: Icons.event,
      color: Color(0xFFB8933F)),
  ModuleDescriptor(
      path: '/clients',
      label: 'Clients',
      icon: Icons.people_outline,
      color: Color(0xFF10B981)),
  ModuleDescriptor(
      path: '/flotte',
      label: 'Flotte',
      icon: Icons.directions_car,
      color: Color(0xFFF59E0B)),
  ModuleDescriptor(
      path: '/sinistres',
      label: 'Sinistres',
      icon: Icons.car_crash_outlined,
      color: Color(0xFFDC2626)),
  ModuleDescriptor(
      path: '/contrats',
      label: 'Contrats',
      icon: Icons.description_outlined,
      color: Color(0xFF14B8A6)),
  ModuleDescriptor(
      path: '/paiements',
      label: 'Paiements',
      icon: Icons.attach_money,
      color: Color(0xFF22C55E)),
  ModuleDescriptor(
      path: '/documents',
      label: 'Documents',
      icon: Icons.folder_open,
      color: Color(0xFF8B5CF6)),
  ModuleDescriptor(
      path: '/scanner',
      label: 'Scanner',
      icon: Icons.qr_code_scanner,
      color: Color(0xFFEC4899)),
  ModuleDescriptor(
      path: '/gps',
      label: 'GPS',
      icon: Icons.map_outlined,
      color: Color(0xFFB8933F)),
  ModuleDescriptor(
      path: '/discussions',
      label: 'Discussions',
      icon: Icons.chat_bubble_outline,
      color: Color(0xFFB08D57)),
  ModuleDescriptor(
      path: '/sous-location',
      label: 'Sous-location',
      icon: Icons.vpn_key_outlined,
      color: Color(0xFFEF4444)),
  ModuleDescriptor(
      path: '/occasion',
      label: 'Occasion',
      icon: Icons.sell_outlined,
      color: Color(0xFFB8933F)),
  ModuleDescriptor(
      path: '/demandes',
      label: 'Demandes',
      icon: Icons.public,
      color: Color(0xFF64748B)),
  ModuleDescriptor(
      path: '/parametres',
      label: 'Paramètres',
      icon: Icons.settings_outlined,
      color: Color(0xFF475569)),
];
