<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\InsuranceClaim;

class VehicleAccident extends Model
{
    protected $fillable = [
        'vehicle_id',
        'driver_user_id',
        'contract_id',
        'accident_date',
        'location',
        'description',
        'severity',
        'responsible_party',
        'police_report_number',
        'insurance_claim_number',
        'estimated_damage_cost',
        'final_cost',
        'status',
        'created_by',
        // Tiers responsable
        'third_party_name',
        'third_party_cin',
        'third_party_insurer',
        'third_party_policy_number',
        'third_party_license_plate',
        // Jalons assureur
        'declared_to_insurer_at',
        'expert_appointed_at',
        'expert_report_received_at',
        'insurer_decision',
        // Finance
        'deductible_withheld_mad',
        'reimbursement_received_mad',
        // Géoloc
        'location_lat',
        'location_lng',
        // Snapshot police
        'insurance_policy_id',
        'contractual_deductible_mad',
    ];

    protected $casts = [
        'accident_date'              => 'date',
        'estimated_damage_cost'      => 'decimal:2',
        'final_cost'                 => 'decimal:2',
        'declared_to_insurer_at'     => 'datetime',
        'expert_appointed_at'        => 'datetime',
        'expert_report_received_at'  => 'datetime',
        'deductible_withheld_mad'    => 'decimal:2',
        'reimbursement_received_mad' => 'decimal:2',
        'contractual_deductible_mad' => 'decimal:2',
        'location_lat'               => 'decimal:6',
        'location_lng'               => 'decimal:6',
    ];

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id');
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_user_id');
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class, 'contract_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(AccidentDocument::class, 'accident_id');
    }

    public function repairs(): HasMany
    {
        return $this->hasMany(VehicleRepair::class, 'linked_accident_id');
    }

    public function insuranceClaims(): HasMany
    {
        return $this->hasMany(InsuranceClaim::class, 'accident_id');
    }

    public function history(): HasMany
    {
        return $this->hasMany(AccidentHistory::class, 'accident_id')->orderBy('at');
    }

    public function insurancePolicy(): BelongsTo
    {
        return $this->belongsTo(VehicleInsurancePolicy::class, 'insurance_policy_id');
    }
}
