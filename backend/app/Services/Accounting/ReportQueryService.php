<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\Customer;
use App\Models\JournalLine;
use App\Models\Payment;
use App\Models\PettyCashAccount;
use App\Services\Contracts\ContractLedgerMath;
use App\Services\Customers\CustomerCreditService;
use App\Services\Operations\PettyCashService;
use Carbon\Carbon;

class ReportQueryService
{
    public function __construct(
        private readonly AccountingService $accounting,
        private readonly CustomerCreditService $credit,
        private readonly PaymentMethodNormalizer $methods,
        private readonly ContractLedgerMath $ledgerMath,
        private readonly PettyCashService $pettyCash,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function trialBalance(?Carbon $from = null, ?Carbon $to = null): array
    {
        $this->accounting->ensureChartOfAccounts();
        // قراءة فقط — إثبات الإيجار يُكتب عند التسليم/الإقفال + Cron accounting:sync-rent-recognition (ك٫١).

        $from = $from?->copy()->startOfDay();
        $to = $to?->copy()->endOfDay();

        $sums = JournalLine::query()
            ->selectRaw('account_id, SUM(debit) as debit_sum, SUM(credit) as credit_sum')
            ->when($from || $to, function ($q) use ($from, $to) {
                $q->whereHas('entry', function ($eq) use ($from, $to) {
                    if ($from) {
                        $eq->where('entry_date', '>=', $from);
                    }
                    if ($to) {
                        $eq->where('entry_date', '<=', $to);
                    }
                });
            })
            ->groupBy('account_id')
            ->get()
            ->keyBy('account_id');

        return Account::query()->orderBy('code')->get()->map(function (Account $account) use ($sums) {
            $row = $sums->get($account->id);
            $debit = (int) ($row->debit_sum ?? 0);
            $credit = (int) ($row->credit_sum ?? 0);

            return [
                'code' => $account->code,
                'name' => $account->name,
                'type' => $account->type,
                'debit' => $debit,
                'credit' => $credit,
                'balance' => $debit - $credit,
            ];
        })->all();
    }

    /**
     * Owner-rent accrual (5200) is a liability recognition, not cash spent.
     * Headline مصروفات / صافي exclude it; it is returned separately for transparency.
     *
     * @return array{
     *   from:string|null,
     *   to:string|null,
     *   income:list<array<string,mixed>>,
     *   expenses:list<array<string,mixed>>,
     *   owner_accruals:list<array<string,mixed>>,
     *   income_total:int,
     *   receivables_outstanding:int,
     *   expense_total:int,
     *   owner_accrual_total:int,
     *   net:int,
     *   net_with_owner_accrual:int
     * }
     */
    public function incomeStatement(?Carbon $from = null, ?Carbon $to = null): array
    {
        $rows = $this->trialBalance($from, $to);
        $income = [];
        $expenses = [];
        $incomeTotal = 0;
        $expenseTotal = 0;
        foreach ($rows as $row) {
            if ($row['type'] === 'income') {
                $amount = (int) $row['credit'] - (int) $row['debit'];
                if ($amount === 0) {
                    continue;
                }
                $income[] = [...$row, 'amount' => $amount];
                $incomeTotal += $amount;
            }
            if ($row['type'] === 'expense') {
                $amount = (int) $row['debit'] - (int) $row['credit'];
                // 5200 التشغيلي = صرف نقدي للملاك فقط؛ قيود owner_accrual القديمة تُستبعد من الصافي.
                if (($row['code'] ?? '') === '5200') {
                    $accrualNet = $this->accounting->ownerAccrualExpenseNet(
                        $from?->toDateString(),
                        $to?->toDateString(),
                    );
                    $amount -= $accrualNet;
                }
                if ($amount === 0) {
                    continue;
                }
                $expenses[] = [...$row, 'amount' => $amount];
                $expenseTotal += $amount;
            }
        }

        $legacyAccrual = $this->accounting->ownerAccrualExpenseNet(
            $from?->toDateString(),
            $to?->toDateString(),
        );

        // ذمم العملاء (1200) = مستحق لم يُستلم بعد؛ قائمة الدخل بالاستحقاق فتشمله ضمن الإيرادات.
        $receivables = (int) (collect($rows)->firstWhere('code', '1200')['balance'] ?? 0);

        return [
            'from' => $from?->toDateString(),
            'to' => $to?->toDateString(),
            'income' => $income,
            'expenses' => $expenses,
            'owner_accruals' => $legacyAccrual !== 0 ? [[
                'code' => '5200',
                'name' => 'استحقاق ملاك (إرث — خارج الصافي التشغيلي)',
                'amount' => $legacyAccrual,
            ]] : [],
            'income_total' => $incomeTotal,
            'receivables_outstanding' => max(0, $receivables),
            'expense_total' => $expenseTotal,
            'owner_accrual_total' => $legacyAccrual,
            'net' => $incomeTotal - $expenseTotal,
            'net_with_owner_accrual' => $incomeTotal - $expenseTotal - $legacyAccrual,
        ];
    }

    /**
     * @return list<array{method:string,label:string,in:int,out:int,net:int}>
     */
    public function paymentMethodBalances(?Carbon $from = null, ?Carbon $to = null): array
    {
        // Same cash scope as accounts overview / daily cash (no deposit or credit memos).
        $q = Payment::query()->cashMovement();
        if ($from) {
            $q->whereDate('paid_at', '>=', $from);
        }
        if ($to) {
            $q->whereDate('paid_at', '<=', $to);
        }
        $buckets = [];
        foreach ($this->methods->reportOrder() as $method) {
            $buckets[$method] = ['in' => 0, 'out' => 0];
        }
        foreach ($q->get() as $payment) {
            $canonical = $this->methods->canonical((string) $payment->method);
            if (in_array($canonical, ['deposit', 'credit'], true)) {
                continue;
            }
            if (! isset($buckets[$canonical])) {
                $buckets[$canonical] = ['in' => 0, 'out' => 0];
            }
            if ($payment->direction === 'in') {
                $buckets[$canonical]['in'] += (int) $payment->amount;
            } else {
                $buckets[$canonical]['out'] += (int) $payment->amount;
            }
        }

        $out = [];
        foreach ($buckets as $method => $sums) {
            if ($sums['in'] === 0 && $sums['out'] === 0 && ! in_array($method, ['cash', 'transfer', 'card', 'petty_cash'], true)) {
                continue;
            }
            $out[] = [
                'method' => $method,
                'label' => $this->methods->label($method),
                'in' => $sums['in'],
                'out' => $sums['out'],
                'net' => $sums['in'] - $sums['out'],
            ];
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function customerStatement(Customer $customer): array
    {
        // AR hint from journal lines tagged to this customer (schema has customer_id on lines;
        // entries use narration/source — never memo/source_id).
        $arDebit = (int) JournalLine::query()
            ->where('customer_id', $customer->id)
            ->whereHas('account', fn ($q) => $q->where('code', '1200'))
            ->sum('debit');

        if ($arDebit === 0 && filled($customer->full_name)) {
            $arDebit = (int) JournalLine::query()
                ->whereHas('account', fn ($q) => $q->where('code', '1200'))
                ->whereHas('entry', function ($q) use ($customer) {
                    $q->where('narration', 'like', '%'.$customer->full_name.'%');
                })
                ->sum('debit');
        }

        // Prefer contract-linked payments + period totals
        $contracts = $customer->contracts()
            ->with(['deposit', 'vehicle:id,brand,model,plate'])
            ->latest('id')
            ->limit(50)
            ->get();

        $contractDebt = 0;
        $paidTotal = 0;
        $rows = [];
        foreach ($contracts as $c) {
            $ledger = $this->ledgerMath->forContract($c);
            $total = $ledger['total'];
            $netPaid = max(0, $ledger['paid']);
            $contractDebt += $total;
            $paidTotal += $netPaid;
            $rows[] = [
                'id' => $c->id,
                'number' => $c->number,
                'status' => $c->status,
                'starts_at' => $c->starts_at?->toDateString(),
                'planned_ends_at' => $c->planned_ends_at?->toDateString(),
                'actual_ends_at' => $c->actual_ends_at?->toDateString(),
                'final_total' => (int) ($c->final_total ?: 0),
                'period_rent' => $this->ledgerMath->displayPeriodRent($c),
                'total' => $total,
                'paid' => $netPaid,
                'remaining' => $ledger['balance'],
                'vehicle' => $c->vehicle ? [
                    'id' => $c->vehicle->id,
                    'brand' => $c->vehicle->brand,
                    'model' => $c->vehicle->model,
                    'plate' => $c->vehicle->plate,
                    'label' => trim(($c->vehicle->brand ?? '').' '.($c->vehicle->model ?? '')).' · '.($c->vehicle->plate ?? ''),
                ] : null,
            ];
        }

        return [
            'customer' => [
                'id' => $customer->id,
                'full_name' => $customer->full_name,
                'phone' => $customer->phone,
                'credit_balance' => (int) $customer->credit_balance,
            ],
            'contracts_total' => $contractDebt,
            'payments_in' => $paidTotal,
            'open_receivable' => max(0, $contractDebt - $paidTotal),
            'credit_balance' => (int) $customer->credit_balance,
            'credit_ledger' => $this->credit->ledger($customer),
            'contracts' => $rows,
            'journal_ar_hint' => $arDebit,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function pettyCashBalances(): array
    {
        $accounts = PettyCashAccount::query()->with('employee:id,name')->get()->all();
        $summaries = $this->pettyCash->summarizeAccountsFromDb($accounts);

        return array_map(function (PettyCashAccount $a) use ($summaries) {
            $sum = $summaries[(int) $a->id] ?? null;

            return [
                'id' => $a->id,
                'employee_id' => $a->employee_id,
                'employee' => $a->employee?->name,
                'limit_amount' => (int) $a->limit_amount,
                'total_topup' => (int) ($sum['total_topup'] ?? 0),
                'total_spent' => (int) ($sum['total_spent'] ?? 0),
                'total_returned' => (int) ($sum['total_returned'] ?? 0),
                'balance' => (int) ($sum['balance'] ?? $a->balance),
                'is_active' => (bool) $a->is_active,
            ];
        }, $accounts);
    }
}
