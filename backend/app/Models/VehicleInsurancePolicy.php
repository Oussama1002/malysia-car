<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class VehicleInsurancePolicy extends Model
{
    use HasUuids, SoftDeletes;

    protected $fillable = [
        'vehicle_id',
        'insurer_name',
        'policy_number',
        'coverage_type',
        'start_date',
        'end_date',
        'premium_amount',
        'status',
        'document_file_id',
        'contractual_deductible_mad',
        'coverages',
        'broker_name',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'premium_amount' => 'decimal:2',
        'contractual_deductible_mad' => 'decimal:2',
        'coverages' => 'array',
    ];

    /** Police active à une date donnée (snapshot pour un sinistre). */
    public function scopeActiveOn($query, \DateTimeInterface $date)
    {
        return $query
            ->whereDate('start_date', '<=', $date)
            ->whereDate('end_date', '>=', $date)
            ->where('status', '!=', 'cancelled')
            ->orderByDesc('end_date');
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id');
    }
}
