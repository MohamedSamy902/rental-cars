<?php

namespace App\Services\Operations;

use App\Models\Expense;
use App\Models\PettyCashAccount;
use App\Models\PettyCashMovement;
use App\Models\User;
use DomainException;

/**
 * تقسيم سجل العهدة إلى فترات حسب حركات التصفية + قفل الفترات المقفولة.
 */
class PettyCashPeriodService
{
    /**
     * @param  list<array<string, mixed>>  $ledgerNewestFirst
     * @return list<array<string, mixed>> current period first
     */
    public function buildPeriods(array $ledgerNewestFirst): array
    {
        $chrono = array_reverse(array_values($ledgerNewestFirst));
        $buckets = [];
        $current = [
            'items' => [],
        ];

        foreach ($chrono as $row) {
            $cat = (string) ($row['category'] ?? '');
            $type = (string) ($row['type'] ?? '');
            if ($cat === 'clearance' || $type === 'clearance') {
                $buckets[] = $this->finalizeBucket($current, $row, locked: true);
                $current = ['items' => []];

                continue;
            }
            $current['items'][] = $row;
        }

        $buckets[] = $this->finalizeBucket($current, null, locked: false);

        // الأحدث (الفترة المفتوحة) أولاً
        return array_values(array_reverse($buckets));
    }

    /**
     * @param  array{items: list<array<string, mixed>>}  $bucket
     * @param  array<string, mixed>|null  $clearanceRow
     * @return array<string, mixed>
     */
    private function finalizeBucket(array $bucket, ?array $clearanceRow, bool $locked): array
    {
        $items = $bucket['items'];
        $spendItems = [];
        $topup = 0;
        $spent = 0;
        $returned = 0;
        $opening = 0;

        foreach ($items as $row) {
            $cat = (string) ($row['category'] ?? '');
            $amount = abs((int) ($row['amount'] ?? 0));
            $hasMovement = array_key_exists('movement_id', $row) && $row['movement_id'] !== null;

            if ($cat === 'opening') {
                if (empty($row['is_computed'])) {
                    $opening += (int) ($row['signed_amount'] ?? 0);
                }

                continue;
            }

            if (! $hasMovement && $cat !== 'clearance') {
                continue;
            }

            if ($cat === 'topup') {
                $topup += $amount;
            } elseif ($cat === 'reversal') {
                $spent = max(0, $spent - $amount);
            } elseif ($cat === 'settlement') {
                $returned += $amount;
            } else {
                $spent += $amount;
                $spendItems[] = $row;
            }
        }

        // بنود الصرف للعرض: كل حركات out ذات صلة + مصروفات، الأحدث فوق
        $displayItems = array_values(array_filter($items, function (array $row) {
            $cat = (string) ($row['category'] ?? '');

            return ! in_array($cat, ['clearance'], true);
        }));
        usort($displayItems, static function (array $a, array $b): int {
            $cmp = strcmp((string) ($b['occurred_on'] ?? ''), (string) ($a['occurred_on'] ?? ''));
            if ($cmp !== 0) {
                return $cmp;
            }

            return ((int) ($b['movement_id'] ?? 0)) <=> ((int) ($a['movement_id'] ?? 0));
        });

        $clearedOn = $clearanceRow
            ? (string) ($clearanceRow['occurred_on'] ?? '')
            : null;

        $startOn = null;
        foreach ($items as $row) {
            $day = (string) ($row['occurred_on'] ?? '');
            if ($day !== '') {
                $startOn = $startOn === null || $day < $startOn ? $day : $startOn;
            }
        }

        return [
            'id' => $locked
                ? 'closed:'.($clearedOn ?: 'unknown').':'.(string) ($clearanceRow['movement_id'] ?? $clearanceRow['id'] ?? '')
                : 'open',
            'status' => $locked ? 'locked' : 'open',
            'locked' => $locked,
            'cleared_on' => $clearedOn,
            'started_on' => $startOn,
            'label' => $locked
                ? ('قبل تصفية '.($clearedOn ?: '—'))
                : 'بعد آخر تصفية',
            'total_topup' => $topup,
            'total_spent' => $spent,
            'total_returned' => $returned,
            'opening_balance' => $opening,
            'items_count' => count($displayItems),
            'spend_count' => count($spendItems),
            'spend_total' => $spent,
            'items' => $displayItems,
            'clearance' => $clearanceRow,
        ];
    }

    public function lastClearance(PettyCashAccount $account): ?PettyCashMovement
    {
        return PettyCashMovement::query()
            ->where('petty_cash_account_id', $account->id)
            ->where('type', 'clearance')
            ->orderByDesc('moved_on')
            ->orderByDesc('id')
            ->first();
    }

    public function isExpenseInLockedPeriod(Expense $expense): bool
    {
        if (! $expense->from_petty_cash || ! $expense->employee_id) {
            return false;
        }

        $account = PettyCashAccount::query()->where('employee_id', $expense->employee_id)->first();
        if (! $account) {
            return false;
        }

        $movement = PettyCashMovement::query()
            ->where('expense_id', $expense->id)
            ->where('type', 'spend')
            ->orderBy('id')
            ->first();

        $clearances = PettyCashMovement::query()
            ->where('petty_cash_account_id', $account->id)
            ->where('type', 'clearance')
            ->orderBy('moved_on')
            ->orderBy('id')
            ->get(['id', 'moved_on']);

        if ($clearances->isEmpty()) {
            return false;
        }

        if ($movement) {
            $mDay = $movement->moved_on?->toDateString() ?? '';
            $mId = (int) $movement->id;
            foreach ($clearances as $c) {
                $cDay = $c->moved_on?->toDateString() ?? '';
                if ($cDay > $mDay || ($cDay === $mDay && (int) $c->id > $mId)) {
                    return true;
                }
            }

            return false;
        }

        $spentOn = $expense->spent_on?->toDateString();
        if (! $spentOn) {
            return false;
        }

        foreach ($clearances as $c) {
            $cDay = $c->moved_on?->toDateString() ?? '';
            if ($cDay >= $spentOn) {
                return true;
            }
        }

        return false;
    }

    public function assertExpenseEditable(Expense $expense, ?User $actor, bool $canOverrideLocked): void
    {
        if (! $this->isExpenseInLockedPeriod($expense)) {
            return;
        }

        if ($canOverrideLocked) {
            return;
        }

        throw new DomainException(
            'هذا المصروف داخل فترة تصفية مقفولة. التعديل يحتاج صلاحية «تعديل فترة مقفولة».'
        );
    }

    /**
     * ملخص مراجعة حساب موظف.
     *
     * @return array<string, mixed>
     */
    public function employeeCustodyReview(PettyCashAccount $account, array $dossier, ?int $claimedSpent = null): array
    {
        $periods = $this->buildPeriods($dossier['ledger'] ?? []);
        $current = $periods[0] ?? null;
        $prior = array_values(array_filter($periods, fn ($p) => ($p['status'] ?? '') === 'locked'));

        $currentSpent = (int) ($current['spend_total'] ?? 0);
        $priorSpent = (int) array_sum(array_map(fn ($p) => (int) ($p['spend_total'] ?? 0), $prior));
        $summary = $dossier['summary'] ?? [];

        $claimed = $claimedSpent !== null ? max(0, $claimedSpent) : null;
        $delta = $claimed !== null ? ($currentSpent - $claimed) : null;

        return [
            'employee_name' => $summary['employee_name'] ?? $account->employee?->name,
            'account_id' => $account->id,
            'current_balance' => (int) ($summary['current_balance'] ?? $summary['balance'] ?? $account->balance),
            'last_cleared_on' => $summary['last_cleared_on'] ?? null,
            'current_period' => $current,
            'prior_periods' => $prior,
            'spent_since_last_clearance' => $currentSpent,
            'spent_before_last_clearance' => $priorSpent,
            'claimed_spent' => $claimed,
            'claimed_delta' => $delta,
            'claimed_delta_label' => $delta === null
                ? null
                : ($delta === 0
                    ? 'متطابق'
                    : ($delta > 0
                        ? 'المسجّل أعلى من المُدعى بـ '.$delta
                        : 'المُدعى أعلى من المسجّل بـ '.abs($delta))),
        ];
    }
}
