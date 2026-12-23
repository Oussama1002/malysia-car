<?php

namespace App\Models;

use App\Support\TenantScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Payment extends Model
{
    use HasUuids, SoftDeletes, TenantScope;

    protected $table = 'payments';

    /**
     * Flux financiers d'un sinistre (AccidentFinanceService). Aucun ne règle
     * la location : ils ne comptent ni dans « Payé location » ni dans le
     * solde client, comme la caution.
     */
    public const SINISTRE_TYPES = ['deductible_withholding', 'insurer_reimbursement', 'third_party_recovery'];

    /** Types exclus des totaux « loyer payé » : la caution + les flux sinistre. */
    public const NON_RENT_TYPES = ['caution', ...self::SINISTRE_TYPES];

    protected $fillable = [
        'id',
        'company_id',
        'branch_id',
        'payment_number',
        'customer_id',
        'contract_id',
        'reservation_id',
        'invoice_id',
        'payment_method',
        'payment_type',
        'payment_direction',
        'amount',
        'currency_code',
        'amount_allocated',
        'amount_unallocated',
        'status',
        'payment_date',
        'bank_account_id',
        'external_reference',
        'check_number',
        'check_date',
        'check_bank',
        'cheque_status',
        'cheque_cashed_at',
        'cheque_bounce_reason',
        'notes',
        'received_by_user_id',
        'accident_id',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'amount_allocated' => 'decimal:2',
        'amount_unallocated' => 'decimal:2',
        'payment_date' => 'date',
        'check_date' => 'date',
        'cheque_cashed_at' => 'datetime',
    ];

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    /** @return BelongsTo<BankAccount, $this> */
    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }

    /** @return HasMany<PaymentAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class, 'payment_id');
    }

    /** @return BelongsTo<Contract, $this> */
    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class, 'contract_id');
    }

    /** @return BelongsTo<Reservation, $this> */
    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class, 'reservation_id');
    }

    public function recalculateAllocation(): void
    {
        $total = (float) $this->allocations()->sum('amount_allocated');
        $this->amount_allocated = $total;
        $this->amount_unallocated = max(0, (float) $this->amount - $total);
        $this->status = $total <= 0
            ? 'received'
            : ($total >= (float) $this->amount ? 'allocated' : 'received');
        $this->save();
    }
}
