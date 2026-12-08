<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Services\AuditLogger;
use App\Services\DgiXmlExporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Export DGI e-facturation (Maroc). Point d'entrée admin pour produire
 * la télédéclaration XML mensuelle des ventes et pour consulter un
 * aperçu (totaux HT / TVA / TTC + nombre de factures) avant
 * téléchargement.
 */
class DgiController extends Controller
{
    public function __construct(private readonly DgiXmlExporter $exporter) {}

    /**
     * GET /v1/admin/dgi/monthly-declaration/preview?year=YYYY&month=M
     * Renvoie uniquement les totaux calculés sans produire le fichier,
     * pour que l'UI puisse afficher le récapitulatif.
     */
    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'year' => ['required', 'integer', 'min:2020', 'max:2100'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
        ]);
        $cid = optional($request->user())->company_id;

        $result = $this->exporter->monthlyDeclaration($cid, $data['year'], $data['month']);

        return ApiResponse::success([
            'year' => $data['year'],
            'month' => $data['month'],
            'stats' => $result['stats'],
        ]);
    }

    /**
     * GET /v1/admin/dgi/monthly-declaration?year=YYYY&month=M
     * Télécharge la télédéclaration XML prête à être importée dans
     * SIMPL-TVA / DGI téléservice.
     */
    public function download(Request $request): Response
    {
        $data = $request->validate([
            'year' => ['required', 'integer', 'min:2020', 'max:2100'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
        ]);
        $cid = optional($request->user())->company_id;

        $result = $this->exporter->monthlyDeclaration($cid, $data['year'], $data['month']);
        $filename = 'dgi-declaration-'.$data['year'].'-'.str_pad((string) $data['month'], 2, '0', STR_PAD_LEFT).'.xml';

        // Audit : traçabilité administrative (qui a téléchargé quoi).
        AuditLogger::record(
            action: 'dgi_declaration_exported',
            user: $request->user(),
            entityType: 'invoice',
            entityId: null,
            module: 'finance',
            request: $request,
            label: 'Export DGI '.$data['year'].'-'.$data['month'],
            after: [
                'year' => $data['year'],
                'month' => $data['month'],
                'count' => $result['stats']['count'],
                'total_ht' => $result['stats']['total_ht'],
                'total_tva' => $result['stats']['total_tva'],
                'total_ttc' => $result['stats']['total_ttc'],
            ],
        );

        return new Response($result['xml'], 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }
}
