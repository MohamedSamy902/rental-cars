<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Payment extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'amount', 'paid_at', 'method', 'direction', 'reference', 'link_type', 'link_id', 'user_id', 'notes',
    ];

    protected function casts(): array
    {
        return ['paid_at' => 'datetime'];
    }

    /**
     * حركة نقد حقيقية فقط — بلا مذكرات تأمين/رصيد دائن (خارج الإيرادات والحسابات النقدية).
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Payment>  $query
     * @return \Illuminate\Database\Eloquent\Builder<Payment>
     */
    public function scopeCashMovement($query)
    {
        return $query
            ->where('link_type', '!=', 'deposit')
            ->whereNotIn('method', ['deposit', 'credit', 'تأمين', 'رصيد', 'رصيد دائن']);
    }
}
