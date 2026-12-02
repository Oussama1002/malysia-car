import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../../core/router/back_nav.dart';
import '../../../core/widgets/module_scaffold.dart';
import '../data/document_dto.dart';
import '../data/documents_repo.dart';

/// Centre documentaire mobile v2 — hub par module.
/// Affiche une tuile par type d'entité (Clients, Véhicules, Contrats,
/// Réservations, Missions, Factures, Accidents, KYC) avec le nombre
/// total + le nombre de documents qui expirent sous 30 jours. Un tap
/// ouvre la vue focalisée /documents/m/<key>.
class DocumentsScreen extends ConsumerWidget {
  const DocumentsScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final allAsync =
        ref.watch(documentsListProvider(const DocumentFilters()));
    final expiringAsync = ref.watch(documentsExpiringProvider);

    return Scaffold(
      body: ModuleBackground(
        child: SafeArea(
          child: RefreshIndicator(
            onRefresh: () async {
              ref.invalidate(documentsListProvider);
              ref.invalidate(documentsExpiringProvider);
            },
            child: ListView(
              padding: const EdgeInsets.fromLTRB(16, 12, 16, 24),
              children: [
                ModuleHeader(
                  title: 'Centre documentaire',
                  subtitle:
                      'Un module par bibliothèque. Ouvrez une tuile pour parcourir les fichiers d\'une entité seule.',
                  onBack: () => goBackOrHome(context),
                ),
                const SizedBox(height: 14),
                allAsync.when(
                  loading: () => const _StatsRow(totalText: '…', expiringText: '…'),
                  error: (e, _) => _StatsRow(totalText: '—', expiringText: '—'),
                  data: (all) {
                    final total = all.length;
                    final expiring = expiringAsync.valueOrNull?.length ?? 0;
                    return Column(
                      children: [
                        _StatsRow(
                          totalText: total.toString(),
                          expiringText: expiring.toString(),
                        ),
                        const SizedBox(height: 18),
                        _ModuleGrid(all: all),
                      ],
                    );
                  },
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

class _StatsRow extends StatelessWidget {
  const _StatsRow({required this.totalText, required this.expiringText});
  final String totalText;
  final String expiringText;

  @override
  Widget build(BuildContext context) {
    return Row(
      children: [
        Expanded(child: _statCard('Total documents', totalText, null)),
        const SizedBox(width: 10),
        Expanded(child: _statCard('Expirent < 30 j', expiringText, Colors.amber)),
      ],
    );
  }

  Widget _statCard(String label, String value, Color? tone) {
    return Builder(builder: (context) {
      final cs = Theme.of(context).colorScheme;
      final fg = tone ?? cs.onSurface;
      return Container(
        padding: const EdgeInsets.all(12),
        decoration: BoxDecoration(
          color: (tone ?? Colors.transparent).withOpacity(tone == null ? 0 : 0.12),
          borderRadius: BorderRadius.circular(14),
          border: Border.all(
              color: tone?.withOpacity(0.4) ?? Theme.of(context).dividerColor),
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(label.toUpperCase(),
                style: TextStyle(
                    fontSize: 10,
                    fontWeight: FontWeight.w900,
                    letterSpacing: 1.1,
                    color: fg.withOpacity(0.7))),
            const SizedBox(height: 4),
            Text(value,
                style: TextStyle(
                    fontSize: 22, fontWeight: FontWeight.w900, color: fg)),
          ],
        ),
      );
    });
  }
}

class _ModuleGrid extends StatelessWidget {
  const _ModuleGrid({required this.all});
  final List<DocumentDto> all;

  @override
  Widget build(BuildContext context) {
    final totals = <String, int>{};
    for (final d in all) {
      final raw = d.entityType ?? '';
      final k = raw.isEmpty ? 'other' : raw;
      totals[k] = (totals[k] ?? 0) + 1;
    }
    final expiring = <String, int>{};
    final nowMs = DateTime.now().millisecondsSinceEpoch;
    for (final d in all) {
      final raw = d.entityType ?? '';
      final k = raw.isEmpty ? 'other' : raw;
      final exp = d.expiryDate;
      if (exp == null) continue;
      if (exp.millisecondsSinceEpoch - nowMs < 30 * 24 * 60 * 60 * 1000) {
        expiring[k] = (expiring[k] ?? 0) + 1;
      }
    }
    return Column(
      children: [
        for (final m in _modules)
          Padding(
            padding: const EdgeInsets.only(bottom: 10),
            child: _ModuleTile(
              meta: m,
              total: totals[m.entityType] ?? 0,
              expiring: expiring[m.entityType] ?? 0,
            ),
          ),
      ],
    );
  }
}

class _ModuleTile extends StatelessWidget {
  const _ModuleTile({
    required this.meta,
    required this.total,
    required this.expiring,
  });
  final _ModuleMeta meta;
  final int total;
  final int expiring;

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return InkWell(
      borderRadius: BorderRadius.circular(16),
      onTap: () => context.go('/documents/m/${meta.key}'),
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
                color: meta.color.withOpacity(0.12),
                borderRadius: BorderRadius.circular(12),
              ),
              alignment: Alignment.center,
              child: Icon(meta.icon, color: meta.color),
            ),
            const SizedBox(width: 12),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    children: [
                      Flexible(
                        child: Text(meta.label,
                            style: const TextStyle(
                                fontSize: 15, fontWeight: FontWeight.w900)),
                      ),
                      const SizedBox(width: 8),
                      Container(
                        padding: const EdgeInsets.symmetric(
                            horizontal: 7, vertical: 2),
                        decoration: BoxDecoration(
                          color: cs.onSurface.withOpacity(0.08),
                          borderRadius: BorderRadius.circular(6),
                        ),
                        child: Text(total.toString(),
                            style: const TextStyle(
                                fontSize: 11, fontWeight: FontWeight.w900)),
                      ),
                      if (expiring > 0) ...[
                        const SizedBox(width: 6),
                        Container(
                          padding: const EdgeInsets.symmetric(
                              horizontal: 7, vertical: 2),
                          decoration: BoxDecoration(
                            color: Colors.amber.withOpacity(0.2),
                            borderRadius: BorderRadius.circular(6),
                          ),
                          child: Text('⏳ $expiring',
                              style: TextStyle(
                                  fontSize: 11,
                                  fontWeight: FontWeight.w900,
                                  color: Colors.amber.shade900)),
                        ),
                      ],
                    ],
                  ),
                  const SizedBox(height: 2),
                  Text(meta.hint,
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
    );
  }
}

// ---------------------------------------------------------------------------
// Module view
// ---------------------------------------------------------------------------

class DocumentsModuleScreen extends ConsumerStatefulWidget {
  const DocumentsModuleScreen({super.key, required this.moduleKey});
  final String moduleKey;

  @override
  ConsumerState<DocumentsModuleScreen> createState() =>
      _DocumentsModuleScreenState();
}

class _DocumentsModuleScreenState extends ConsumerState<DocumentsModuleScreen> {
  String _expiryStatus = '';
  String _category = '';
  static final _dateFmt = DateFormat('dd/MM/yyyy', 'fr');

  _ModuleMeta get _meta =>
      _modules.firstWhere((m) => m.key == widget.moduleKey,
          orElse: () => _modules.first);

  @override
  Widget build(BuildContext context) {
    final filters = DocumentFilters(
      entityType: _meta.entityType,
      expiryStatus: _expiryStatus,
      category: _category,
    );
    final async = ref.watch(documentsListProvider(filters));

    return Scaffold(
      appBar: AppBar(
        title: Text('Documents · ${_meta.label}'),
        leading: IconButton(
          icon: const Icon(Icons.arrow_back),
          onPressed: () => context.go('/documents'),
        ),
        actions: [
          IconButton(
            icon: const Icon(Icons.refresh),
            onPressed: () => ref.invalidate(documentsListProvider),
          ),
        ],
      ),
      body: async.when(
        loading: () => const Center(child: CircularProgressIndicator()),
        error: (e, _) => Center(
          child: Padding(
            padding: const EdgeInsets.all(20),
            child: Text('Erreur : $e', textAlign: TextAlign.center),
          ),
        ),
        data: (docs) {
          return RefreshIndicator(
            onRefresh: () async => ref.invalidate(documentsListProvider),
            child: ListView(
              padding: const EdgeInsets.all(16),
              children: [
                Text(_meta.hint,
                    style: TextStyle(
                        fontSize: 12,
                        color: Theme.of(context)
                            .colorScheme
                            .onSurface
                            .withOpacity(0.6))),
                const SizedBox(height: 12),
                Row(
                  children: [
                    Expanded(
                      child: DropdownButtonFormField<String>(
                        value: _expiryStatus,
                        decoration: const InputDecoration(
                            labelText: 'Statut expiration',
                            border: OutlineInputBorder(),
                            isDense: true),
                        items: const [
                          DropdownMenuItem(value: '', child: Text('Tous')),
                          DropdownMenuItem(
                              value: 'expired', child: Text('Expirés')),
                          DropdownMenuItem(
                              value: 'expiring_30',
                              child: Text('Expirent < 30 j')),
                          DropdownMenuItem(
                              value: 'missing_expiry',
                              child: Text('Sans date')),
                          DropdownMenuItem(value: 'ok', child: Text('OK')),
                        ],
                        onChanged: (v) =>
                            setState(() => _expiryStatus = v ?? ''),
                      ),
                    ),
                    const SizedBox(width: 8),
                    Expanded(
                      child: TextField(
                        decoration: const InputDecoration(
                            labelText: 'Catégorie',
                            border: OutlineInputBorder(),
                            isDense: true),
                        onSubmitted: (v) => setState(() => _category = v),
                      ),
                    ),
                  ],
                ),
                const SizedBox(height: 12),
                if (docs.isEmpty)
                  Container(
                    padding: const EdgeInsets.all(20),
                    decoration: BoxDecoration(
                      color: Theme.of(context)
                          .colorScheme
                          .onSurface
                          .withOpacity(0.04),
                      borderRadius: BorderRadius.circular(12),
                    ),
                    child: Text(
                      'Aucun fichier attaché aux ${_meta.label.toLowerCase()} avec ces filtres.',
                      textAlign: TextAlign.center,
                      style: TextStyle(
                          color: Theme.of(context)
                              .colorScheme
                              .onSurface
                              .withOpacity(0.6)),
                    ),
                  )
                else
                  for (final d in docs) ...[
                    _DocCard(doc: d, dateFmt: _dateFmt),
                    const SizedBox(height: 8),
                  ],
              ],
            ),
          );
        },
      ),
    );
  }
}

class _DocCard extends ConsumerWidget {
  const _DocCard({required this.doc, required this.dateFmt});
  final DocumentDto doc;
  final DateFormat dateFmt;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final cs = Theme.of(context).colorScheme;
    return Container(
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: cs.surface,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: Theme.of(context).dividerColor),
      ),
      child: Row(
        children: [
          const Icon(Icons.description_outlined,
              color: Color(0xFFB8933F), size: 24),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(doc.title.isEmpty ? '—' : doc.title,
                    style: const TextStyle(
                        fontSize: 13, fontWeight: FontWeight.w900),
                    maxLines: 2,
                    overflow: TextOverflow.ellipsis),
                const SizedBox(height: 2),
                Text(
                  <String>[
                    if ((doc.category ?? '').isNotEmpty)
                      _categoryFr(doc.category ?? ''),
                    _sourceFr(doc.source),
                  ].where((s) => s.isNotEmpty).join(' · '),
                  style: TextStyle(
                      fontSize: 11,
                      color: cs.onSurface.withOpacity(0.6)),
                ),
                if (doc.expiryDate != null) ...[
                  const SizedBox(height: 4),
                  Container(
                    padding: const EdgeInsets.symmetric(
                        horizontal: 7, vertical: 2),
                    decoration: BoxDecoration(
                      color: cs.onSurface.withOpacity(0.08),
                      borderRadius: BorderRadius.circular(6),
                    ),
                    child: Text('Expire : ${dateFmt.format(doc.expiryDate!)}',
                        style: const TextStyle(
                            fontSize: 10, fontWeight: FontWeight.w800)),
                  ),
                ],
              ],
            ),
          ),
          IconButton(
            icon: const Icon(Icons.open_in_new, size: 20),
            onPressed: () async {
              final url = ref
                  .read(documentsRepoProvider)
                  .downloadUrl(doc.id);
              final uri = Uri.parse(url);
              if (await canLaunchUrl(uri)) {
                await launchUrl(uri, mode: LaunchMode.externalApplication);
              }
            },
          ),
        ],
      ),
    );
  }
}

// ---------------------------------------------------------------------------
// Module catalog
// ---------------------------------------------------------------------------

class _ModuleMeta {
  const _ModuleMeta({
    required this.key,
    required this.entityType,
    required this.label,
    required this.hint,
    required this.icon,
    required this.color,
  });
  final String key;
  final String entityType;
  final String label;
  final String hint;
  final IconData icon;
  final Color color;
}

const _modules = <_ModuleMeta>[
  _ModuleMeta(
    key: 'customer',
    entityType: 'customer',
    label: 'Clients',
    hint: 'CIN, permis, justificatifs KYC',
    icon: Icons.people_outline,
    color: Color(0xFF10B981),
  ),
  _ModuleMeta(
    key: 'vehicle',
    entityType: 'vehicle',
    label: 'Véhicules',
    hint: 'Carte grise, assurance, vignette, visite',
    icon: Icons.directions_car_outlined,
    color: Color(0xFFF59E0B),
  ),
  _ModuleMeta(
    key: 'contract',
    entityType: 'contract',
    label: 'Contrats',
    hint: 'Contrats signés, avenants, PV',
    icon: Icons.description_outlined,
    color: Color(0xFF6366F1),
  ),
  _ModuleMeta(
    key: 'reservation',
    entityType: 'reservation',
    label: 'Réservations',
    hint: 'Bons de commande, pièces jointes',
    icon: Icons.event_available_outlined,
    color: Color(0xFF8B5CF6),
  ),
  _ModuleMeta(
    key: 'mission',
    entityType: 'mission',
    label: 'Missions',
    hint: 'Check-lists, photos, signatures',
    icon: Icons.pin_drop_outlined,
    color: Color(0xFFEF4444),
  ),
  _ModuleMeta(
    key: 'invoice',
    entityType: 'invoice',
    label: 'Factures',
    hint: 'Factures émises, reçus',
    icon: Icons.receipt_long_outlined,
    color: Color(0xFF0EA5E9),
  ),
  _ModuleMeta(
    key: 'accident',
    entityType: 'accident',
    label: 'Accidents',
    hint: 'Constats, photos sinistres',
    icon: Icons.warning_amber_outlined,
    color: Color(0xFFEF4444),
  ),
  _ModuleMeta(
    key: 'kyc_case',
    entityType: 'kyc_case',
    label: 'KYC',
    hint: 'Dossiers de conformité',
    icon: Icons.verified_user_outlined,
    color: Color(0xFF06B6D4),
  ),
];

/// French labels for the document categories we know about.
const _categoryFrMap = <String, String>{
  'cin': 'CIN',
  'passport': 'Passeport',
  'driving_license': 'Permis de conduire',
  'vehicle_registration': 'Carte grise',
  'rental_contract': 'Contrat de location',
  'proof_of_address': 'Justificatif de domicile',
  'payslip': 'Fiche de paie',
  'identity_document': "Pièce d'identité",
  'insurance': 'Assurance',
  'general': 'Document',
  'technical_inspection': 'Visite technique',
  'vignette': 'Vignette',
  'carte_grise': 'Carte grise',
  'tax_sticker': 'Vignette',
  'rib': 'RIB',
  'income_proof': 'Justificatif de revenus',
  'address_proof': 'Justificatif de domicile',
  'financial_statements': 'Bilans financiers',
  'rc_cert': 'Attestation RC',
  'ice_cert': 'Attestation ICE',
  'cnss_cert': 'Attestation CNSS',
  'invoice': 'Facture',
  'receipt': 'Reçu',
  'contract_pdf': 'Contrat (PDF)',
  'invoice_pdf': 'Facture (PDF)',
  'accident_report': 'Constat d\'accident',
};

String _categoryFr(String code) {
  if (code.isEmpty) return '';
  return _categoryFrMap[code] ?? code.replaceAll('_', ' ');
}

String _sourceFr(String code) {
  switch (code.toLowerCase()) {
    case 'upload':
      return 'Téléversé';
    case 'generated':
      return 'Généré';
    case '':
      return '';
    default:
      return code;
  }
}
