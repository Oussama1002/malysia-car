import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart';

import '../../../core/api/api_client.dart';

/// Audit & traçabilité — vue mobile des 50 derniers logs audit_logs
/// (GET /v1/audit), avec un bottom sheet de détail au tap qui reprend
/// la même structure Avant / Après que l'ERP web, en français.
class AuditScreen extends ConsumerStatefulWidget {
  const AuditScreen({super.key});

  @override
  ConsumerState<AuditScreen> createState() => _AuditScreenState();
}

class _AuditScreenState extends ConsumerState<AuditScreen> {
  late Future<List<Map<String, dynamic>>> _future;
  static final _dateFmt = DateFormat('dd/MM/yyyy HH:mm', 'fr');
  static final _dateFmtSec = DateFormat('dd/MM/yyyy HH:mm:ss', 'fr');

  @override
  void initState() {
    super.initState();
    _future = _load();
  }

  Future<List<Map<String, dynamic>>> _load() async {
    final api = ref.read(apiClientProvider);
    final data = await api.getData('/audit', query: {'per_page': 50});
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

  void _reload() => setState(() => _future = _load());

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Scaffold(
      appBar: AppBar(
        title: const Text('Audit & traçabilité'),
        leading: IconButton(
          icon: const Icon(Icons.arrow_back),
          onPressed: () => context.go('/parametres'),
        ),
        actions: [
          IconButton(icon: const Icon(Icons.refresh), onPressed: _reload),
        ],
      ),
      body: FutureBuilder<List<Map<String, dynamic>>>(
        future: _future,
        builder: (context, snap) {
          if (snap.connectionState == ConnectionState.waiting) {
            return const Center(child: CircularProgressIndicator());
          }
          if (snap.hasError) {
            return Padding(
              padding: const EdgeInsets.all(20),
              child: Center(
                child: Text('Impossible de charger les logs.\n${snap.error}',
                    textAlign: TextAlign.center,
                    style: TextStyle(color: cs.onSurface.withOpacity(0.7))),
              ),
            );
          }
          final rows = snap.data ?? const [];
          if (rows.isEmpty) {
            return Center(
              child: Padding(
                padding: const EdgeInsets.all(20),
                child: Text('Aucun log pour le moment.',
                    style: TextStyle(color: cs.onSurface.withOpacity(0.6))),
              ),
            );
          }
          return RefreshIndicator(
            onRefresh: () async => _reload(),
            child: ListView.separated(
              padding: const EdgeInsets.all(16),
              itemCount: rows.length,
              separatorBuilder: (_, __) => const SizedBox(height: 8),
              itemBuilder: (_, i) => _tile(rows[i], cs),
            ),
          );
        },
      ),
    );
  }

  Widget _tile(Map<String, dynamic> r, ColorScheme cs) {
    final label = _translateActionLabel(
        r['action_label']?.toString(), (r['action'] ?? '').toString());
    final module = _moduleFr[(r['module'] ?? '').toString()] ??
        (r['module'] ?? '').toString();
    final actor = (r['actor_email'] ?? r['user_id'] ?? '—').toString();
    final date = (r['occurred_at'] ?? '').toString();
    DateTime? d;
    try {
      d = DateTime.parse(date).toLocal();
    } catch (_) {
      d = null;
    }
    final legal = r['legal_significance'] == true;
    return InkWell(
      borderRadius: BorderRadius.circular(14),
      onTap: () => _openDetail(context, r),
      child: Container(
        padding: const EdgeInsets.all(12),
        decoration: BoxDecoration(
          color: cs.surface,
          borderRadius: BorderRadius.circular(14),
          border: Border.all(color: Theme.of(context).dividerColor),
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Expanded(
                  child: Text(label,
                      style: const TextStyle(
                          fontWeight: FontWeight.w900, fontSize: 14),
                      maxLines: 2,
                      overflow: TextOverflow.ellipsis),
                ),
                if (legal)
                  Container(
                    padding: const EdgeInsets.symmetric(
                        horizontal: 8, vertical: 2),
                    decoration: BoxDecoration(
                      color: Colors.amber.withOpacity(0.2),
                      borderRadius: BorderRadius.circular(6),
                    ),
                    child: Text('Juridique',
                        style: TextStyle(
                            fontSize: 10,
                            fontWeight: FontWeight.w900,
                            color: Colors.amber.shade900)),
                  ),
                const SizedBox(width: 6),
                Icon(Icons.chevron_right,
                    size: 20, color: cs.onSurface.withOpacity(0.35)),
              ],
            ),
            const SizedBox(height: 4),
            Text(
              [
                if (module.isNotEmpty) module,
                actor,
                if (d != null) _dateFmt.format(d),
              ].join(' · '),
              style: TextStyle(
                  fontSize: 12, color: cs.onSurface.withOpacity(0.65)),
            ),
          ],
        ),
      ),
    );
  }

  void _openDetail(BuildContext context, Map<String, dynamic> r) {
    showModalBottomSheet(
      context: context,
      isScrollControlled: true,
      backgroundColor: Theme.of(context).colorScheme.surface,
      shape: const RoundedRectangleBorder(
        borderRadius: BorderRadius.vertical(top: Radius.circular(18)),
      ),
      builder: (_) => DraggableScrollableSheet(
        expand: false,
        initialChildSize: 0.75,
        minChildSize: 0.4,
        maxChildSize: 0.95,
        builder: (_, scrollCtrl) => _AuditDetail(log: r, scrollCtrl: scrollCtrl),
      ),
    );
  }
}

class _AuditDetail extends StatelessWidget {
  const _AuditDetail({required this.log, required this.scrollCtrl});
  final Map<String, dynamic> log;
  final ScrollController scrollCtrl;

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final actionLabel = _translateActionLabel(
        log['action_label']?.toString(), (log['action'] ?? '').toString());
    final module = _moduleFr[(log['module'] ?? '').toString()] ??
        (log['module'] ?? '').toString();
    final entity = _translateEntity(log['entity_type']?.toString());
    final actor = (log['actor_email'] ?? log['user_id'] ?? '—').toString();
    final occurredAt = log['occurred_at']?.toString() ?? '';
    DateTime? d;
    try {
      d = DateTime.parse(occurredAt).toLocal();
    } catch (_) {}
    final before = log['before_data'];
    final after = log['after_data'];
    final ip = (log['ip_address'] ?? '').toString();
    final legal = log['legal_significance'] == true;

    return Padding(
      padding: EdgeInsets.only(
        bottom: MediaQuery.of(context).viewInsets.bottom,
      ),
      child: Column(
        children: [
          Container(
            margin: const EdgeInsets.only(top: 8),
            width: 44,
            height: 4,
            decoration: BoxDecoration(
              color: cs.onSurface.withOpacity(0.2),
              borderRadius: BorderRadius.circular(2),
            ),
          ),
          Expanded(
            child: ListView(
              controller: scrollCtrl,
              padding: const EdgeInsets.fromLTRB(16, 16, 16, 24),
              children: [
                Text(actionLabel,
                    style: const TextStyle(
                        fontSize: 18, fontWeight: FontWeight.w900)),
                const SizedBox(height: 8),
                Wrap(
                  spacing: 8,
                  runSpacing: 6,
                  children: [
                    _chip(module, Colors.blueGrey),
                    if (entity != '—') _chip(entity, Colors.indigo),
                    if (legal) _chip('Juridique', Colors.amber.shade700),
                  ],
                ),
                const SizedBox(height: 14),
                _MetaRow(label: 'Acteur', value: actor),
                if (d != null)
                  _MetaRow(
                      label: 'Date & heure',
                      value: _AuditScreenState._dateFmtSec.format(d)),
                if (ip.isNotEmpty)
                  _MetaRow(label: 'Adresse IP', value: ip),
                const SizedBox(height: 16),
                _DiffBlock(title: 'Avant', data: before),
                const SizedBox(height: 12),
                _DiffBlock(title: 'Après', data: after),
              ],
            ),
          ),
        ],
      ),
    );
  }

  Widget _chip(String label, Color color) => Container(
        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
        decoration: BoxDecoration(
          color: color.withOpacity(0.12),
          borderRadius: BorderRadius.circular(8),
        ),
        child: Text(label,
            style: TextStyle(
                fontSize: 11, fontWeight: FontWeight.w900, color: color)),
      );
}

class _MetaRow extends StatelessWidget {
  const _MetaRow({required this.label, required this.value});
  final String label;
  final String value;
  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 3),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          SizedBox(
            width: 110,
            child: Text(label,
                style: TextStyle(
                    fontSize: 12,
                    fontWeight: FontWeight.w700,
                    color: cs.onSurface.withOpacity(0.6))),
          ),
          Expanded(
            child: Text(value, style: const TextStyle(fontSize: 13)),
          ),
        ],
      ),
    );
  }
}

class _DiffBlock extends StatelessWidget {
  const _DiffBlock({required this.title, required this.data});
  final String title;
  final dynamic data;

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final entries = _entries(data);
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: cs.onSurface.withOpacity(0.04),
        borderRadius: BorderRadius.circular(12),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(title.toUpperCase(),
              style: TextStyle(
                  fontSize: 11,
                  fontWeight: FontWeight.w900,
                  letterSpacing: 1.2,
                  color: cs.onSurface.withOpacity(0.55))),
          const SizedBox(height: 8),
          if (entries.isEmpty)
            Text('—',
                style: TextStyle(color: cs.onSurface.withOpacity(0.55)))
          else
            Table(
              columnWidths: const {
                0: IntrinsicColumnWidth(),
                1: FlexColumnWidth(),
              },
              defaultVerticalAlignment: TableCellVerticalAlignment.top,
              children: [
                for (final e in entries)
                  TableRow(children: [
                    Padding(
                      padding: const EdgeInsets.only(right: 12, bottom: 6),
                      child: Text(_fieldFr[e.key] ?? _humanize(e.key),
                          style: TextStyle(
                              fontSize: 12,
                              fontWeight: FontWeight.w700,
                              color: cs.onSurface.withOpacity(0.7))),
                    ),
                    Padding(
                      padding: const EdgeInsets.only(bottom: 6),
                      child: Text(_formatValue(e.key, e.value),
                          style: const TextStyle(
                              fontSize: 12, fontFamily: 'monospace')),
                    ),
                  ]),
              ],
            ),
        ],
      ),
    );
  }

  List<MapEntry<String, dynamic>> _entries(dynamic data) {
    if (data is! Map) return const [];
    const hidden = {'id', 'company_id', 'created_at', 'updated_at', 'deleted_at'};
    return data.entries
        .map((e) => MapEntry(e.key.toString(), e.value))
        .where((e) => !hidden.contains(e.key))
        .toList();
  }
}

String _humanize(String key) => key.replaceAll('_', ' ');

String _formatValue(String key, dynamic v) {
  if (v == null) return '—';
  final s = v.toString();
  if (s.isEmpty) return '—';
  if (_statusFr.containsKey(s)) return _statusFr[s]!;
  final uuidRe = RegExp(r'^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$', caseSensitive: false);
  if (uuidRe.hasMatch(s)) {
    final k = key.toLowerCase();
    final prefix = k.contains('vehicle')
        ? 'VHL'
        : k.contains('customer')
            ? 'CLT'
            : k.contains('contract')
                ? 'CTR'
                : k.contains('reservation')
                    ? 'RSV'
                    : k.contains('user')
                        ? 'USR'
                        : 'ID';
    return '$prefix-${s.replaceAll('-', '').substring(0, 8).toUpperCase()}';
  }
  return s;
}

String _translateActionLabel(String? rawLabel, String action) {
  final label = rawLabel ?? '';
  if (label.isEmpty) return _actionFr[action] ?? action;
  final m = RegExp(r'^Statut\s+(\w+)\s*[→]\s*(\w+)$', caseSensitive: false)
      .firstMatch(label);
  if (m != null) {
    final from = _statusFr[m.group(1)!] ?? m.group(1)!;
    final to = _statusFr[m.group(2)!] ?? m.group(2)!;
    return 'Statut $from → $to';
  }
  if (_actionFr.containsKey(action)) return _actionFr[action]!;
  return _actionFr[label] ?? label;
}

String _translateEntity(String? raw) {
  if (raw == null || raw.isEmpty) return '—';
  final short = raw.contains('\\') ? raw.split('\\').last : raw;
  return _entityFr[short] ?? short;
}

const _moduleFr = <String, String>{
  'auth': 'Authentification',
  'admin': 'Administration',
  'customers': 'Clients',
  'kyc': 'KYC',
  'fleet': 'Flotte',
  'contracts': 'Contrats',
  'credit': 'Crédit',
  'finance': 'Finance',
  'legal': 'Juridique',
  'signature': 'Signature',
  'documents': 'Documents',
  'document_reader': 'Lecture documents',
  'rentals': 'Réservations',
  'gps': 'GPS',
  'used_cars': 'Véhicules occasion',
  'mobile_ops': 'Opérations mobile',
  'notifications': 'Notifications',
  'general': 'Général',
  'system': 'Système',
};

const _actionFr = <String, String>{
  'status_changed': 'Changement de statut',
  'created': 'Création',
  'updated': 'Modification',
  'deleted': 'Suppression',
  'approved': 'Approbation',
  'rejected': 'Rejet',
  'activated': 'Activation',
  'terminated': 'Résiliation',
  'login': 'Connexion',
  'logout': 'Déconnexion',
  'password_changed': 'Changement mot de passe',
  'blacklist_added': 'Ajout liste noire',
  'blacklist_removed': 'Retrait liste noire',
  'document_uploaded': 'Document uploadé',
  'document_extracted': 'Extraction OCR',
  'vehicle_swap_requested': 'Demande changement véhicule',
  'vehicle_swap_approved': 'Changement véhicule validé',
  'vehicle_swap_approved_instant': 'Changement véhicule immédiat',
  'reservation_deleted': 'Réservation supprimée',
  'vehicle_swap_rejected': 'Changement véhicule refusé',
  'critical_notification_created': 'Notification critique',
  'pdf_generated': 'PDF généré',
  'document_downloaded': 'Accès document',
  'document_generated': 'Document généré',
  'document_linked': 'Document lié',
  'signature_requested': 'Signature demandée',
  'signature_completed': 'Signature complétée',
  'payment_received': 'Paiement reçu',
  'payment_created': 'Paiement créé',
  'schedule_generated': 'Échéancier généré',
};

const _statusFr = <String, String>{
  'draft': 'brouillon',
  'reserved': 'réservé',
  'confirmed': 'confirmé',
  'active': 'en cours',
  'returned': 'retourné',
  'closed': 'clôturé',
  'cancelled': 'annulé',
  'pending': 'en attente',
  'approved': 'approuvé',
  'terminated': 'résilié',
  'processing': 'en traitement',
  'extracted': 'extrait',
  'failed': 'échoué',
  'validated': 'validé',
};

const _entityFr = <String, String>{
  'Contract': 'Contrat',
  'Customer': 'Client',
  'Vehicle': 'Véhicule',
  'Invoice': 'Facture',
  'Payment': 'Paiement',
  'Reservation': 'Réservation',
  'Mission': 'Mission',
  'Expense': 'Dépense',
  'Document': 'Document',
  'User': 'Utilisateur',
  'MobileLoginRequest': 'Connexion mobile',
  'mobile_login_request': 'Connexion mobile',
  'user': 'Utilisateur',
};

const _fieldFr = <String, String>{
  'old_vehicle_id': 'Ancien véhicule',
  'new_vehicle_id': 'Nouveau véhicule',
  'vehicle_id': 'Véhicule',
  'customer_id': 'Client',
  'contract_id': 'Contrat',
  'reservation_id': 'Réservation',
  'status': 'Statut',
  'reason': 'Motif',
  'requested_by': 'Demandé par',
  'resolved_by': 'Résolu par',
  'requested_at': 'Demandé le',
  'resolved_at': 'Résolu le',
  'financial_action': 'Action financière',
  'note': 'Note',
  'base_amount': 'Montant de base',
  'monthly_payment': 'Mensualité',
  'start_date': 'Date de début',
  'end_date': 'Date de fin',
  'duration_months': 'Durée (mois)',
  'payment_method': 'Mode de paiement',
  'target_user': 'Utilisateur',
  'target_user_id': 'Utilisateur',
  'target_email': 'E-mail',
  'target_role': 'Rôle',
  'device_name': 'Appareil',
  'ip_address': 'Adresse IP',
  'user_agent': 'Navigateur / client',
  'expires_at': 'Expire le',
  'decided_at': 'Décidé le',
  'first_name': 'Prénom',
  'last_name': 'Nom',
  'email': 'E-mail',
  'phone': 'Téléphone',
  'locale': 'Langue',
  'avatar_path': 'Avatar',
  'avatar': 'Avatar',
  'employee_code': 'Code employé',
  'timezone': 'Fuseau horaire',
  'branch_id': 'Agence',
  'last_login_at': 'Dernière connexion',
  'login_window_start': 'Début plage connexion',
  'login_window_end': 'Fin plage connexion',
  'description': 'Description',
  'code': 'Code',
  'name': 'Nom',
  'active': 'Actif',
  'is_active': 'Actif',
  'company_id': 'Société',
  'role_ids': 'Rôles',
  'branch_ids': 'Agences',
};
