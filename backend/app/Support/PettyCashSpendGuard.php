<?php

namespace App\Support;

use App\Models\User;
use DomainException;

/**
 * صرف العهدة: غير السوبر أدمن يصرف على عهدة حسابه فقط.
 * السوبر أدمن وحده يختار/يخصم عهدة أي موظف ويرى دليل/قوائم كل الموظفين.
 */
final class PettyCashSpendGuard
{
    public static function isSuperAdmin(?User $actor): bool
    {
        if (! $actor) {
            return false;
        }
        $actor->loadMissing('role');

        return $actor->role?->name === 'super_admin';
    }

    /** دليل الموظفين الكامل (lookup / فلتر «كل الموظفين») — سوبر أدمن فقط. */
    public static function canBrowseEmployeeDirectory(?User $actor): bool
    {
        return self::isSuperAdmin($actor);
    }

    /**
     * يحدد موظف العهدة المسموح صرفه للحساب الحالي.
     * غير السوبر أدمن: دائماً employee_id المرتبط بحسابه.
     */
    public static function resolveEmployeeId(User $actor, ?int $requestedEmployeeId): int
    {
        $actor->loadMissing('role');
        $own = (int) ($actor->employee_id ?? 0);

        if (! self::isSuperAdmin($actor)) {
            if ($own < 1) {
                throw new DomainException('حسابك غير مرتبط بموظف — الصرف من العهدة يتم على عهدتك فقط.');
            }

            return $own;
        }

        $requested = (int) ($requestedEmployeeId ?? 0);
        if ($requested < 1) {
            if ($own > 0) {
                return $own;
            }
            throw new DomainException('اختر موظف العهدة قبل الصرف.');
        }

        return $requested;
    }

    public static function assertMayCharge(?User $actor, int $custodyEmployeeId): void
    {
        if ($custodyEmployeeId < 1) {
            throw new DomainException('موظف العهدة مطلوب عند الصرف من العهدة.');
        }

        if (! $actor) {
            throw new DomainException('تعذّر التحقق من صلاحية الصرف من العهدة.');
        }

        if (self::isSuperAdmin($actor)) {
            return;
        }

        $own = (int) ($actor->employee_id ?? 0);
        if ($own < 1) {
            throw new DomainException('حسابك غير مرتبط بموظف — الصرف من العهدة يتم على عهدتك فقط.');
        }

        if ($own !== $custodyEmployeeId) {
            throw new DomainException('لا يجوز صرف عهدة موظف آخر — السوبر أدمن فقط يختار موظف العهدة.');
        }
    }

    public static function assertMayChargeByUserId(?int $userId, int $custodyEmployeeId): void
    {
        $actor = $userId ? User::query()->find($userId) : null;
        self::assertMayCharge($actor, $custodyEmployeeId);
    }
}
