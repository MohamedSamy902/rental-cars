<?php

namespace App\Services\Operations;

use App\Models\AuditLog;
use App\Models\Contract;
use App\Models\Customer;
use App\Models\Deposit;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\MonthLock;
use App\Models\PayrollLine;
use App\Models\PettyCashAccount;
use App\Models\Role;
use App\Models\SalaryAdvance;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WorkOrder;
use Illuminate\Support\Collection;

/**
 * Converts audit trail rows into short natural Arabic sentences for staff.
 */
class AuditNarrator
{
    /**
     * @param  string|null  $userName  Display name of the actor
     * @param  string|null  $roleTitle  Job title / role label (e.g. المحاسب)
     */
    public function summarize(AuditLog $log, ?string $userName = null, ?string $roleTitle = null): string
    {
        $who = $this->actorPhrase($userName, $roleTitle);
        $after = is_array($log->after) ? $log->after : [];
        $before = is_array($log->before) ? $log->before : [];

        return match ($log->action) {
            'created' => $this->createdSentence($who, $log, $after),
            'approved' => "قام {$who} باعتماد العقد".$this->contractRef($after),
            'handover' => "قام {$who} بتسليم العربية وتفعيل العقد".$this->contractRef($after),
            'completed' => $this->completedSentence($who, $before, $after),
            'credit_refunded' => "قام {$who} برد رصيد دائن للعميل".$this->moneyRef($after),
            'return_corrected' => $this->returnCorrectedSentence($who, $before, $after),
            'cancelled' => "قام {$who} بإلغاء العقد".$this->contractRef($after),
            'price_override' => "قام {$who} بتعديل أسعار العقد".$this->contractRef($after),
            'swapped' => "قام {$who} بتبديل عربية العقد بسبب عطل".$this->contractRef($after),
            'deposit_received' => "قام {$who} بقبض التأمين النقدي".$this->moneyRef($after),
            'deposit_deducted' => "قام {$who} بخصم من التأمين النقدي".$this->moneyRef($after),
            'deposit_returned' => "قام {$who} برد متبقي التأمين".$this->moneyRef($after),
            'payment_recorded' => "قام {$who} بتسجيل دفعة".$this->moneyRef($after),
            'month_locked' => "قام {$who} بإقفال شهر محاسبي".$this->monthRef($after),
            'month_reopened' => "قام {$who} بإعادة فتح شهر محاسبي".$this->monthRef($after),
            'owner_month_accrued' => "قام {$who} بترحيل استحقاق مالك".$this->moneyRef($after).$this->monthRef($after),
            'salary_advance_recorded' => "قام {$who} بتسجيل سلفة للموظف".$this->employeeRef($after),
            'salary_advance_deleted' => "قام {$who} بحذف سلفة موظف".$this->employeeRef($before ?: $after),
            'payroll_payout' => "قام {$who} بصرف راتب جزئي أو كامل".$this->moneyRef($after),
            'petty_cash_opened', 'petty_cash_topup' => "قام {$who} بتسجيل عهدة للموظف".$this->employeeRef($after).$this->moneyRef($after).$this->balanceChangeRef($before, $after),
            'petty_cash_self_topup' => "قام {$who} بإضافة عهدة لنفسه".$this->employeeRef($after).$this->moneyRef($after).$this->balanceChangeRef($before, $after),
            'petty_cash_spend' => "قام {$who} بالصرف من عهدة الموظف".$this->employeeRef($after).$this->moneyRef($after).$this->balanceChangeRef($before, $after),
            'petty_cash_return' => "قام {$who} برد مبلغ من عهدة الموظف".$this->employeeRef($after).$this->moneyRef($after).$this->balanceChangeRef($before, $after),
            'petty_cash_clearance' => "قام {$who} بتصفية عهدة الموظف".$this->employeeRef($after).$this->moneyRef($after).$this->balanceChangeRef($before, $after),
            'petty_cash_adjust' => "قام {$who} بتسوية رصيد عهدة الموظف".$this->employeeRef($after).$this->balanceChangeRef($before, $after),
            'petty_cash_reversal' => "قام {$who} بعكس حركة مصروف على عهدة الموظف".$this->employeeRef($after).$this->moneyRef($after).$this->balanceChangeRef($before, $after),
            'expense_created' => "قام {$who} بتسجيل مصروف".$this->expenseTitleRef($after).$this->moneyRef($after),
            'expense_updated' => "قام {$who} بتعديل مصروف".$this->expenseTitleRef($after ?: $before).$this->moneyRef($after),
            'expense_updated_locked_period' => "قام {$who} بتعديل مصروف داخل فترة تصفية مقفولة".$this->expenseTitleRef($after ?: $before).$this->moneyRef($after),
            'employee_merged' => "قام {$who} بدمج موظف مكرر في السجل الأساسي".$this->employeeMergeRef($before, $after),
            'work_order_opened' => "قام {$who} بفتح أمر شغل صيانة".$this->vehicleRef($after),
            'work_order_closed' => "قام {$who} بإغلاق أمر شغل صيانة".$this->vehicleRef($after),
            'vehicle_updated' => "قام {$who} بتعديل بيانات السيارة".$this->vehicleRef($after),
            'customer_updated' => "قام {$who} بتعديل بيانات عميل".$this->customerRef($after),
            default => $this->fallback($who, $log, $after),
        };
    }

    /**
     * Summarize using a loaded User (role + employee job title).
     */
    public function summarizeForUser(AuditLog $log, ?User $user): string
    {
        if (! $user) {
            return $this->summarize($log, null, null);
        }

        return $this->summarize($log, $user->displayName(), $this->resolveRoleTitle($user));
    }

    /**
     * Build «أحمد محمد (المحاسب)» — person name first, role/title in parentheses.
     */
    public function actorPhrase(?string $userName, ?string $roleTitle = null): string
    {
        $name = trim((string) $userName);
        $title = trim((string) $roleTitle);

        if ($name === '' && $title === '') {
            return 'مستخدم النظام';
        }
        if ($name === '') {
            return $title;
        }
        if ($title === '') {
            return $name;
        }
        // Seeded demos sometimes used the role as the user name — avoid «المحاسب (محاسب)»
        if ($this->sameActorIdentity($name, $title)) {
            return $name;
        }

        // Person name first — role is secondary context, not the identity.
        return "{$name} ({$title})";
    }

    /**
     * Prefer employee job_title, else a narrative role label.
     */
    public function resolveRoleTitle(User $user): ?string
    {
        $user->loadMissing(['employee', 'role']);

        $job = $user->employee?->job_title;
        if (is_string($job) && trim($job) !== '') {
            return trim($job);
        }

        return $this->narrativeRoleLabel($user->role);
    }

    /**
     * Arabic role wording suited for audit sentences.
     */
    public function narrativeRoleLabel(?Role $role): ?string
    {
        if (! $role) {
            return null;
        }

        return match ($role->name) {
            'super_admin' => 'مدير النظام',
            'ops_manager' => 'مدير التشغيل',
            'sales' => 'مسؤول المبيعات',
            'fleet' => 'مسؤول الأسطول',
            'maintenance' => 'مسؤول الصيانة',
            'accounts' => 'المحاسب',
            'hr' => 'مسؤول الموارد البشرية',
            'viewer' => 'المشاهد',
            default => is_string($role->label) && $role->label !== '' ? $role->label : null,
        };
    }

    /**
     * @param  array<string, mixed>  $after
     */
    private function createdSentence(string $who, AuditLog $log, array $after): string
    {
        return match ($log->record_type) {
            Contract::class => "قام {$who} بإضافة حجز جديد".$this->contractRef($after),
            Vehicle::class => "قام {$who} بإضافة سيارة جديدة".$this->vehicleRef($after),
            Customer::class => "قام {$who} بإضافة عميل جديد".$this->customerRef($after),
            WorkOrder::class => "قام {$who} بفتح أمر شغل صيانة".$this->vehicleRef($after),
            PettyCashAccount::class => "قام {$who} بتسجيل عهدة للموظف".$this->employeeRef($after),
            Deposit::class => "قام {$who} بقبض التأمين النقدي".$this->moneyRef($after),
            default => "قام {$who} بإضافة سجل جديد",
        };
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function completedSentence(string $who, array $before, array $after): string
    {
        $base = "قام {$who} باستلام العربية وإقفال العقد".$this->contractRef($after);
        $parts = [];
        $oldTotal = isset($before['total']) ? (int) $before['total'] : null;
        $newTotal = isset($after['final_total']) ? (int) $after['final_total'] : null;
        if ($oldTotal !== null && $newTotal !== null && $oldTotal !== $newTotal) {
            $parts[] = 'تعديل الإجمالي من '.number_format($oldTotal).' إلى '.number_format($newTotal).' ج.م';
        }
        $surplus = (int) ($after['surplus'] ?? 0);
        if ($surplus > 0) {
            $how = ($after['surplus_action'] ?? null) === 'refund'
                ? 'رُدَّ للعميل'
                : 'رُحِّل رصيد دائن للعميل';
            $parts[] = 'فائض '.number_format($surplus).' ج.م ('.$how.')';
        }
        $rem = (int) ($after['remaining_at_close'] ?? 0);
        if ($rem > 0) {
            $parts[] = ! empty($after['remaining_collected'])
                ? 'تحصيل المتبقي '.number_format($rem).' ج.م'
                : 'متبقي مؤجل '.number_format($rem).' ج.م';
        }

        return $parts === [] ? $base : $base.' — '.implode(' · ', $parts);
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function returnCorrectedSentence(string $who, array $before, array $after): string
    {
        $parts = [];
        $oldOdo = $before['odometer_in'] ?? null;
        $newOdo = $after['odometer_in'] ?? null;
        if ($oldOdo !== null || $newOdo !== null) {
            $parts[] = 'العداد من '.(int) $oldOdo.' إلى '.(int) $newOdo;
        }
        $oldFee = $before['excess_km_amount'] ?? null;
        $newFee = $after['excess_km_amount'] ?? null;
        if ($oldFee !== null || $newFee !== null) {
            $parts[] = 'رسوم كم الزيادة من '.(int) $oldFee.' إلى '.(int) $newFee.' ج.م';
        }
        $oldFinal = $before['final_total'] ?? null;
        $newFinal = $after['final_total'] ?? null;
        if ($oldFinal !== null || $newFinal !== null) {
            $parts[] = 'الإجمالي من '.(int) $oldFinal.' إلى '.(int) $newFinal.' ج.م';
        }

        $detail = $parts !== [] ? ': '.implode(' · ', $parts) : '';

        return "قام {$who} بتصحيح عداد العودة ورسوم كم الزيادة".$this->contractRef($after ?: $before).$detail;
    }

    private function fallback(string $who, AuditLog $log, array $after): string
    {
        if (is_string($log->action) && str_starts_with($log->action, 'قام ')) {
            return $log->action;
        }

        $label = $this->recordLabel($log->record_type);

        return "قام {$who} بتنفيذ إجراء ({$log->action}) على {$label}".$this->contractRef($after);
    }

    private function recordLabel(string $type): string
    {
        return match ($type) {
            Contract::class => 'عقد',
            Vehicle::class => 'سيارة',
            Customer::class => 'عميل',
            WorkOrder::class => 'أمر شغل',
            PettyCashAccount::class => 'عهدة',
            Expense::class => 'مصروف',
            Deposit::class => 'تأمين',
            MonthLock::class => 'شهر محاسبي',
            SalaryAdvance::class => 'سلفة',
            PayrollLine::class => 'سطر راتب',
            Employee::class => 'موظف',
            default => 'سجل',
        };
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function contractRef(array $data): string
    {
        $number = $data['number'] ?? null;
        if (is_string($number) && $number !== '') {
            return " رقم {$number}";
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function vehicleRef(array $data): string
    {
        $plate = $data['plate'] ?? $data['vehicle_plate'] ?? null;
        $code = $data['code'] ?? $data['vehicle_code'] ?? null;
        if (is_string($plate) && $plate !== '') {
            return " {$plate}";
        }
        if (is_string($code) && $code !== '') {
            return " {$code}";
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function customerRef(array $data): string
    {
        $name = $data['full_name'] ?? $data['customer_name'] ?? null;

        return is_string($name) && $name !== '' ? " {$name}" : '';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function employeeRef(array $data): string
    {
        $name = $data['employee_name'] ?? $data['name'] ?? null;
        if (is_string($name) && $name !== '') {
            return " {$name}";
        }
        if (! empty($data['employee_id'])) {
            $resolved = Employee::query()->whereKey((int) $data['employee_id'])->value('name');
            if (is_string($resolved) && $resolved !== '') {
                return " {$resolved}";
            }
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function employeeMergeRef(array $before, array $after): string
    {
        $fromId = $before['from_employee_id'] ?? $after['merged_employee_id'] ?? null;
        $toId = $before['to_employee_id'] ?? $after['kept_employee_id'] ?? null;
        if ($fromId !== null && $toId !== null) {
            return ' (من #'.(int) $fromId.' إلى #'.(int) $toId.')';
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function moneyRef(array $data): string
    {
        if (isset($data['amount'])) {
            return ' بمبلغ '.(int) $data['amount'].' ج.م';
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function balanceChangeRef(array $before, array $after): string
    {
        if (array_key_exists('balance', $before) && array_key_exists('balance', $after)) {
            return ' (الرصيد: '.(int) $before['balance'].' ← '.(int) $after['balance'].' ج.م)';
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function expenseTitleRef(array $data): string
    {
        $title = $data['title'] ?? null;

        return is_string($title) && trim($title) !== '' ? ' «'.trim($title).'»' : '';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function monthRef(array $data): string
    {
        if (isset($data['year'], $data['month'])) {
            return sprintf(' %04d-%02d', (int) $data['year'], (int) $data['month']);
        }

        return '';
    }

    private function sameActorIdentity(string $a, string $b): bool
    {
        $norm = static function (string $s): string {
            $s = preg_replace('/\s+/u', '', $s) ?? $s;
            $s = preg_replace('/^ال/u', '', $s) ?? $s;

            return mb_strtolower($s);
        };
        $na = $norm($a);
        $nb = $norm($b);
        if ($na === '' || $nb === '') {
            return false;
        }
        if ($na === $nb) {
            return true;
        }

        return str_contains($na, $nb) || str_contains($nb, $na);
    }

    /**
     * Known action keys → Arabic labels for audit filter dropdowns.
     *
     * @return array<string, string>
     */
    public function actionLabels(): array
    {
        return [
            'created' => 'إضافة سجل',
            'approved' => 'اعتماد عقد',
            'handover' => 'تسليم العربية',
            'completed' => 'استلام وإقفال',
            'return_corrected' => 'تصحيح عداد / كم الزيادة',
            'cancelled' => 'إلغاء عقد',
            'price_override' => 'تعديل أسعار',
            'swapped' => 'تبديل عربية',
            'deposit_received' => 'قبض تأمين',
            'deposit_deducted' => 'خصم من التأمين',
            'deposit_returned' => 'رد تأمين',
            'payment_recorded' => 'تسجيل دفعة',
            'month_locked' => 'إقفال شهر',
            'month_reopened' => 'إعادة فتح شهر',
            'owner_month_accrued' => 'ترحيل استحقاق مالك',
            'salary_advance_recorded' => 'سلفة موظف',
            'salary_advance_deleted' => 'حذف سلفة',
            'payroll_payout' => 'صرف راتب',
            'petty_cash_opened' => 'فتح عهدة',
            'petty_cash_topup' => 'تغذية عهدة',
            'petty_cash_self_topup' => 'إضافة عهدة ذاتية',
            'petty_cash_spend' => 'صرف من عهدة',
            'petty_cash_return' => 'رد عهدة',
            'petty_cash_clearance' => 'تصفية عهدة',
            'petty_cash_adjust' => 'تسوية عهدة',
            'petty_cash_reversal' => 'عكس تعديل مصروف',
            'expense_created' => 'تسجيل مصروف',
            'expense_updated' => 'تعديل مصروف',
            'expense_updated_locked_period' => 'تعديل مصروف في فترة مقفولة',
            'work_order_opened' => 'فتح أمر شغل',
            'work_order_closed' => 'إغلاق أمر شغل',
            'vehicle_updated' => 'تعديل عربية',
            'customer_updated' => 'تعديل عميل',
        ];
    }

    /**
     * @param  list<AuditLog>|Collection<int, AuditLog>  $logs
     * @return array<int, array{name: string, role_title: string|null, phrase: string}>
     */
    public function resolveActors($logs): array
    {
        $ids = collect($logs)->pluck('user_id')->filter()->unique()->values()->all();
        if ($ids === []) {
            return [];
        }

        $users = User::query()
            ->with(['role:id,name,label', 'employee:id,job_title'])
            ->whereKey($ids)
            ->get()
            ->keyBy('id');

        $out = [];
        foreach ($ids as $id) {
            /** @var User|null $user */
            $user = $users->get($id);
            if (! $user) {
                continue;
            }
            $title = $this->resolveRoleTitle($user);
            $person = $user->displayName();
            $out[(int) $id] = [
                'name' => $person,
                'role_title' => $title,
                'phrase' => $this->actorPhrase($person, $title),
            ];
        }

        return $out;
    }

    /**
     * @param  list<AuditLog>|Collection<int, AuditLog>  $logs
     * @return array<int, string> keyed by user id
     *
     * @deprecated Prefer resolveActors(); kept for call-site compatibility.
     */
    public function resolveUserNames($logs): array
    {
        return collect($this->resolveActors($logs))
            ->mapWithKeys(fn (array $a, int $id) => [$id => $a['name']])
            ->all();
    }
}
