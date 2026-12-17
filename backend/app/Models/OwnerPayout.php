<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class OwnerPayout extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'owner_id', 'vehicle_id', 'amount', 'paid_on', 'for_month', 'kind',
        'payment_method', 'notes', 'journal_entry_id', 'recorded_by', 'actual_paid_on',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'paid_on' => 'date:Y-m-d',
            'actual_paid_on' => 'date:Y-m-d',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(VehicleOwner::class, 'owner_id');
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
