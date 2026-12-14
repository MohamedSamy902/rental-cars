<?php

namespace App\Console\Commands;

use App\Models\JournalEntry;
use App\Models\OwnerPayout;
use App\Models\PayrollPayout;
use App\Models\VehicleOwner;
use App\Services\Accounting\AccountingService;
use App\Services\Accounting\MonthSettlement;
use App\Services\Accounting\PaymentMethodNormalizer;
use App\Services\Fleet\VehicleOwnerService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Additive historic fix (ك٫١): re-attribute owner/payroll payouts to settlement months.
 * Owner rows are soft-voided then re-posted through the live splitter (FIFO prior months → current).
 * Payroll rows keep their line link; for_month becomes the run month and journals are re-dated.
 */
class RemediatePayrollOwnerMonthAttributionCommand extends Command
{
    protected $signature = 'accounting:remediate-month-settlement
                            {--owner= : Limit to one owner id}
                            {--payroll : Also re-attribute payroll payouts to their run month}
                            {--apply : Persist changes (default dry-run)}
                            {--force : Required with --apply on production}';

    protected $description = 'إعادة نسب صرف الملاك/الرواتب لشهور التصفية (قيود تزايدية · ك٫١)';

    public function handle(VehicleOwnerService $owners): int
    {
        $apply = (bool) $this->option('apply');
        if ($apply && app()->environment('production') && ! $this->option('force')) {
            $this->error('على الإنتاج استخدم --apply --force بعد المراجعة.');

            return self::FAILURE;
        }

        $ownerFilter = $this->option('owner') ? (int) $this->option('owner') : null;
        $doPayroll = (bool) $this->option('payroll');

        $ownerStats = $this->remediateOwners($owners, $ownerFilter, $apply);
        $payrollStats = $doPayroll ? $this->remediatePayroll($apply) : ['touched' => 0, 'journals' => 0];

        $this->table(
            ['scope', 'touched', 'journals', 'mode'],
            [
                ['owners', $ownerStats['touched'], $ownerStats['journals'], $apply ? 'apply' : 'dry-run'],
                ['payroll', $payrollStats['touched'], $payrollStats['journals'], $doPayroll ? ($apply ? 'apply' : 'dry-run') : 'skipped'],
            ],
        );

        return self::SUCCESS;
    }

    /**
     * @return array{touched: int, journals: int}
     */
    private function remediateOwners(VehicleOwnerService $owners, ?int $ownerFilter, bool $apply): array
    {
        $touched = 0;
        $journals = 0;
        $query = VehicleOwner::query()->orderBy('id');
        if ($ownerFilter) {
            $query->whereKey($ownerFilter);
        }

        foreach ($query->cursor() as $owner) {
            $payouts = OwnerPayout::query()
                ->where('owner_id', $owner->id)
                ->orderBy('id')
                ->get();
            if ($payouts->isEmpty()) {
                continue;
            }

            $needs = $payouts->contains(function (OwnerPayout $p) {
                return $p->kind === 'legacy' || $p->for_month === null
                    || ($p->kind !== 'settlement' && $p->kind !== 'draw');
            });
            if (! $needs) {
                // Rows already look like settlement/draw — re-run when FIFO would differ.
                $openBefore = $owners->openDuesByMonth($owner);
                if ($openBefore === [] || ! $this->ownerAttributionIncoherent($payouts, $owners->earnedByMonth($owner))) {
                    continue;
                }
            }

            $touched += $payouts->count();
            $this->line("مالك #{$owner->id} {$owner->full_name}: {$payouts->count()} صرف");

            if (! $apply) {
                continue;
            }

            DB::transaction(function () use ($owners, $owner, $payouts, &$journals) {
                $snapshots = $payouts->map(fn (OwnerPayout $p) => [
                    'amount' => (int) $p->amount,
                    'payment_method' => (string) $p->payment_method,
                    'vehicle_id' => $p->vehicle_id ? (int) $p->vehicle_id : null,
                    'notes' => $p->notes,
                ])->all();

                foreach ($payouts as $payout) {
                    $owners->voidPayout($owner, $payout, null);
                    $journals++;
                }

                foreach ($snapshots as $snap) {
                    $created = $owners->payout($owner, [
                        'amount' => $snap['amount'],
                        'payment_method' => in_array(
                            app(PaymentMethodNormalizer::class)->canonical((string) $snap['payment_method']),
                            ['cash', 'transfer', 'card', 'wallet'],
                            true,
                        ) ? $snap['payment_method'] : 'cash',
                        'vehicle_id' => $snap['vehicle_id'],
                        'notes' => 'تسوية نسب شهر · '.($snap['notes'] ?? ''),
                    ], null);
                    $journals += count($created);
                }
            });
        }

        return ['touched' => $touched, 'journals' => $journals];
    }

    /**
     * True when current for_month chunks would differ from FIFO allocate() on earned completed months.
     *
     * @param  Collection<int, OwnerPayout>  $payouts
     * @param  array<string, int>  $earnedByMonth
     */
    private function ownerAttributionIncoherent($payouts, array $earnedByMonth): bool
    {
        $currentYm = MonthSettlement::currentYearMonth();
        $paidByMonth = [];
        $totalPaid = 0;
        foreach ($payouts as $payout) {
            $ym = $payout->for_month
                ?: ($payout->paid_on ? $payout->paid_on->format('Y-m') : null);
            if ($ym === null) {
                return true;
            }
            $amt = (int) $payout->amount;
            $paidByMonth[$ym] = ($paidByMonth[$ym] ?? 0) + $amt;
            $totalPaid += $amt;
        }

        $openIfUnpaid = [];
        foreach ($earnedByMonth as $ym => $due) {
            if ($ym >= $currentYm) {
                continue;
            }
            if ((int) $due > 0) {
                $openIfUnpaid[$ym] = (int) $due;
            }
        }

        $expected = MonthSettlement::allocate($totalPaid, $openIfUnpaid, $currentYm);
        $expectedByMonth = [];
        foreach ($expected as $chunk) {
            $expectedByMonth[$chunk['for_month']] = ($expectedByMonth[$chunk['for_month']] ?? 0) + $chunk['amount'];
        }

        $keys = array_unique(array_merge(array_keys($paidByMonth), array_keys($expectedByMonth)));
        foreach ($keys as $ym) {
            if ((int) ($paidByMonth[$ym] ?? 0) !== (int) ($expectedByMonth[$ym] ?? 0)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{touched: int, journals: int}
     */
    private function remediatePayroll(bool $apply): array
    {
        $touched = 0;
        $journals = 0;
        $tz = config('app.timezone', 'Africa/Cairo');

        $payouts = PayrollPayout::query()->with('line.run')->orderBy('id')->get();
        foreach ($payouts as $payout) {
            $run = $payout->line?->run;
            if (! $run) {
                continue;
            }
            $runYm = sprintf('%04d-%02d', (int) $run->year, (int) $run->month);
            $targetDate = MonthSettlement::monthEndDate($runYm, $tz);
            if ($payout->for_month === $runYm && (string) $payout->paid_on?->toDateString() === $targetDate && $payout->kind === 'settlement') {
                continue;
            }
            $touched++;
            if (! $apply) {
                continue;
            }

            DB::transaction(function () use ($payout, $runYm, $targetDate, &$journals) {
                $entry = JournalEntry::query()->where('source', 'payroll_payout:'.$payout->id)->first();
                if ($entry) {
                    $entry->softDeleteReleasingSource();
                    $journals++;
                }
                $payout->fill([
                    'paid_on' => $targetDate,
                    'for_month' => $runYm,
                    'kind' => 'settlement',
                    'notes' => MonthSettlement::settlementLabel($runYm)
                        .($payout->notes ? ' · '.$payout->notes : ''),
                ])->save();
                app(AccountingService::class)->postPayrollPayout($payout->fresh(), null);
                $journals++;
            });
        }

        return ['touched' => $touched, 'journals' => $journals];
    }
}
