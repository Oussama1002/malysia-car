<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Journal des transitions d'état d'un sinistre.
 *
 * Écrit par AccidentService::transition — jamais directement.
 */
class AccidentHistory extends Model
{
    use HasUuids;

    protected $table = 'accident_history';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'accident_id',
        'from_status',
        'to_status',
        'at',
        'actor_id',
        'note',
    ];

    protected $casts = [
        'at' => 'datetime',
    ];

    public function accident(): BelongsTo
    {
        return $this->belongsTo(VehicleAccident::class, 'accident_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
