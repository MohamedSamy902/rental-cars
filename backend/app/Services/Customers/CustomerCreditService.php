<?php

namespace App\Services\Customers;

use App\Models\AuditLog;
use App\Models\Contract;
use App\Models\Customer;
use App\Models\CustomerCreditMovement;
use App\Models\Payment;
use App\Services\Accounting\AccountingService;
use App\Services\Contracts\ContractLedgerMath;
use DomainException;
use Illuminate\Support\Facades\DB;

class CustomerCreditService
{
    public function __construct(
        private readonly AccountingService $accounting,
        private readonly ContractLedgerMath $ledgerMath,
    ) {}

    /**
     * @param  array{reason: string, contract_id?: int|null, payment_id?: int|null, notes?: string|null}  $meta
     */
    public function credit(Customer $customer, int $amount, array $meta, ?int $userId = null): CustomerCreditMovement
    {
        if ($amount <= 0) {
            throw new DomainException('مبلغ الرصيد الدائن غير صالح.');
        }

        return DB::transaction(function () use ($customer, $amount, $meta, $userId) {
            $locked = Customer::query()->whereKey($customer->id)->lockForUpdate()->firstOrFail();
            $locked->credit_balance = (int) $locked->credit_balance + $amount;
            $locked->save();

            return CustomerCreditMovement::query()->create([
                'customer_id' => $locked->id,
                'direction' => 'credit',
                'amount' => $amount,
                'reason' => $meta['reason'],
                'contract_id' => $meta['contract_id'] ?? null,
                'payment_id' => $meta['payment_id'] ?? null,
                'recorded_by' => $userId,
                'moved_at' => now(),
                'notes' => $meta['notes'] ?? null,
            ]);
        });
    }

    /**
     * Apply customer credit toward a contract — records an inbound payment (method=credit)
     * and debits the ledger balance.
     */
    public function applyToContract(Customer $customer, int $contractId, int $amount, ?int $userId = null): array
    {
        if ($amount <= 0) {
            throw new DomainException('مبلغ استخدام الرصيد غير صالح.');
        }

        return DB::transaction(function () use ($customer, $contractId, $amount, $userId) {
            $contract = Contract::query()->findOrFail($contractId);
            if ((int) $contract->customer_id !== (int) $customer->id) {
                throw new DomainException('العقد لا يخص هذا العميل.');
            }

            $locked = Customer::query()->whereKey($customer->id)->lockForUpdate()->firstOrFail();
            if ($amount > (int) $locked->credit_balance) {
                throw new DomainException('رصيد العميل الدائن غير كافٍ.');
            }

            $payment = $this->accounting->recordPayment([
                'amount' => $amount,
                'method' => 'credit',
                'direction' => 'in',
                'reference' => 'CR-'.$contractId.'-'.now()->format('YmdHis'),
                'link_type' => 'contract',
                'link_id' => $contractId,
                'notes' => 'استخدام رصيد دائن للعميل',
            ], $userId);

            $locked->credit_balance = (int) $locked->credit_balance - $amount;
            $locked->save();

            $movement = CustomerCreditMovement::query()->create([
                'customer_id' => $locked->id,
                'direction' => 'debit',
                'amount' => $amount,
                'reason' => 'contract_payment',
                'contract_id' => $contractId,
                'payment_id' => $payment->id,
                'recorded_by' => $userId,
                'moved_at' => now(),
                'notes' => 'خصم رصيد دائن لسداد عقد',
            ]);

            return [
                'customer' => $locked->fresh(),
                'movement' => $movement,
                'payment' => $payment,
            ];
        });
    }

    /**
     * Refund part or all of a customer's credit balance in cash/card/transfer.
     * Records an outbound cash payment (so daily/monthly cash & AR balance) and debits credit_balance.
     *
     * @return array{customer: Customer, movement: CustomerCreditMovement, payment: Payment}
     */
    public function refund(
        Customer $customer,
        int $amount,
        string $method,
        ?int $contractId = null,
        ?string $notes = null,
        ?int $userId = null,
    ): array {
        if ($amount <= 0) {
            throw new DomainException('مبلغ الرد يجب أن يكون أكبر من صفر.');
        }
        if (! in_array($method, ['cash', 'card', 'transfer'], true)) {
            throw new DomainException('طريقة الرد يجب أن تكون نقدي أو بطاقة أو تحويل.');
        }

        return DB::transaction(function () use ($customer, $amount, $method, $contractId, $notes, $userId) {
            $contract = null;
            if ($contractId !== null) {
                $contract = Contract::query()->findOrFail($contractId);
                if ((int) $contract->customer_id !== (int) $customer->id) {
                    throw new DomainException('العقد لا يخص هذا العميل.');
                }
                Contract::query()->whereKey($contract->id)->lockForUpdate()->firstOrFail();
                $surplus = $this->ledgerMath->forContract($contract)['surplus'];
                if ($amount > $surplus) {
                    throw new DomainException(
                        sprintf('الرد على هذا العقد لا يتجاوز فائض مدفوعه (%d ج.م) — للرصيد القادم من عقد آخر استخدم رد الرصيد من ملف العميل.', $surplus)
                    );
                }
            }

            $locked = Customer::query()->whereKey($customer->id)->lockForUpdate()->firstOrFail();
            if ($amount > (int) $locked->credit_balance) {
                throw new DomainException(
                    sprintf('مبلغ الرد يتجاوز الرصيد الدائن المتاح للعميل (%d ج.م).', (int) $locked->credit_balance)
                );
            }

            $noteText = trim((string) ($notes ?? ''));
            $defaultNote = $contract
                ? 'رد فائض رصيد دائن للعميل عن العقد '.$contract->number
                : 'رد رصيد دائن للعميل';
            $finalNote = $noteText !== '' ? $noteText : $defaultNote;

            $payment = $this->accounting->recordPayment([
                'amount' => $amount,
                'method' => $method,
                'direction' => 'out',
                'reference' => $contract
                    ? 'REF-CR-'.$contract->number.'-'.now()->format('YmdHis')
                    : 'REF-CR-'.$locked->id.'-'.now()->format('YmdHis'),
                'link_type' => $contract ? 'contract' : 'customer',
                'link_id' => $contract ? $contract->id : $locked->id,
                'notes' => $finalNote,
            ], $userId);

            $beforeBalance = (int) $locked->credit_balance;
            $locked->credit_balance = $beforeBalance - $amount;
            $locked->save();

            $movement = CustomerCreditMovement::query()->create([
                'customer_id' => $locked->id,
                'direction' => 'debit',
                'amount' => $amount,
                'reason' => 'refund',
                'contract_id' => $contract?->id,
                'payment_id' => $payment->id,
                'recorded_by' => $userId,
                'moved_at' => now(),
                'notes' => $finalNote,
            ]);

            AuditLog::query()->create([
                'user_id' => $userId,
                'action' => 'credit_refunded',
                'record_type' => $contract ? Contract::class : Customer::class,
                'record_id' => $contract ? $contract->id : $locked->id,
                'before' => ['credit_balance' => $beforeBalance],
                'after' => [
                    'amount' => $amount,
                    'method' => $method,
                    'credit_balance' => (int) $locked->credit_balance,
                    'contract_number' => $contract?->number,
                    'customer_id' => $locked->id,
                    'payment_id' => $payment->id,
                ],
            ]);

            return [
                'customer' => $locked->fresh(),
                'movement' => $movement,
                'payment' => $payment,
            ];
        });
    }

    /**
     * @return list<CustomerCreditMovement>
     */
    public function ledger(Customer $customer): array
    {
        return CustomerCreditMovement::query()
            ->where('customer_id', $customer->id)
            ->orderByDesc('moved_at')
            ->orderByDesc('id')
            ->get()
            ->all();
    }
}
