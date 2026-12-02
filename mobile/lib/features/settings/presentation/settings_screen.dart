import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/auth/user_repo.dart';

/// Landing des Paramètres mobile — même liste que l'ERP web.
/// Sections : Administration, Configuration métier. Chaque carte navigue
/// vers un écran dédié via /parametres/config/<group> ou
/// /parametres/admin/<code>.
class SettingsScreen extends ConsumerWidget {
  const SettingsScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final cs = Theme.of(context).colorScheme;
    final isAdmin = ref.watch(currentUserProvider).valueOrNull?.isAdmin ?? false;

    if (!isAdmin) {
      return Scaffold(
        appBar: AppBar(title: const Text('Paramètres')),
        body: Center(
          child: Padding(
            padding: const EdgeInsets.all(24),
            child: Text(
              'Accès réservé aux administrateurs.',
              textAlign: TextAlign.center,
              style: TextStyle(color: cs.onSurface.withOpacity(0.7)),
            ),
          ),
        ),
      );
    }

    return Scaffold(
      appBar: AppBar(title: const Text('Paramètres')),
      body: ListView(
        padding: const EdgeInsets.fromLTRB(16, 16, 16, 24),
        children: const [
          _SectionLabel('ADMINISTRATION'),
          SizedBox(height: 8),
          _AdminTile(
            code: 'users',
            title: 'Utilisateurs',
            subtitle: 'Comptes staff, rôles, affectations',
            icon: Icons.people_outline,
          ),
          _AdminTile(
            code: 'roles',
            title: 'Rôles & permissions',
            subtitle: 'Matrice de droits par module',
            icon: Icons.lock_outline,
          ),
          _AdminTile(
            code: 'vehicles',
            title: 'Véhicules',
            subtitle: 'Marques & modèles du parc',
            icon: Icons.directions_car_outlined,
          ),
          _AdminTile(
            code: 'branches',
            title: 'Agences',
            subtitle: 'Points de vente & structure',
            icon: Icons.business_outlined,
          ),
          SizedBox(height: 20),
          _SectionLabel('CONFIGURATION MÉTIER'),
          SizedBox(height: 8),
          _ConfigTile(
            group: 'clients',
            title: 'Clients',
            subtitle: 'Documents requis, âge minimum, conformité KYC, numérotation',
            icon: Icons.badge_outlined,
          ),
          _ConfigTile(
            group: 'reservations',
            title: 'Réservations',
            subtitle: 'Auto-annulation, rappels, type par défaut, caution',
            icon: Icons.event_available_outlined,
          ),
          _ConfigTile(
            group: 'contracts',
            title: 'Contrats',
            subtitle: 'Km inclus, caution, jour de prélèvement, seuil approbation',
            icon: Icons.description_outlined,
          ),
          _ConfigTile(
            group: 'invoicing',
            title: 'Facturation',
            subtitle: 'Préfixes, TVA, jours nets, source d\'échéance, mentions',
            icon: Icons.receipt_long_outlined,
          ),
          _ConfigTile(
            group: 'payments',
            title: 'Paiements',
            subtitle: 'Devise, grâce chèque, paiements partiels',
            icon: Icons.payments_outlined,
          ),
          _ConfigTile(
            group: 'notifications',
            title: 'Notifications',
            subtitle: 'Fenêtres d\'alerte assurance, visite, vignette, contrat',
            icon: Icons.notifications_outlined,
          ),
          _ConfigTile(
            group: 'branding',
            title: 'Entreprise',
            subtitle: 'Identité légale, ICE, RC, IF, CNSS, langue, fuseau',
            icon: Icons.apartment_outlined,
          ),
          SizedBox(height: 20),
          _SectionLabel('SYSTÈME'),
          SizedBox(height: 8),
          _RouteTile(
            path: '/notifications',
            title: 'Notifications',
            subtitle: "Centre d'alertes & accusés de réception",
            icon: Icons.notifications_outlined,
          ),
          _RouteTile(
            path: '/documents',
            title: 'Documents',
            subtitle: 'Centre documentaire (contrats, pièces, PDFs)',
            icon: Icons.folder_open,
          ),
          _RouteTile(
            path: '/audit',
            title: 'Audit & traçabilité',
            subtitle: 'Journal des actions, signatures, décisions',
            icon: Icons.fact_check_outlined,
          ),
        ],
      ),
    );
  }
}

class _SectionLabel extends StatelessWidget {
  const _SectionLabel(this.text);
  final String text;
  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Text(
      text,
      style: TextStyle(
          fontSize: 11,
          fontWeight: FontWeight.w900,
          letterSpacing: 1.6,
          color: cs.onSurface.withOpacity(0.55)),
    );
  }
}

abstract class _BaseTile extends StatelessWidget {
  const _BaseTile({
    required this.title,
    required this.subtitle,
    required this.icon,
  });

  final String title;
  final String subtitle;
  final IconData icon;

  void onTap(BuildContext context);

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Padding(
      padding: const EdgeInsets.only(bottom: 10),
      child: InkWell(
        borderRadius: BorderRadius.circular(16),
        onTap: () => onTap(context),
        child: Container(
          padding: const EdgeInsets.all(14),
          decoration: BoxDecoration(
            color: cs.surface,
            borderRadius: BorderRadius.circular(16),
            border: Border.all(color: Theme.of(context).dividerColor),
          ),
          child: Row(
            children: [
              Container(
                width: 44,
                height: 44,
                decoration: BoxDecoration(
                  color: const Color(0xFFB8933F).withOpacity(0.12),
                  borderRadius: BorderRadius.circular(12),
                ),
                alignment: Alignment.center,
                child: Icon(icon, color: const Color(0xFFB8933F)),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(title,
                        style: TextStyle(
                            fontSize: 15,
                            fontWeight: FontWeight.w900,
                            color: cs.onSurface)),
                    const SizedBox(height: 2),
                    Text(subtitle,
                        style: TextStyle(
                            fontSize: 12,
                            color: cs.onSurface.withOpacity(0.6))),
                  ],
                ),
              ),
              Icon(Icons.chevron_right, color: cs.onSurface.withOpacity(0.35)),
            ],
          ),
        ),
      ),
    );
  }
}

class _ConfigTile extends _BaseTile {
  const _ConfigTile({
    required this.group,
    required super.title,
    required super.subtitle,
    required super.icon,
  });
  final String group;

  @override
  void onTap(BuildContext context) =>
      context.go('/parametres/config/$group');
}

class _AdminTile extends _BaseTile {
  const _AdminTile({
    required this.code,
    required super.title,
    required super.subtitle,
    required super.icon,
  });
  final String code;

  @override
  void onTap(BuildContext context) =>
      context.go('/parametres/admin/$code');
}

class _RouteTile extends _BaseTile {
  const _RouteTile({
    required this.path,
    required super.title,
    required super.subtitle,
    required super.icon,
  });
  final String path;

  @override
  void onTap(BuildContext context) => context.go(path);
}
