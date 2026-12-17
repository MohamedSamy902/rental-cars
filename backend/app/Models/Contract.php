<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Contract extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'number', 'customer_id', 'vehicle_id', 'guarantor_customer_id', 'status',
        'starts_at', 'scheduled_starts_at', 'planned_ends_at', 'actual_ends_at', 'approved_days', 'booked_days',
        'rental_day_basis', 'late_fee_amount', 'min_days',
        'frozen_daily_rate', 'rent_basis', 'frozen_half_monthly_rate', 'frozen_monthly_rate',
        'frozen_daily_km_allowance', 'frozen_excess_km_rate',
        'prepaid_excess_km', 'prepaid_excess_km_amount',
        'frozen_agreed_deposit', 'frozen_deposit_currency', 'frozen_operating_insurance_fee',
        'include_vehicle_value_obligation', 'frozen_vehicle_value_text', 'frozen_min_days',
        'tagged_late_days', 'odometer_out', 'odometer_in', 'allowed_km', 'excess_km',
        'excess_km_amount', 'period_rent', 'discount', 'damage_fee', 'other_fees',
        'other_fees_description', 'has_delivery_service', 'delivery_service_fee',
        'delivery_service_notes', 'final_total', 'extended_from_contract_id',
        'extension_history', 'swapped_from_contract_id', 'swap_reason', 'sales_user_id',
        'cancel_reason', 'notes', 'balance_due_on', 'accessories_json', 'branch_id', 'total_locked_at',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'scheduled_starts_at' => 'datetime',
            'planned_ends_at' => 'datetime',
            'actual_ends_at' => 'datetime',
            'total_locked_at' => 'datetime',
            'balance_due_on' => 'date',
            'customer_id' => 'integer',
            'vehicle_id' => 'integer',
            'guarantor_customer_id' => 'integer',
            'sales_user_id' => 'integer',
            'extended_from_contract_id' => 'integer',
            'approved_days' => 'integer',
            'booked_days' => 'integer',
            'late_fee_amount' => 'integer',
            'has_delivery_service' => 'boolean',
            'include_vehicle_value_obligation' => 'boolean',
            'delivery_service_fee' => 'integer',
            'accessories_json' => 'array',
            'extension_history' => 'array',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function salesUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sales_user_id');
    }

    public function deposit(): HasOne
    {
        return $this->hasOne(Deposit::class);
    }

    public function inspections(): HasMany
    {
        return $this->hasMany(Inspection::class);
    }

    public function vehicleSwaps(): HasMany
    {
        return $this->hasMany(ContractVehicleSwap::class);
    }

    public function violations(): HasMany
    {
        return $this->hasMany(Violation::class);
    }
}
