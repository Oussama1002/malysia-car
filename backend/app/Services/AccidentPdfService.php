<?php

namespace App\Services;

use App\Domain\Documents\DocumentClassification;
use App\Models\Customer;
use App\Models\GeneratedDocument;
use App\Models\ReservationDriver;
use App\Models\User;
use App\Models\VehicleAccident;
use App\Support\CompanyDefaults;

/**
 * PDFs du module Sinistres (spec §10) :
 *  - `declaration` : déclaration de sinistre à transmettre à l'assureur ;
 *  - `summary`     : récap financier + historique, pour le dossier interne.
 *
 * La facture de recouvrement au tiers (§10.2) reste rendue par
 * GeneratedDocumentController::generateInvoice (entité = Invoice).
 *
 * Les deux documents sont enregistrés avec entity_type = VehicleAccident et
 * la classification `legal` ; DocumentAccessService applique ensuite les
 * règles d'accès propres aux sinistres (accidents.view + agence).
 */
class AccidentPdfService
{
    public const LAYOUTS = ['declaration', 'summary'];

    /** Libellés FR des types de pièces (spec §2.3). */
    public const DOC_TYPE_LABELS = [
        'photo'            => 'Photos',
        'amicable_report'  => 'Constat amiable',
        'police_report'    => 'Procès-verbal de police',
        'expert_report'    => "Rapport d'expertise",
        'repair_quote'     => 'Devis de réparation',
        'repair_invoice'   => 'Facture de réparation',
        'insurer_decision' => "Décision de l'assureur",
        'other'            => 'Autres pièces',
    ];

    public const STATUS_LABELS = [
        'declared'         => 'Déclaré',
        'documented'       => 'Documenté',
        'quoted'           => 'Devis reçu',
        'under_repair'     => 'En réparation',
        'repaired'         => 'Réparé',
        'invoiced_insurer' => 'Facturé assureur',
        'closed'           => 'Clôturé',
    ];

    public const SEVERITY_LABELS = [
        'minor'      => 'Mineur',
        'major'      => 'Majeur',
        'total_loss' => 'Perte totale',
    ];

    public const RESPONSIBILITY_LABELS = [
        'client'      => 'Client',
        'third_party' => 'Tiers',
        'company'     => 'Agence',
        'insurance'   => 'Assurance',
    ];

    public function __construct(
        private readonly PdfService $pdf,
        private readonly AccidentFinanceService $finance,
    ) {}

    public function render(VehicleAccident $accident, string $layout, ?User $user): GeneratedDocument
    {
        $accident->loadMissing([
            'vehicle.brand',
            'vehicle.model',
            'driver',
            'contract.customer.individualProfile',
            'contract.customer.companyProfile',
            'documents',
            'history.actor',
            'insurancePolicy',
        ]);

        $companyId = $user?->company_id ?? $accident->vehicle?->company_id;
        $ref = $this->reference($accident);

        $data = [
            'accident'       => $accident,
            'vehicle'        => $accident->vehicle,
            'policy'         => $accident->insurancePolicy,
            'contract'       => $accident->contract,
            'customer'       => $this->customerBlock($accident->contract?->customer),
            'driver'         => $this->driverBlock($accident),
            'documentCounts' => $this->documentCounts($accident),
            'company'        => $this->companyBlock($companyId),
            'labels'         => [
                'status'         => self::STATUS_LABELS,
                'severity'       => self::SEVERITY_LABELS,
                'responsibility' => self::RESPONSIBILITY_LABELS,
            ],
            'reference'      => $ref,
            'documentRef'    => $ref,
        ];
        $data['brandName'] = $data['company']['name'] ?: 'DriveFlow';

        if ($layout === 'summary') {
            $data['finance'] = $this->finance->summary($accident);
            $data['title'] = 'Dossier sinistre '.$ref;
            $view = 'pdf.accident_summary';
            $type = 'accident_summary';
        } else {
            $data['title'] = 'Déclaration de sinistre '.$ref;
            $view = 'pdf.sinistre_declaration';
            $type = 'accident_declaration';
        }

        $doc = $this->pdf->render(
            view: $view,
            data: $data,
            documentType: $type,
            title: $data['title'],
            entity: $accident,
            user: $user,
            metadata: ['layout' => $layout, 'accident_status' => $accident->status],
        );

        if ($doc->company_id === null && $companyId) {
            $doc->company_id = $companyId;
        }
        $doc->classification = DocumentClassification::LEGAL;
        $doc->save();

        return $doc;
    }

    public function reference(VehicleAccident $accident): string
    {
        return 'SIN-'.str_pad((string) $accident->id, 6, '0', STR_PAD_LEFT);
    }

    /** @return array<string, string> */
    private function companyBlock(?string $companyId): array
    {
        $get = fn (string $k) => trim((string) CompanyDefaults::get($companyId, 'branding.'.$k, ''));

        return [
            'name' => $get('company_display_name'),
            'ice'  => $get('company_ice'),
            'rc'   => $get('company_rc'),
            'if'   => $get('company_if'),
        ];
    }

    /** @return array<string, string|null>|null */
    private function customerBlock(?Customer $customer): ?array
    {
        if (! $customer) {
            return null;
        }
        $isCompany = $customer->customer_type === 'ENTREPRISE';

        return [
            'name'      => $customer->displayName(),
            'type'      => $isCompany ? 'Entreprise' : 'Particulier',
            'id_label'  => $isCompany ? 'ICE' : 'CIN',
            'id_number' => $isCompany
                ? $customer->companyProfile?->ice
                : ($customer->individualProfile?->national_id_number ?: $customer->individualProfile?->passport_number),
            'license'   => $isCompany ? null : $customer->individualProfile?->driving_license_number,
            'phone'     => $this->customerPhone($customer),
        ];
    }

    /**
     * Conducteur au moment du sinistre : conducteur principal de la
     * réservation du contrat (ReservationDriver), sinon le client particulier,
     * sinon l'utilisateur interne renseigné à la déclaration.
     *
     * @return array<string, string|null>|null
     */
    private function driverBlock(VehicleAccident $accident): ?array
    {
        $reservationId = $accident->contract?->reservation_id;
        if ($reservationId) {
            $rd = ReservationDriver::query()
                ->where('reservation_id', $reservationId)
                ->orderByRaw("CASE WHEN driver_type = 'primary' THEN 0 ELSE 1 END")
                ->first();
            if ($rd) {
                return [
                    'name'           => trim(($rd->first_name ?? '').' '.($rd->last_name ?? '')) ?: '—',
                    'cin'            => $rd->cin_passport,
                    'license'        => $rd->license_number,
                    'license_expiry' => $rd->license_expiry?->format('d/m/Y'),
                    'phone'          => $rd->phone,
                    'source'         => 'reservation',
                ];
            }
        }

        $customer = $accident->contract?->customer;
        if ($customer && $customer->customer_type !== 'ENTREPRISE' && $customer->individualProfile) {
            $p = $customer->individualProfile;

            return [
                'name'           => $customer->displayName(),
                'cin'            => $p->national_id_number ?: $p->passport_number,
                'license'        => $p->driving_license_number,
                'license_expiry' => $p->driving_license_expiry?->format('d/m/Y'),
                'phone'          => $this->customerPhone($customer),
                'source'         => 'customer',
            ];
        }

        if ($accident->driver) {
            return [
                'name'           => $accident->driver->name ?? $accident->driver->email,
                'cin'            => null,
                'license'        => null,
                'license_expiry' => null,
                'phone'          => $accident->driver->phone ?? null,
                'source'         => 'user',
            ];
        }

        return null;
    }

    private function customerPhone(Customer $customer): ?string
    {
        $phones = $customer->contacts()
            ->whereIn('contact_type', ['phone', 'mobile', 'PHONE', 'MOBILE'])
            ->orderByDesc('is_primary')
            ->pluck('value');

        return $phones->first() ?: null;
    }

    /** @return array<string, int> libellé FR → nombre */
    private function documentCounts(VehicleAccident $accident): array
    {
        $out = [];
        foreach ($accident->documents->groupBy('type') as $type => $docs) {
            $out[self::DOC_TYPE_LABELS[$type] ?? ucfirst((string) $type)] = $docs->count();
        }

        return $out;
    }
}
