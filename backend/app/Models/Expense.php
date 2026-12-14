<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Expense extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'title', 'category', 'amount', 'spent_on', 'payment_method',
        'vehicle_id', 'work_order_id', 'employee_id', 'from_petty_cash', 'recorded_by', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'spent_on' => 'date:Y-m-d',
            'from_petty_cash' => 'boolean',
        ];
    }

    /**
     * مصروف مرآة لصرف عهدة على أمر شغل أو شراء مخزون: قيده الأصلي في مسار آخر، فلا يُعدّ مرتين في التقارير.
     *
     * @param  Builder<Expense>  $query
     * @param  list<string>  $sources
     * @return Builder<Expense>
     */
    public function scopeWithoutMirrorOf($query, array $sources)
    {
        return $query->whereNotExists(function ($sub) use ($sources) {
            $sub->selectRaw('1')
                ->from('petty_cash_movements')
                ->whereColumn('petty_cash_movements.expense_id', 'expenses.id')
                ->whereIn('petty_cash_movements.source_type', $sources);
        });
    }

    /** شراء مخزون من العهدة أصل (1400) — يُصرف عند الاستهلاك فقط. */
    public function scopeWithoutInventoryMirror($query)
    {
        return $this->scopeWithoutMirrorOf($query, ['inventory_batch']);
    }

    /** مرايا الصيانة والمخزون معاً (الصيانة محسوبة في parts_cost والمخزون عند الاستهلاك). */
    public function scopeWithoutPettyMirrors($query)
    {
        return $this->scopeWithoutMirrorOf($query, ['inventory_batch', 'work_order']);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function pettyCashMovements(): HasMany
    {
        return $this->hasMany(PettyCashMovement::class, 'expense_id');
    }
}
