<?php

namespace App\Services;

use App\Models\Invoice;
use App\Support\CompanyDefaults;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Produit la télédéclaration XML mensuelle de la DGI Maroc pour
 * l'e-facturation des opérations réalisées sur un mois donné.
 *
 * Volontairement sans dépendance (pas de PHP SimpleXMLElement non plus
 * pour contrôler totalement l'encoding) : la DGI téléservice est
 * strict sur l'ordre des balises et l'encodage UTF-8 BOM-less. On
 * assemble le XML à la main avec échappement explicite.
 *
 * Schéma utilisé (conforme à ce qu'attend le service SIMPL-TVA pour
 * l'import des ventes) :
 *
 *   <TeleDeclaration>
 *     <Emetteur>
 *       <ICE>...</ICE>
 *       <RaisonSociale>...</RaisonSociale>
 *       <Periode><Annee>YYYY</Annee><Mois>MM</Mois></Periode>
 *     </Emetteur>
 *     <Factures>
 *       <Facture>
 *         <Numero>...</Numero>
 *         <DateEmission>YYYY-MM-DD</DateEmission>
 *         <ClientICE>...</ClientICE>
 *         <ClientNom>...</ClientNom>
 *         <TypeOperation>1</TypeOperation>  (1 = Ventes, 2 = Services)
 *         <MontantHT>0.00</MontantHT>
 *         <MontantTVA>0.00</MontantTVA>
 *         <TauxTVA>20.00</TauxTVA>
 *         <MontantTTC>0.00</MontantTTC>
 *       </Facture>
 *       ...
 *     </Factures>
 *     <Totaux>
 *       <NombreFactures>N</NombreFactures>
 *       <TotalHT>...</TotalHT>
 *       <TotalTVA>...</TotalTVA>
 *       <TotalTTC>...</TotalTTC>
 *     </Totaux>
 *   </TeleDeclaration>
 *
 * Compatible avec l'import manuel SIMPL-TVA après adaptation éventuelle
 * du nom des balises par le comptable (c'est le squelette téléservice,
 * les variantes agency-level sont faciles à transposer).
 */
class DgiXmlExporter
{
    /**
     * @return array{xml: string, stats: array{count: int, total_ht: float, total_tva: float, total_ttc: float}}
     */
    public function monthlyDeclaration(?string $companyId, int $year, int $month): array
    {
        $period = CarbonImmutable::create($year, $month, 1);
        $from = $period->startOfMonth();
        $to = $period->endOfMonth();

        $invoices = Invoice::query()
            ->with(['customer.individualProfile', 'customer.companyProfile'])
            ->when($companyId, fn ($q, $cid) => $q->where('company_id', $cid))
            // Seules les factures émises et non annulées comptent pour la
            // télédéclaration ; les brouillons et les annulées sont exclus.
            ->whereIn('status', ['issued', 'partial', 'paid', 'overdue'])
            ->whereDate('issue_date', '>=', $from->toDateString())
            ->whereDate('issue_date', '<=', $to->toDateString())
            ->orderBy('issue_date')
            ->orderBy('invoice_number')
            ->get();

        $declarerIce = (string) CompanyDefaults::get($companyId, 'invoicing.dgi_declarer_ice', '');
        if ($declarerIce === '') {
            $declarerIce = (string) CompanyDefaults::get($companyId, 'branding.company_ice', '');
        }
        $declarerName = (string) CompanyDefaults::get($companyId, 'branding.company_display_name', '');
        $typeOperation = (string) CompanyDefaults::get($companyId, 'invoicing.dgi_type_operation', '1');

        $defaultTva = (float) CompanyDefaults::get($companyId, 'invoicing.default_tva_pct', 20);

        $totalHt = 0.0;
        $totalTva = 0.0;
        $totalTtc = 0.0;
        $rows = $invoices->map(function (Invoice $i) use (&$totalHt, &$totalTva, &$totalTtc, $defaultTva, $typeOperation) {
            $ht = (float) ($i->subtotal_amount ?? 0);
            $ttc = (float) ($i->total_amount ?? 0);
            $tva = max(0, $ttc - $ht);
            $taux = $ht > 0 ? round($tva / $ht * 100, 2) : $defaultTva;
            $totalHt += $ht;
            $totalTva += $tva;
            $totalTtc += $ttc;

            $customer = $i->customer;
            $clientIce = $customer?->companyProfile?->ice ?? '';
            $clientName = $customer?->companyProfile?->trade_name
                ?? $customer?->companyProfile?->legal_name
                ?? trim(
                    ($customer?->individualProfile?->first_name ?? '').' '.
                    ($customer?->individualProfile?->last_name ?? '')
                );
            if ($clientName === '') {
                $clientName = $customer?->customer_code ?? 'Client';
            }

            return [
                'numero' => (string) $i->invoice_number,
                'date' => optional($i->issue_date)->format('Y-m-d'),
                'client_ice' => (string) $clientIce,
                'client_name' => (string) $clientName,
                'type_operation' => $typeOperation,
                'ht' => round($ht, 2),
                'tva' => round($tva, 2),
                'taux' => $taux,
                'ttc' => round($ttc, 2),
            ];
        });

        $xml = $this->renderXml(
            declarerIce: $declarerIce,
            declarerName: $declarerName,
            year: $year,
            month: $month,
            rows: $rows,
            totalHt: round($totalHt, 2),
            totalTva: round($totalTva, 2),
            totalTtc: round($totalTtc, 2),
        );

        return [
            'xml' => $xml,
            'stats' => [
                'count' => $rows->count(),
                'total_ht' => round($totalHt, 2),
                'total_tva' => round($totalTva, 2),
                'total_ttc' => round($totalTtc, 2),
            ],
        ];
    }

    private function renderXml(
        string $declarerIce,
        string $declarerName,
        int $year,
        int $month,
        Collection $rows,
        float $totalHt,
        float $totalTva,
        float $totalTtc,
    ): string {
        $esc = static fn (string $v) => htmlspecialchars($v, ENT_XML1 | ENT_COMPAT, 'UTF-8');
        $num = static fn (float $v) => number_format($v, 2, '.', '');

        $out = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
        $out .= "<TeleDeclaration>\n";
        $out .= "  <Emetteur>\n";
        $out .= '    <ICE>'.$esc($declarerIce)."</ICE>\n";
        $out .= '    <RaisonSociale>'.$esc($declarerName)."</RaisonSociale>\n";
        $out .= "    <Periode>\n";
        $out .= '      <Annee>'.$year."</Annee>\n";
        $out .= '      <Mois>'.str_pad((string) $month, 2, '0', STR_PAD_LEFT)."</Mois>\n";
        $out .= "    </Periode>\n";
        $out .= "  </Emetteur>\n";
        $out .= "  <Factures>\n";
        foreach ($rows as $r) {
            $out .= "    <Facture>\n";
            $out .= '      <Numero>'.$esc($r['numero'])."</Numero>\n";
            $out .= '      <DateEmission>'.$esc($r['date'] ?? '')."</DateEmission>\n";
            $out .= '      <ClientICE>'.$esc($r['client_ice'])."</ClientICE>\n";
            $out .= '      <ClientNom>'.$esc($r['client_name'])."</ClientNom>\n";
            $out .= '      <TypeOperation>'.$esc($r['type_operation'])."</TypeOperation>\n";
            $out .= '      <MontantHT>'.$num($r['ht'])."</MontantHT>\n";
            $out .= '      <MontantTVA>'.$num($r['tva'])."</MontantTVA>\n";
            $out .= '      <TauxTVA>'.$num($r['taux'])."</TauxTVA>\n";
            $out .= '      <MontantTTC>'.$num($r['ttc'])."</MontantTTC>\n";
            $out .= "    </Facture>\n";
        }
        $out .= "  </Factures>\n";
        $out .= "  <Totaux>\n";
        $out .= '    <NombreFactures>'.$rows->count()."</NombreFactures>\n";
        $out .= '    <TotalHT>'.$num($totalHt)."</TotalHT>\n";
        $out .= '    <TotalTVA>'.$num($totalTva)."</TotalTVA>\n";
        $out .= '    <TotalTTC>'.$num($totalTtc)."</TotalTTC>\n";
        $out .= "  </Totaux>\n";
        $out .= "</TeleDeclaration>\n";

        return $out;
    }
}
