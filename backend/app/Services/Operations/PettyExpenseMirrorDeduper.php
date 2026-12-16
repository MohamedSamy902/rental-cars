<?php

namespace App\Services\Operations;

use App\Models\AuditLog;
use App\Models\Expense;
use App\Models\JournalEntry;
use App\Models\PettyCashMovement;
use Illuminate\Support\Facades\DB;

/**
 * مرآة صرف العهدة اتعملت فوق مصروف أصلي موجود: الصف الأصلي عليه القيد،
 * والمرآة مربوطة بحركة الخصم. النتيجة صفّان لنفس الصرف في بطاقة الشهر.
 * الإصلاح تزايدي (ك٫١): نعيد ربط الحركة بالأصل ونحذف المرآة حذفاً ناعماً،
 * بلا قيد جديد وبلا خصم عهدة جديد. أي تطابق غير قاطع يُترك كما هو.
 */
class PettyExpenseMirrorDeduper
{
    private const MIRROR_PREFIX = 'مصروف: ';

    /**
     * @return list<array{mirror_id:int,original_id:int,movement_id:int,amount:int,spent_on:string}>
     */
    public function candidates(): array
    {
        $linkedExpenseIds = PettyCashMovement::query()
            ->whereNotNull('expense_id')
            ->pluck('expense_id')
            ->map(fn ($id) => (int) $id)
            ->flip();

        $out = [];
        $mirrors = Expense::query()
            ->where('from_petty_cash', true)
            ->where('title', 'like', self::MIRROR_PREFIX.'%')
            ->orderBy('id')
            ->get();

        foreach ($mirrors as $mirror) {
            $movement = PettyCashMovement::query()
                ->where('expense_id', $mirror->id)
                ->where('type', 'spend')
                ->orderBy('id')
                ->get();
            if ($movement->count() !== 1) {
                continue;
            }
            $movement = $movement->first();
            if ((int) $movement->amount !== (int) $mirror->amount) {
                continue;
            }
            if ($this->hasLiveJournal((int) $mirror->id)) {
                continue;
            }

            $originalTitle = mb_substr((string) $mirror->title, mb_strlen(self::MIRROR_PREFIX));
            $originals = Expense::query()
                ->where('from_petty_cash', true)
                ->where('employee_id', $mirror->employee_id)
                ->where('amount', $mirror->amount)
                ->whereDate('spent_on', $mirror->spent_on)
                ->where('title', $originalTitle)
                ->where('id', '!=', $mirror->id)
                ->orderBy('id')
                ->get()
                ->filter(fn (Expense $row) => ! isset($linkedExpenseIds[(int) $row->id]) && $this->hasLiveJournal((int) $row->id))
                ->values();

            if ($originals->count() !== 1) {
                continue;
            }

            $original = $originals->first();
            $out[] = [
                'mirror_id' => (int) $mirror->id,
                'original_id' => (int) $original->id,
                'movement_id' => (int) $movement->id,
                'amount' => (int) $mirror->amount,
                'spent_on' => (string) $mirror->spent_on?->toDateString(),
            ];
            // الأصل اتحجز لهذا الزوج حتى لا يُربط بمرآة ثانية.
            $linkedExpenseIds[(int) $original->id] = true;
        }

        return $out;
    }

    /**
     * @return array{pairs:int,amount:int}
     */
    public function apply(?int $userId = null): array
    {
        $pairs = $this->candidates();
        $amount = 0;

        DB::transaction(function () use ($pairs, $userId, &$amount) {
            foreach ($pairs as $pair) {
                $movement = PettyCashMovement::query()->whereKey($pair['movement_id'])->lockForUpdate()->first();
                $mirror = Expense::query()->whereKey($pair['mirror_id'])->lockForUpdate()->first();
                $original = Expense::query()->whereKey($pair['original_id'])->lockForUpdate()->first();
                if (! $movement || ! $mirror || ! $original) {
                    continue;
                }
                if ((int) $movement->expense_id !== (int) $mirror->id) {
                    continue;
                }

                $movement->expense_id = $original->id;
                $movement->save();
                $mirror->delete();
                $amount += (int) $mirror->amount;

                AuditLog::query()->create([
                    'user_id' => $userId,
                    'action' => 'petty_expense_mirror_deduped',
                    'record_type' => Expense::class,
                    'record_id' => $mirror->id,
                    'before' => [
                        'mirror_id' => $mirror->id,
                        'movement_id' => $movement->id,
                        'amount' => (int) $mirror->amount,
                    ],
                    'after' => [
                        'original_id' => $original->id,
                        'movement_expense_id' => $original->id,
                    ],
                ]);
            }
        });

        return ['pairs' => count($pairs), 'amount' => $amount];
    }

    /**
     * مصروف أصلي قائم يطابق حركة صرف بلا رابط — يُربط بدل إنشاء مرآة جديدة.
     */
    public function findUnlinkedOriginal(int $employeeId, int $amount, string $spentOn, string $title): ?Expense
    {
        $linked = PettyCashMovement::query()->whereNotNull('expense_id')->pluck('expense_id');
        $matches = Expense::query()
            ->where('from_petty_cash', true)
            ->where('employee_id', $employeeId)
            ->where('amount', $amount)
            ->whereDate('spent_on', $spentOn)
            ->where('title', $title)
            ->whereNotIn('id', $linked->all() ?: [0])
            ->orderBy('id')
            ->get()
            ->filter(fn (Expense $row) => $this->hasLiveJournal((int) $row->id))
            ->values();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    private function hasLiveJournal(int $expenseId): bool
    {
        return JournalEntry::query()
            ->where(function ($q) use ($expenseId) {
                $q->where('source', 'expense:'.$expenseId)
                    ->orWhere('source', 'custody_spend:expense:'.$expenseId);
            })
            ->exists();
    }
}
