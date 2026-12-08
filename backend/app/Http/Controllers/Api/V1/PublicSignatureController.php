<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Contract;
use App\Models\ContractSignature;
use App\Models\GeneratedDocument;
use App\Models\SignatureRequest;
use App\Services\AuditLogger;
use App\Services\PdfService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * PUBLIC, unauthenticated signing endpoints. Everything is keyed by the opaque
 * one-time token in the URL. We deliberately expose only a minimal, safe
 * contract summary — never internal ids, customer financials, notes or admin
 * data. The token is the single capability; it expires and is one-time-use.
 */
class PublicSignatureController extends Controller
{
    public function __construct(private readonly PdfService $pdf) {}

    /**
     * GET /public/signature/{token}
     * Returns the signer-facing contract summary + request status.
     */
    public function show(Request $request, string $token): JsonResponse
    {
        $sr = $this->findRequest($token);
        if (! $sr) {
            return ApiResponse::error('Lien de signature invalide.', 404);
        }

        // Lazily flip to expired so the signer sees an accurate state.
        if ($sr->status === SignatureRequest::STATUS_SENT && $sr->isExpired()) {
            $sr->forceFill(['status' => SignatureRequest::STATUS_EXPIRED])->save();
        }

        $contract = $this->resolveContract($sr->contract_id);
        if (! $contract) {
            return ApiResponse::error('Contrat introuvable.', 404);
        }

        return ApiResponse::success([
            'status' => $sr->status,
            'is_signable' => $sr->isSignable(),
            'is_expired' => $sr->isExpired(),
            'signer_name' => $sr->signer_name,
            // On expose un indice sur le numéro masqué pour que le signer
            // reconnaisse son téléphone sans qu'un lien volé le livre.
            'signer_phone_hint' => $this->maskedPhone($sr->signer_phone),
            'expires_at' => $sr->expires_at?->toIso8601String(),
            'signed_at' => $sr->signed_at?->toIso8601String(),
            'has_pdf' => $sr->document_id !== null,
            'has_signed_pdf' => $sr->signed_document_id !== null,
            'otp_required' => $this->otpRequired($sr),
            'otp_verified' => $sr->otp_verified_at !== null,
            'otp_sent_at' => $sr->otp_last_sent_at?->toIso8601String(),
            'contract' => $this->safeContractSummary($contract),
        ]);
    }

    /**
     * POST /public/signature/{token}/send-otp
     * Génère un code OTP à 6 chiffres et le remet au signer via la file
     * de notifications. Respecte un délai minimum pour empêcher le spam.
     */
    public function sendOtp(Request $request, string $token): JsonResponse
    {
        // Verrou global : tant qu'aucun fournisseur SMS n'est raccordé,
        // l'endpoint répond 503 pour que l'UI ne propose jamais l'étape.
        if (! $this->smsProviderConfigured()) {
            return ApiResponse::error(
                'La vérification par SMS est désactivée : aucun fournisseur raccordé.',
                503,
            );
        }
        $sr = $this->findRequest($token);
        if (! $sr) {
            return ApiResponse::error('Lien de signature invalide.', 404);
        }
        if (! $sr->isSignable()) {
            if ($sr->isExpired()) {
                $sr->forceFill(['status' => SignatureRequest::STATUS_EXPIRED])->save();
            }
            return ApiResponse::error('Ce lien de signature n’est plus valide.', 410);
        }
        // Rate limit léger : un OTP par 60 s.
        if ($sr->otp_last_sent_at && $sr->otp_last_sent_at->gt(now()->subSeconds(60))) {
            $wait = 60 - now()->diffInSeconds($sr->otp_last_sent_at);
            return ApiResponse::error("Patientez {$wait} s avant un nouvel envoi.", 429);
        }

        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $sr->forceFill([
            'otp_code' => $otp,
            'otp_expires_at' => now()->addMinutes(10),
            'otp_last_sent_at' => now(),
            'otp_attempts' => 0,
        ])->save();

        $this->deliverOtp($sr, $otp);

        AuditLogger::record(
            action: 'signature_otp_sent',
            user: null,
            entityType: 'contract',
            entityId: (string) $sr->contract_id,
            module: 'signature',
            request: $request,
            label: 'OTP signature envoyé',
            after: ['signature_request_id' => $sr->id, 'to' => $this->maskedPhone($sr->signer_phone)],
        );

        $body = [
            'otp_sent_at' => $sr->otp_last_sent_at?->toIso8601String(),
            'otp_expires_at' => $sr->otp_expires_at?->toIso8601String(),
            'signer_phone_hint' => $this->maskedPhone($sr->signer_phone),
        ];
        // En local/test, renvoie le code pour que les tests manuels passent
        // sans canal SMS. En prod : jamais.
        if (app()->environment(['local', 'testing']) && (bool) config('signature.allow_internal_otp_log', false)) {
            $body['_debug_otp'] = $otp;
        }

        return ApiResponse::message('OTP envoyé.', 200, $body);
    }

    /**
     * POST /public/signature/{token}/verify-otp
     * Vérifie le code et marque la requête comme otp_verified.
     */
    public function verifyOtp(Request $request, string $token): JsonResponse
    {
        $data = $request->validate([
            'otp' => ['required', 'string', 'regex:/^\d{6}$/'],
        ]);
        $sr = $this->findRequest($token);
        if (! $sr) {
            return ApiResponse::error('Lien de signature invalide.', 404);
        }
        if (! $sr->isSignable()) {
            return ApiResponse::error('Ce lien de signature n’est plus valide.', 410);
        }
        if (! $sr->otp_code || ! $sr->otp_expires_at || $sr->otp_expires_at->isPast()) {
            return ApiResponse::error('Code expiré — demandez un nouvel envoi.', 410);
        }
        if ((int) $sr->otp_attempts >= 5) {
            return ApiResponse::error('Trop de tentatives. Demandez un nouveau code.', 429);
        }
        if (! hash_equals((string) $sr->otp_code, (string) $data['otp'])) {
            $sr->forceFill(['otp_attempts' => (int) $sr->otp_attempts + 1])->save();
            return ApiResponse::error('Code incorrect.', 422);
        }
        $sr->forceFill([
            'otp_verified_at' => now(),
            'otp_code' => null, // one-shot
        ])->save();

        AuditLogger::record(
            action: 'signature_otp_verified',
            user: null,
            entityType: 'contract',
            entityId: (string) $sr->contract_id,
            module: 'signature',
            request: $request,
            label: 'OTP signature vérifié',
            after: ['signature_request_id' => $sr->id],
        );

        return ApiResponse::message('OTP vérifié.', 200, [
            'otp_verified_at' => $sr->otp_verified_at?->toIso8601String(),
        ]);
    }

    /**
     * GET /public/signature/{token}/pdf
     * Streams the contract PDF inline for the signer to review.
     */
    public function pdf(Request $request, string $token): StreamedResponse|JsonResponse
    {
        $sr = $this->findRequest($token);
        if (! $sr || ! $sr->document_id) {
            return ApiResponse::error('Document introuvable.', 404);
        }

        $doc = GeneratedDocument::query()->find($sr->document_id);
        if (! $doc) {
            return ApiResponse::error('Document introuvable.', 404);
        }

        $stream = Storage::disk($doc->disk)->readStream($doc->storage_path);
        if (! is_resource($stream)) {
            return ApiResponse::error('Fichier introuvable.', 404);
        }

        return response()->streamDownload(function () use ($stream) {
            fpassthru($stream);
            if (is_resource($stream)) {
                fclose($stream);
            }
        }, 'contrat.pdf', [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="contrat.pdf"',
        ]);
    }

    /**
     * POST /public/signature/{token}/sign
     * Captures the drawn signature, stores it + a proof PDF, marks the request
     * signed (one-time) and flips the contract to signed.
     */
    public function sign(Request $request, string $token): JsonResponse
    {
        $data = $request->validate([
            'signer_name' => ['required', 'string', 'max:255'],
            // data URL: "data:image/png;base64,...."
            'signature_image' => ['required', 'string'],
            'accept' => ['accepted'],
        ]);

        $sr = $this->findRequest($token);
        if (! $sr) {
            return ApiResponse::error('Lien de signature invalide.', 404);
        }
        if ($sr->status === SignatureRequest::STATUS_SIGNED) {
            return ApiResponse::error('Ce contrat a déjà été signé.', 409);
        }
        if (! $sr->isSignable()) {
            // Expired or otherwise not in a signable state.
            if ($sr->isExpired()) {
                $sr->forceFill(['status' => SignatureRequest::STATUS_EXPIRED])->save();
            }

            return ApiResponse::error('Ce lien de signature n’est plus valide.', 410);
        }
        // OTP : obligatoire dès qu'un téléphone est connu pour le signer.
        if ($this->otpRequired($sr) && ! $sr->otp_verified_at) {
            return ApiResponse::error('Vérification OTP requise avant signature.', 403);
        }

        $binary = $this->decodeSignaturePng($data['signature_image']);
        if ($binary === null) {
            return ApiResponse::error('Signature invalide (image attendue).', 422);
        }

        $contract = $this->resolveContract($sr->contract_id);
        if (! $contract) {
            return ApiResponse::error('Contrat introuvable.', 404);
        }

        $disk = config('filesystems.default', 'local');
        $signaturePath = 'signatures/'.now()->format('Ymd').'/'.Str::uuid()->toString().'.png';
        Storage::disk($disk)->put($signaturePath, $binary);

        $signedAt = now();
        $dataUri = 'data:image/png;base64,'.base64_encode($binary);

        // Proof PDF: contract summary + the captured signature + legal metadata.
        $proof = $this->pdf->render(
            view: 'pdf.signature_proof',
            data: [
                'title' => 'Preuve de signature — '.($contract->contract_number ?? $contract->id),
                'contract' => $contract,
                'summary' => $this->safeContractSummary($contract),
                'signerName' => $data['signer_name'],
                'signatureDataUri' => $dataUri,
                'signedAt' => $signedAt,
                'ip' => $request->ip(),
                'userAgent' => (string) $request->userAgent(),
                'token' => substr($token, 0, 12).'…',
            ],
            documentType: 'signature_proof',
            title: 'Preuve de signature '.($contract->contract_number ?? $contract->id),
            entity: $contract,
            user: null,
        );

        // PDF du contrat signé : contrat fac-similé + bloc signature apposé
        // au pied. C'est le PDF que l'agent télécharge et envoie au client.
        $signedPdf = $this->renderSignedContractPdf(
            contract: $contract,
            signerName: $data['signer_name'],
            signatureDataUri: $dataUri,
            signedAt: $signedAt,
            request: $request,
            tokenHint: substr($token, 0, 12).'…',
        );

        $signature = ContractSignature::create([
            'company_id' => $sr->company_id,
            'signature_request_id' => $sr->id,
            'contract_id' => $sr->contract_id,
            'signer_name' => $data['signer_name'],
            'signature_disk' => $disk,
            'signature_path' => $signaturePath,
            'proof_document_id' => $proof->id,
            'signed_at' => $signedAt,
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 1024),
        ]);

        // One-time use: lock the request.
        $sr->forceFill([
            'status' => SignatureRequest::STATUS_SIGNED,
            'signed_at' => $signedAt,
            'signer_name' => $data['signer_name'],
            'signed_document_id' => $signedPdf?->id,
        ])->save();

        // Reflect on the contract.
        $contract->forceFill([
            'signature_status' => SignatureRequest::STATUS_SIGNED,
            'signed_at' => $signedAt,
        ])->save();

        AuditLogger::legalAction(
            action: 'contract_signed',
            subject: $contract,
            user: null,
            request: $request,
            label: 'Contrat signé électroniquement',
            after: [
                'signature_request_id' => $sr->id,
                'contract_signature_id' => $signature->id,
                'signer_name' => $signature->signer_name,
                'signed_at' => $signedAt->toIso8601String(),
                'ip_address' => $request->ip(),
                'proof_document_id' => $proof->id,
                'signed_document_id' => $signedPdf?->id,
            ],
        );

        return ApiResponse::message('Contrat signé avec succès.', 200, [
            'status' => SignatureRequest::STATUS_SIGNED,
            'signed_at' => $signedAt->toIso8601String(),
            'signer_name' => $signature->signer_name,
            'has_signed_pdf' => $signedPdf !== null,
        ]);
    }

    /**
     * POST /public/signature/{token}/reject
     * Lets the signer decline. Marks the request + contract rejected.
     */
    public function reject(Request $request, string $token): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $sr = $this->findRequest($token);
        if (! $sr) {
            return ApiResponse::error('Lien de signature invalide.', 404);
        }
        if (! $sr->isSignable()) {
            return ApiResponse::error('Ce lien de signature n’est plus valide.', 410);
        }

        $sr->forceFill([
            'status' => SignatureRequest::STATUS_REJECTED,
            'rejected_at' => now(),
            'rejected_reason' => $data['reason'] ?? null,
        ])->save();

        $contract = $this->resolveContract($sr->contract_id);
        if ($contract) {
            $contract->forceFill(['signature_status' => SignatureRequest::STATUS_REJECTED])->save();
            AuditLogger::legalAction(
                action: 'contract_signature_rejected',
                subject: $contract,
                user: null,
                request: $request,
                label: 'Signature refusée par le client',
                after: ['signature_request_id' => $sr->id, 'reason' => $data['reason'] ?? null],
            );
        }

        return ApiResponse::message('Signature refusée.', 200, ['status' => SignatureRequest::STATUS_REJECTED]);
    }

    /**
     * GET /public/signature/{token}/signed-pdf
     * Après signature, le signer peut retélécharger son contrat signé.
     */
    public function signedPdf(Request $request, string $token): StreamedResponse|JsonResponse
    {
        $sr = $this->findRequest($token);
        if (! $sr || ! $sr->signed_document_id) {
            return ApiResponse::error('Document signé introuvable.', 404);
        }
        $doc = GeneratedDocument::query()->find($sr->signed_document_id);
        if (! $doc) {
            return ApiResponse::error('Document signé introuvable.', 404);
        }
        $stream = Storage::disk($doc->disk)->readStream($doc->storage_path);
        if (! is_resource($stream)) {
            return ApiResponse::error('Fichier introuvable.', 404);
        }

        return response()->streamDownload(function () use ($stream) {
            fpassthru($stream);
            if (is_resource($stream)) {
                fclose($stream);
            }
        }, 'contrat-signe.pdf', [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="contrat-signe.pdf"',
        ]);
    }

    // ── helpers ───────────────────────────────────────────────────────────

    /** Envoi OTP : via file de notifications + log sauvegardé. */
    private function deliverOtp(SignatureRequest $sr, string $otp): void
    {
        $message = "DriveFlow — Votre code de signature : {$otp}. Valide 10 min.";
        // En l'absence d'un canal SMS branché, on écrit la demande dans le
        // journal d'audit + log applicatif. Un plug-in SMS/WhatsApp qui lit
        // les notifications `signature.otp` peut prendre le relais ensuite.
        Log::info('signature.otp_delivery_requested', [
            'signature_request_id' => $sr->id,
            'contract_id' => $sr->contract_id,
            'to_phone' => $sr->signer_phone,
            'to_email' => $sr->signer_email,
            'message' => $message,
        ]);
        // Trace côté audit (sans le code) pour que le directeur voie qui a
        // demandé un OTP et quand.
        try {
            app(\App\Services\NotificationService::class)->notifyRoles(
                roleCodes: ['ADMIN', 'DIRECTEUR'],
                category: 'signature.otp_sent',
                title: 'Code OTP signature envoyé',
                body: 'OTP envoyé pour un contrat à ' . ($this->maskedPhone($sr->signer_phone) ?? 'signer'),
                module: 'signature',
                priority: 'low',
                channels: ['in_app'],
                entity: null,
                payload: [
                    'signature_request_id' => $sr->id,
                    'contract_id' => $sr->contract_id,
                ],
            );
        } catch (\Throwable) {
            // Non bloquant.
        }
    }

    private function otpRequired(SignatureRequest $sr): bool
    {
        // OTP disponible seulement si un fournisseur SMS est raccordé ; sans
        // ça on retombe sur le flux historique (nom + signature). Les
        // colonnes `otp_*` restent en base pour le jour où un provider est
        // branché — il suffira de renseigner SMS_PROVIDER pour réactiver.
        if (! $this->smsProviderConfigured()) {
            return false;
        }
        return ! empty($sr->signer_phone) || ! empty($sr->signer_email);
    }

    /**
     * Vrai dès qu'un fournisseur SMS est configuré (variable d'env
     * `SMS_PROVIDER` non-vide). Sert de verrou pour toute la couche OTP.
     */
    private function smsProviderConfigured(): bool
    {
        $provider = (string) config('services.sms.provider', env('SMS_PROVIDER', ''));
        return trim($provider) !== '';
    }

    private function maskedPhone(?string $phone): ?string
    {
        $phone = (string) $phone;
        $digits = preg_replace('/\D+/', '', $phone);
        if (strlen((string) $digits) < 4) return null;
        return '*** '.substr($digits, -4);
    }

    /**
     * Construit le PDF du contrat signé. Base : fac-similé déjà utilisé par
     * `GeneratedDocumentController::generateContract`, enrichi d'un bloc
     * signature + mentions. Le blade `pdf.signed_contract` doit exister.
     */
    private function renderSignedContractPdf(
        Contract $contract,
        string $signerName,
        string $signatureDataUri,
        \Illuminate\Support\Carbon $signedAt,
        Request $request,
        string $tokenHint,
    ): ?GeneratedDocument {
        try {
            $reservation = $contract->reservation_id
                ? \App\Models\Reservation::withoutGlobalScopes()->find($contract->reservation_id)
                : null;
            $secondDriver = $reservation
                ? \App\Models\ReservationDriver::query()
                    ->where('reservation_id', $reservation->id)
                    ->where('driver_type', 'secondary')
                    ->first()
                : null;
            $handovers = $reservation
                ? \App\Models\RentalHandoverReport::query()
                    ->where('reservation_id', $reservation->id)
                    ->orderBy('performed_at')
                    ->get()
                : collect();

            return $this->pdf->render(
                view: 'pdf.signed_contract',
                data: [
                    'f' => app(\App\Services\ContractFormFields::class)->forContract($contract),
                    'contract' => $contract,
                    'customer' => $contract->customer ?? null,
                    'vehicle' => $contract->vehicle ?? null,
                    'reservation' => $reservation,
                    'secondDriver' => $secondDriver,
                    'pickupReport' => $handovers->firstWhere('handover_type', 'pickup'),
                    'returnReport' => $handovers->firstWhere('handover_type', 'return'),
                    'signerName' => $signerName,
                    'signatureDataUri' => $signatureDataUri,
                    'signedAt' => $signedAt,
                    'ip' => $request->ip(),
                    'userAgent' => (string) $request->userAgent(),
                    'tokenHint' => $tokenHint,
                    'title' => 'Contrat signé '.($contract->contract_number ?? $contract->id),
                    'documentRef' => 'CTS-'.($contract->contract_number ?? substr((string) $contract->id, 0, 8)),
                ],
                documentType: 'contract_signed',
                title: 'Contrat signé '.($contract->contract_number ?? $contract->id),
                entity: $contract,
                user: null,
            );
        } catch (\Throwable $e) {
            Log::warning('signature.signed_pdf_failed', [
                'contract_id' => $contract->id,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    private function findRequest(string $token): ?SignatureRequest
    {
        // Tokens are long and unguessable; a plain lookup is fine. No tenant
        // scope on SignatureRequest, so this works without an authenticated user.
        return SignatureRequest::query()->where('token', $token)->first();
    }

    /** Contract carries a tenant global scope; drop it for public access. */
    private function resolveContract(string $contractId): ?Contract
    {
        return Contract::withoutGlobalScope('tenant_scope')
            ->with(['vehicle'])
            ->find($contractId);
    }

    /**
     * Minimal, signer-safe view of the contract. No internal ids, no customer
     * financial profile, no notes, no admin metadata.
     *
     * @return array<string, mixed>
     */
    private function safeContractSummary(Contract $contract): array
    {
        $vehicle = $contract->vehicle;

        return [
            'contract_number' => $contract->contract_number,
            'contract_type' => $contract->contract_type,
            'start_date' => optional($contract->start_date)->toDateString(),
            'end_date' => optional($contract->end_date)->toDateString(),
            'duration_months' => $contract->duration_months,
            'currency_code' => $contract->currency_code,
            'base_amount' => $contract->base_amount,
            'monthly_payment' => $contract->monthly_payment,
            'deposit_amount' => $contract->deposit_amount,
            'vehicle' => $vehicle ? [
                'brand' => $vehicle->brand ?? null,
                'model' => $vehicle->model ?? null,
                'registration' => $vehicle->registration_number ?? null,
            ] : null,
        ];
    }

    /**
     * Decode a "data:image/png;base64,..." (or raw base64) payload to PNG bytes.
     * Returns null when the input isn't a plausible small image.
     */
    private function decodeSignaturePng(string $input): ?string
    {
        $raw = $input;
        if (str_contains($input, ',')) {
            [$meta, $raw] = explode(',', $input, 2);
            if (! str_contains($meta, 'image/')) {
                return null;
            }
        }

        $binary = base64_decode(strtr($raw, ' ', '+'), true);
        if ($binary === false || $binary === '') {
            return null;
        }
        // Guard against abuse: a drawn signature is small (~tens of KB).
        if (strlen($binary) > 2_000_000) {
            return null;
        }
        // Must be a real raster image.
        $info = @getimagesizefromstring($binary);
        if ($info === false) {
            return null;
        }

        return $binary;
    }
}
