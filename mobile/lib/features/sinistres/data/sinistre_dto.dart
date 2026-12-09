class SinistreDto {
  SinistreDto({
    required this.id,
    required this.vehicleId,
    this.vehicleRegistration,
    this.driverName,
    this.contractId,
    required this.accidentDate,
    this.location,
    this.description,
    required this.severity,
    this.responsibleParty,
    this.policeReportNumber,
    this.insuranceClaimNumber,
    this.estimatedDamageCost,
    this.finalCost,
    required this.status,
    this.thirdPartyName,
    this.thirdPartyCin,
    this.thirdPartyInsurer,
    this.thirdPartyPolicyNumber,
    this.thirdPartyLicensePlate,
    this.declaredToInsurerAt,
    this.expertAppointedAt,
    this.insurerDecision,
    this.locationLat,
    this.locationLng,
    this.documents = const [],
    required this.createdAt,
  });

  final String id;
  final String vehicleId;
  final String? vehicleRegistration;
  final String? driverName;
  final String? contractId;
  final String accidentDate;
  final String? location;
  final String? description;
  final String severity; // minor|major|total_loss
  final String? responsibleParty;
  final String? policeReportNumber;
  final String? insuranceClaimNumber;
  final double? estimatedDamageCost;
  final double? finalCost;
  final String status; // declared|documented|quoted|under_repair|repaired|invoiced_insurer|closed
  final String? thirdPartyName;
  final String? thirdPartyCin;
  final String? thirdPartyInsurer;
  final String? thirdPartyPolicyNumber;
  final String? thirdPartyLicensePlate;
  final String? declaredToInsurerAt;
  final String? expertAppointedAt;
  final String? insurerDecision;
  final double? locationLat;
  final double? locationLng;
  final List<SinistreDocumentDto> documents;
  final String createdAt;

  factory SinistreDto.fromJson(Map<String, dynamic> j) {
    double? asDouble(dynamic v) =>
        v == null ? null : (v is num ? v.toDouble() : double.tryParse(v.toString()));
    return SinistreDto(
      id: j['id'].toString(),
      vehicleId: j['vehicleId']?.toString() ?? j['vehicle_id']?.toString() ?? '',
      vehicleRegistration:
          j['vehicleRegistration']?.toString() ?? j['vehicle_registration']?.toString(),
      driverName: j['driverName']?.toString() ?? j['driver_name']?.toString(),
      contractId: j['contractId']?.toString() ?? j['contract_id']?.toString(),
      accidentDate:
          j['accidentDate']?.toString() ?? j['accident_date']?.toString() ?? '',
      location: j['location']?.toString(),
      description: j['description']?.toString(),
      severity: j['severity']?.toString() ?? 'minor',
      responsibleParty: j['responsibleParty']?.toString() ?? j['responsible_party']?.toString(),
      policeReportNumber: j['policeReportNumber']?.toString() ?? j['police_report_number']?.toString(),
      insuranceClaimNumber:
          j['insuranceClaimNumber']?.toString() ?? j['insurance_claim_number']?.toString(),
      estimatedDamageCost: asDouble(j['estimatedDamageCost'] ?? j['estimated_damage_cost']),
      finalCost: asDouble(j['finalCost'] ?? j['final_cost']),
      status: j['status']?.toString() ?? 'declared',
      thirdPartyName: j['thirdPartyName']?.toString() ?? j['third_party_name']?.toString(),
      thirdPartyCin: j['thirdPartyCin']?.toString() ?? j['third_party_cin']?.toString(),
      thirdPartyInsurer: j['thirdPartyInsurer']?.toString() ?? j['third_party_insurer']?.toString(),
      thirdPartyPolicyNumber:
          j['thirdPartyPolicyNumber']?.toString() ?? j['third_party_policy_number']?.toString(),
      thirdPartyLicensePlate:
          j['thirdPartyLicensePlate']?.toString() ?? j['third_party_license_plate']?.toString(),
      declaredToInsurerAt:
          j['declaredToInsurerAt']?.toString() ?? j['declared_to_insurer_at']?.toString(),
      expertAppointedAt:
          j['expertAppointedAt']?.toString() ?? j['expert_appointed_at']?.toString(),
      insurerDecision: j['insurerDecision']?.toString() ?? j['insurer_decision']?.toString(),
      locationLat: asDouble(j['locationLat'] ?? j['location_lat']),
      locationLng: asDouble(j['locationLng'] ?? j['location_lng']),
      documents: (j['documents'] as List? ?? const [])
          .whereType<Map>()
          .map((e) => SinistreDocumentDto.fromJson(e.map((k, v) => MapEntry(k.toString(), v))))
          .toList(),
      createdAt: j['createdAt']?.toString() ?? j['created_at']?.toString() ?? '',
    );
  }

  String get severityLabel => switch (severity) {
        'minor' => 'Mineur',
        'major' => 'Majeur',
        'total_loss' => 'Perte totale',
        _ => severity,
      };

  String get statusLabel => switch (status) {
        'declared' => 'Déclaré',
        'documented' => 'Documenté',
        'quoted' => 'Devis reçu',
        'under_repair' => 'En réparation',
        'repaired' => 'Réparé',
        'invoiced_insurer' => 'Facturé assureur',
        'closed' => 'Clôturé',
        _ => status,
      };
}

class SinistreDocumentDto {
  SinistreDocumentDto({
    required this.id,
    required this.type,
    required this.filename,
    this.mimeType,
    this.sizeBytes,
    this.capturedAt,
  });

  final String id;
  final String type;
  final String filename;
  final String? mimeType;
  final int? sizeBytes;
  final String? capturedAt;

  factory SinistreDocumentDto.fromJson(Map<String, dynamic> j) => SinistreDocumentDto(
        id: j['id'].toString(),
        type: j['type']?.toString() ?? 'other',
        filename: j['filename']?.toString() ?? '',
        mimeType: j['mimeType']?.toString() ?? j['mime_type']?.toString(),
        sizeBytes: (j['sizeBytes'] ?? j['size_bytes']) is num
            ? (j['sizeBytes'] ?? j['size_bytes']) as int
            : int.tryParse('${j['sizeBytes'] ?? j['size_bytes'] ?? ''}'),
        capturedAt: j['capturedAt']?.toString() ?? j['captured_at']?.toString(),
      );

  String get typeLabel => switch (type) {
        'photo' => 'Photo',
        'amicable_report' => 'Constat amiable',
        'police_report' => 'PV police',
        'expert_report' => 'Rapport expert',
        'repair_quote' => 'Devis réparation',
        'repair_invoice' => 'Facture réparation',
        'insurer_decision' => 'Décision assureur',
        _ => 'Autre',
      };
}
