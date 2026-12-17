<?php

namespace App\Services\Accounting;

use App\Models\Contract;
use App\Models\Payment;
use Carbon\CarbonImmutable;

/**
 * المستلم فعلاً من العملاء لكل عربية وشهر: حركات النقد الحقيقية فقط (`cashMovement`)
 * المرتبطة بعقود العربية — قبض − مردود. ما لم يُستلم لا يدخل هنا أبداً (يظهر «غير مستلم» بجانبه).
 * القراءة فقط — بلا كتابة قيود (ك٫١).
 */
class VehicleReceiptsService
{
    /**
     * @return array<int, array<string, int>> vehicleId => (Y-m => net received)
     */
    public function netByVehicleAndMonth(string $rangeStart, string $rangeEnd, ?int $vehicleId = null): array
    {
        $tz = config('app.timezone', 'Africa/Cairo');

        $contractVehicle = Contract::query()
            ->when($vehicleId !== null, fn ($q) => $q->where('vehicle_id', $vehicleId))
            ->pluck('vehicle_id', 'id');
        if ($contractVehicle->isEmpty()) {
            return [];
        }

        $net = [];
        $payments = Payment::query()
            ->cashMovement()
            ->where('link_type', 'contract')
            ->whereIn('direction', ['in', 'out'])
            ->whereIn('link_id', $contractVehicle->keys()->all())
            ->whereBetween('paid_at', [
                CarbonImmutable::parse($rangeStart, $tz)->startOfDay()->toDateTimeString(),
                CarbonImmutable::parse($rangeEnd, $tz)->endOfDay()->toDateTimeString(),
            ])
            ->get(['paid_at', 'amount', 'direction', 'link_id']);

        foreach ($payments as $payment) {
            $vid = (int) ($contractVehicle[(int) $payment->link_id] ?? 0);
            if ($vid < 1) {
                continue;
            }
            $ym = CarbonImmutable::parse($payment->paid_at, $tz)->format('Y-m');
            $signed = $payment->direction === 'out' ? -(int) $payment->amount : (int) $payment->amount;
            $net[$vid][$ym] = ($net[$vid][$ym] ?? 0) + $signed;
        }

        return $net;
    }

    /**
     * إجمالي المستلم صافياً لعربية واحدة عبر كل الزمن (لبطاقة ملف العربية).
     */
    public function lifetimeNetForVehicle(int $vehicleId): int
    {
        $ids = Contract::query()->where('vehicle_id', $vehicleId)->pluck('id');
        if ($ids->isEmpty()) {
            return 0;
        }
        $base = Payment::query()->cashMovement()->where('link_type', 'contract')->whereIn('link_id', $ids->all());

        return (int) (clone $base)->where('direction', 'in')->sum('amount')
            - (int) (clone $base)->where('direction', 'out')->sum('amount');
    }
}
