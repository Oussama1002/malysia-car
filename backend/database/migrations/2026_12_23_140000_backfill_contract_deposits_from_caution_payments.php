<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Between 2026-10-08 (5bcda4b) and the restoration of PaymentController::
 * recordFranchise, a Franchise d'assurance recorded as a payment
 * (payment_type = 'caution') no longer created its held contract_deposits
 * row. The handover-pickup gate reads contract_deposits, so re-create the
 * missing rows. Idempotent: a payment already mirrored (source_payment_id)
 * is skipped.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('contract_deposits') || ! Schema::hasTable('payments')
            || ! Schema::hasColumn('payments', 'payment_type')
            || ! Schema::hasColumn('contract_deposits', 'source_payment_id')) {
            return;
        }

        DB::table('payments')
            ->where('payment_type', 'caution')
            ->whereNotIn('status', ['reversed', 'cancelled', 'void'])
            ->when(Schema::hasColumn('payments', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('contract_deposits')
                    ->whereColumn('contract_deposits.source_payment_id', 'payments.id');
            })
            ->orderBy('id')
            ->chunkById(200, function ($payments) {
                $rows = [];
                foreach ($payments as $p) {
                    $contractId = $p->contract_id ?? null;
                    if (! $contractId && ! empty($p->reservation_id)) {
                        $contractId = DB::table('contracts')
                            ->where('reservation_id', $p->reservation_id)
                            ->whereNotIn('status', ['cancelled', 'rejected', 'expired'])
                            ->orderByDesc('created_at')
                            ->value('id');
                    }
                    $reservationId = $p->reservation_id ?? null;
                    if (! $reservationId && $contractId) {
                        $reservationId = DB::table('contracts')->where('id', $contractId)->value('reservation_id');
                    }
                    $isCheque = in_array($p->payment_method, ['check', 'cheque'], true);

                    $rows[] = [
                        'id' => (string) Str::uuid(),
                        'company_id' => $p->company_id ?? null,
                        'branch_id' => $p->branch_id ?? null,
                        'contract_id' => $contractId,
                        'reservation_id' => $reservationId,
                        'customer_id' => $p->customer_id ?? null,
                        'amount' => $p->amount ?? 0,
                        'method' => match ($p->payment_method) {
                            'check', 'cheque' => 'cheque',
                            'cash' => 'cash',
                            'bank_transfer' => 'bank_transfer',
                            'card' => 'card',
                            default => 'other',
                        },
                        'check_number' => $isCheque ? ($p->check_number ?? null) : null,
                        'check_bank' => $isCheque ? ($p->check_bank ?? null) : null,
                        'check_date' => $isCheque ? ($p->check_date ?? null) : null,
                        'status' => 'held',
                        'notes' => 'Reprise du paiement '.($p->payment_number ?? $p->id).' (type caution).',
                        'collected_by' => $p->received_by_user_id ?? null,
                        'collected_at' => $p->payment_date ?? $p->created_at ?? now(),
                        'source_payment_id' => $p->id,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }
                if ($rows !== []) {
                    DB::table('contract_deposits')->insert($rows);
                }
            });
    }

    public function down(): void
    {
        // Data backfill: the rows are legitimate deposits, nothing to undo.
    }
};
