import { useEffect, useMemo, useRef } from 'react'
import {
  Button, Sheet, TextField, SelectField, NumberField, MoneyField, TextAreaField, MediaUpload, DateField,
} from '@/shared/ui'
import { formatDate, formatDateTime, formatDepositAmount, formatMoney, formatNumber } from '@/shared/lib/format'
import { actionTitle, type ActionKind, type Contract, type VehicleOption } from './contractModel'
import { vehicleSelectOption } from '@/shared/lib/vehicleSelect'
import {
  addDaysIso,
  countDaysBetween,
  estimatePeriodRentWithBasis,
  extendPriceHint,
  resolveBasisAfterExtension,
  unitRateForBasis,
} from './extendPricing'
import { estimateReturnExcess, excessPreviewHint } from './returnExcessPreview'
import { isHandoverBasis, returnTiming, startedUsageDays } from './contractTiming'

type Form = {
  odometer_out: string
  odometer_in: string
  damage_fee: string
  excess_km_amount: string
  late_fee_amount: string
  period_rent_amount: string
  reason: string
  planned_ends_at: string
  extension_days: string
  period_rent: string
  replacement_vehicle_id: string
  method: string
  receipt_number: string
  notes: string
  damage_position: string
  damage_description: string
  damage_photo_path: string
  deduct_amount: string
  deduct_reason: string
  payment_amount: string
  payment_method: string
  balance_due_on: string
  remaining_collected: string
  remaining_payment_method: string
  surplus_action: string
  surplus_payment_method: string
}

type Props = {
  action: ActionKind
  selected: Contract | null
  vehicles: VehicleOption[]
  saving: boolean
  form: Form
  onChange: (next: Form) => void
  onConfirm: (override?: Partial<Form>) => void
  onClose: () => void
}

export function ContractActionSheet({ action, selected, vehicles, saving, form, onChange, onConfirm, onClose }: Props) {
  const formRef = useRef(form)
  formRef.current = form
  // يقرأ من أحدث form حتى لا تمحو تعبئة تأثير لاحقاً قيمة كتبها تأثير سابق في نفس الدفعة
  const patch = (partial: Partial<Form>) => {
    formRef.current = { ...formRef.current, ...partial }
    onChange(formRef.current)
  }
  // «إيجار المدة النهائي»: التعبئة الأولى فقط عند فتح العقد — إن مسحها المستخدم لا تعود تلقائياً.
  const returnRentTouched = useRef(false)
  useEffect(() => {
    returnRentTouched.current = false
  }, [action, selected?.id])
  const estimatedTotal = selected
    ? Math.max(
        0,
        selected.final_total
          ?? selected.period_rent
          ?? (selected.frozen_daily_rate || 0) * Math.max(1, selected.approved_days || 1),
      )
    : 0

  const previousDays = useMemo(() => {
    if (!selected) return 0
    if (selected.approved_days && selected.approved_days > 0) return selected.approved_days
    return countDaysBetween(selected.starts_at, selected.planned_ends_at)
  }, [selected])

  const extensionDaysNum = Math.max(0, Number(form.extension_days || 0))
  const extendPreview = useMemo(() => {
    if (!selected || extensionDaysNum < 1) {
      return {
        newEnd: '', newDays: 0, basis: 'daily' as const,
        estimate: 0, unit: 0, previousRent: 0,
      }
    }
    const newEnd = addDaysIso(selected.planned_ends_at, extensionDaysNum)
    const newDays = countDaysBetween(selected.starts_at, newEnd)
    const basis = resolveBasisAfterExtension(selected.rent_basis, previousDays, newDays)
    const daily = selected.frozen_daily_rate || 0
    const half = selected.frozen_half_monthly_rate
    const monthly = selected.frozen_monthly_rate
    const previousBasis = resolveBasisAfterExtension(selected.rent_basis, previousDays, previousDays)
    const previousRent = previousDays > 0
      ? estimatePeriodRentWithBasis(previousDays, previousBasis, daily, half, monthly)
      : 0
    // إيجار مدة التمديد فقط (ليس إجمالي العقد)
    const estimate = estimatePeriodRentWithBasis(extensionDaysNum, basis, daily, half, monthly)
    const unit = unitRateForBasis(basis, daily, half, monthly)
    return { newEnd, newDays, basis, estimate, unit, previousRent }
  }, [selected, extensionDaysNum, previousDays])

  const periodRentValue = form.period_rent
    || (extendPreview.estimate > 0 ? String(extendPreview.estimate) : '')

  const excessPreview = useMemo(() => {
    if ((action !== 'return' && action !== 'swap') || !selected) return null
    const odo = Number(form.odometer_in)
    if (!Number.isFinite(odo) || form.odometer_in === '') return null
    return estimateReturnExcess({
      odometerIn: odo,
      startsAt: selected.starts_at,
      odometerOut: selected.odometer_out,
      dailyKmAllowance: selected.frozen_daily_km_allowance,
      excessKmRate: selected.frozen_excess_km_rate,
      prepaidExcessKm: selected.prepaid_excess_km,
      minDays: selected.frozen_min_days ?? selected.min_days,
      kmBasis: selected.return_km_basis,
      handover: isHandoverBasis(selected.rental_day_basis)
        ? {
            bookedDays: selected.approved_days || selected.booked_days || 1,
            plannedEndsAt: selected.planned_ends_at,
          }
        : null,
    })
  }, [action, selected, form.odometer_in])

  const timing = useMemo(() => {
    if (action !== 'return' || !selected) return null
    return returnTiming(selected.planned_ends_at, null)
  }, [action, selected])
  const handoverContract = isHandoverBasis(selected?.rental_day_basis)
  // إجمالي أيام العقد *بعد* التمديد: approved_days يشمل التمديد وbooked_days الأصلي وحده.
  const bookedDays = Math.max(1, Math.floor(Number(selected?.approved_days || selected?.booked_days || 1)))
  const usageDays = handoverContract && selected ? startedUsageDays(selected.starts_at, bookedDays, selected.planned_ends_at) : 0
  const frozenTotal = Math.max(0, Math.round(Number(selected?.period_rent || 0))) || (handoverContract && selected
    ? estimatePeriodRentWithBasis(
        bookedDays,
        selected.rent_basis === 'half_monthly' || selected.rent_basis === 'monthly'
          ? selected.rent_basis
          : resolveBasisAfterExtension(selected.rent_basis, bookedDays, bookedDays),
        selected.frozen_daily_rate || 0,
        selected.frozen_half_monthly_rate,
        selected.frozen_monthly_rate,
      )
    : 0)
  const suggestedLateFee = timing?.state === 'late' && handoverContract
    ? timing.lateStartedDays * Math.max(0, Math.floor(Number(selected?.frozen_daily_rate || 0)))
    : 0
  // الإجمالي النهائي والمتبقي/الفائض المتوقع بعد الإيجار النهائي والرسوم المكتوبة حالياً.
  const returnExpectedTotal = (() => {
    if (!selected?.ledger) return 0
    const rent = form.period_rent_amount !== ''
      ? Number(form.period_rent_amount)
      : Number(selected.ledger.contract_total || 0)
    const fees = Number(form.late_fee_amount || 0)
      + Number(form.excess_km_amount || 0)
      + Number(form.damage_fee || 0)
    return Math.max(0, Math.round(rent + fees))
  })()
  const returnOwed = selected?.ledger
    ? Math.max(0, returnExpectedTotal - Number(selected.ledger.paid || 0))
    : 0
  const returnSurplus = selected?.ledger
    ? Math.max(0, Number(selected.ledger.paid || 0) - returnExpectedTotal)
    : 0

  useEffect(() => {
    if (action !== 'return' || timing?.state !== 'late' || !handoverContract) return
    if (form.late_fee_amount !== '') return
    patch({ late_fee_amount: String(suggestedLateFee) })
    // eslint-disable-next-line react-hooks/exhaustive-deps -- تعبئة أولية فقط عند فراغ الحقل
  }, [action, timing, handoverContract, suggestedLateFee, form.late_fee_amount])

  useEffect(() => {
    if (action !== 'return' || !handoverContract) return
    if (returnRentTouched.current) return
    if (form.period_rent_amount !== '' || frozenTotal <= 0) return
    patch({ period_rent_amount: String(frozenTotal) })
    // eslint-disable-next-line react-hooks/exhaustive-deps -- تعبئة أولية بإجمالي العقد
  }, [action, handoverContract, frozenTotal, form.period_rent_amount])

  // أول تقدير يملأ الحقل إن كان فارغاً؛ تعديل العداد لاحقاً يحدّثه عبر onChange العداد.
  useEffect(() => {
    if (action !== 'return' || !excessPreview?.ok) return
    if (form.excess_km_amount !== '') return
    patch({ excess_km_amount: String(excessPreview.totalFee) })
    // eslint-disable-next-line react-hooks/exhaustive-deps -- تعبئة أولية فقط عند فراغ الحقل
  }, [action, excessPreview, form.excess_km_amount])

  function patchExtensionDays(raw: string) {
    const days = Math.max(0, Number(raw || 0))
    const newEnd = selected && days > 0 ? addDaysIso(selected.planned_ends_at, days) : ''
    const newDays = selected && newEnd ? countDaysBetween(selected.starts_at, newEnd) : 0
    const basis = selected
      ? resolveBasisAfterExtension(selected.rent_basis, previousDays, newDays)
      : 'daily'
    const estimate = selected && days > 0
      ? estimatePeriodRentWithBasis(
          days,
          basis,
          selected.frozen_daily_rate || 0,
          selected.frozen_half_monthly_rate,
          selected.frozen_monthly_rate,
        )
      : 0
    onChange({
      ...form,
      extension_days: raw,
      planned_ends_at: newEnd,
      period_rent: estimate > 0 ? String(estimate) : '',
    })
  }

  return (
    <Sheet
      open={!!action && !!selected}
      title={action && selected ? `${actionTitle[action]} · ${selected.number}` : ''}
      onClose={onClose}
      footer={
        <>
          <Button
            loading={saving}
            onClick={() => {
              if (action === 'extend') {
                const rent = Number(periodRentValue || 0)
                onConfirm({
                  period_rent: rent > 0 ? String(Math.round(rent)) : form.period_rent,
                  planned_ends_at: form.planned_ends_at || extendPreview.newEnd,
                  extension_days: form.extension_days,
                  payment_amount: form.payment_amount,
                  payment_method: form.payment_method,
                  balance_due_on: form.balance_due_on,
                })
                return
              }
              onConfirm()
            }}
          >
            تأكيد
          </Button>
          <Button variant="secondary" onClick={onClose}>إغلاق</Button>
        </>
      }
    >
      <div className="rpm-form-grid">
        {action === 'return' ? (
          <p className="muted" style={{ margin: 0, gridColumn: '1 / -1' }}>
            إنهاء الإيجار (حتى لو مبكر بعد يوم أو يومين): يسجّل أيام التشغيل الفعلية ويقفل العقد ويرجع العربية للمتاح فوراً.
          </p>
        ) : null}
        {action === 'extend' ? (
          <p className="muted" style={{ margin: 0, gridColumn: '1 / -1' }}>
            تمديد داخل نفس العقد — بلا عقد جديد وبلا استلام/تسليم. أدخل مدة التمديد وسعر مدة التمديد فقط؛ إيجار المدة السابقة يبقى كما هو ويُجمع عليه.
          </p>
        ) : null}
        {action === 'handover' || action === 'swap' ? (
          <NumberField
            label={action === 'swap' ? 'عداد العربية البديلة (خروج)' : 'عداد الخروج'}
            required
            value={form.odometer_out}
            onChange={(e) => patch({ odometer_out: e.target.value })}
          />
        ) : null}
        {action === 'return' || action === 'swap' ? (
          <NumberField
            label={action === 'swap' ? 'عداد العربية القديمة (عودة)' : 'عداد العودة'}
            required
            value={form.odometer_in}
            onChange={(e) => {
              const odo = e.target.value
              if (action === 'return' && selected) {
                const n = Number(odo)
                const preview = Number.isFinite(n) && odo !== ''
                  ? estimateReturnExcess({
                      odometerIn: n,
                      startsAt: selected.starts_at,
                      odometerOut: selected.odometer_out,
                      dailyKmAllowance: selected.frozen_daily_km_allowance,
                      excessKmRate: selected.frozen_excess_km_rate,
                      prepaidExcessKm: selected.prepaid_excess_km,
                      minDays: selected.frozen_min_days ?? selected.min_days,
                      kmBasis: selected.return_km_basis,
                    })
                  : null
                patch({
                  odometer_in: odo,
                  excess_km_amount: preview?.ok ? String(preview.totalFee) : '',
                })
                return
              }
              patch({ odometer_in: odo })
            }}
            hint={
              selected?.frozen_daily_km_allowance != null
                ? `المسموح ${formatNumber(selected.frozen_daily_km_allowance)} كم/يوم · الزيادة ${formatMoney(selected.frozen_excess_km_rate || 0)}/كم`
                : undefined
            }
          />
        ) : null}
        {excessPreview ? (
          <div
            className="rpm-due-banner"
            role="status"
            style={{
              gridColumn: '1 / -1',
              padding: '0.85rem 1rem',
              borderRadius: 'var(--radius-sm, 12px)',
              background: excessPreview.totalFee > 0
                ? 'var(--warning-soft)'
                : 'var(--success-soft, color-mix(in srgb, var(--success) 12%, var(--surface)))',
              color: excessPreview.totalFee > 0
                ? 'var(--warning-ink)'
                : 'var(--success-ink, var(--text))',
              border: excessPreview.totalFee > 0
                ? '1px solid color-mix(in srgb, var(--warning) 35%, var(--border))'
                : '1px solid color-mix(in srgb, var(--success, #16a34a) 28%, var(--border))',
              display: 'grid',
              gap: '0.35rem',
            }}
          >
            <strong>
              {excessPreview.totalFee > 0
                ? 'تقدير إجمالي رسوم كيلو الزيادة'
                : 'لا رسوم كيلو زيادة حسب الحساب'}
            </strong>
            <span className="muted" style={{ color: 'inherit', opacity: 0.9 }}>
              {excessPreviewHint(excessPreview)}
            </span>
            {excessPreview.ok ? (
              <span className="muted" style={{ color: 'inherit', opacity: 0.8, fontSize: '0.85rem' }}>
                المقطوع {formatNumber(excessPreview.drivenKm)} كم · المسموح {formatNumber(excessPreview.allowedKm)} كم
                {excessPreview.excessKm > 0
                  ? ` · الزيادة ${formatNumber(excessPreview.excessKm)} كم`
                  : ''}
                {excessPreview.prepaidKm > 0 ? ` · مسبق ${formatNumber(excessPreview.prepaidKm)} كم` : ''}
                {excessPreview.totalFee > 0
                  ? ` · المقترح إجمالي ${formatMoney(excessPreview.totalFee)}`
                  : ''}
              </span>
            ) : null}
          </div>
        ) : null}
        {action === 'return' && timing && timing.state !== 'on_time' ? (
          <div
            className="rpm-due-banner"
            role="status"
            style={{
              gridColumn: '1 / -1',
              padding: '0.85rem 1rem',
              borderRadius: 'var(--radius-sm, 12px)',
              border: '1px solid var(--border)',
              display: 'grid',
              gap: '0.25rem',
            }}
          >
            <strong>
              {timing.state === 'late'
                ? `استلام متأخر — مدة التأخير ${timing.label}`
                : `استلام مبكر — قبل النهاية المخططة (المتبقي ${timing.label})`}
            </strong>
            <span className="muted">
              النهاية المخططة {selected ? formatDateTime(selected.planned_ends_at) : ''} · وقت الاستلام الآن {formatDateTime(new Date().toISOString())}
              {timing.state === 'early' && handoverContract ? ' — إيجار المدة في الخانة التالية قابل للتعديل.' : ''}
            </span>
            {timing.state === 'late' && !handoverContract ? (
              <span className="muted">
                أيام التأخير تُضاف إلى مدة الإيجار فيُعاد حساب إجمالي العقد عند التأكيد — الأرقام بالأسفل قبل احتساب أيام التأخير.
              </span>
            ) : null}
          </div>
        ) : null}
        {action === 'return' && selected?.ledger ? (
          <div
            className="rpm-due-banner"
            role="status"
            style={{
              gridColumn: '1 / -1',
              padding: '0.85rem 1rem',
              borderRadius: 'var(--radius-sm, 12px)',
              border: '1px solid var(--border)',
              display: 'grid',
              gap: '0.25rem',
            }}
          >
            <strong>
              مدفوع سابقاً {formatMoney(selected.ledger.paid)} · متبقي {formatMoney(selected.ledger.balance)} · إجمالي العقد {formatMoney(selected.ledger.contract_total)}
            </strong>
            <span className="muted">
              {returnSurplus > 0
                ? `الإجمالي النهائي الجديد (${formatMoney(returnExpectedTotal)}) أقل من المدفوع (${formatMoney(selected.ledger.paid)}) ← فائض للعميل ${formatMoney(returnSurplus)}. حدّد بالأسفل: هل ردّيته للعميل الآن؟ أم يُرحَّل رصيداً دائناً للعميل.`
                : returnOwed > 0
                  ? `يتبقى على العميل ${formatMoney(returnOwed)} بعد الإيجار النهائي والرسوم الحالية${selected.balance_due_on && selected.ledger.balance > 0 ? ` · استحقاق المتبقي الأصلي ${formatDate(selected.balance_due_on)}` : ''}. حدّد بالأسفل: هل استلمته فعلاً عند الاستلام؟ أم سيظل مؤجلاً بتاريخ تحصيل.`
                  : 'مسدد بالكامل — لا يوجد متبقي ولا فائض على العميل.'}
            </span>
          </div>
        ) : null}
        {action === 'return' && handoverContract ? (
          <MoneyField
            label="إيجار المدة النهائي"
            value={form.period_rent_amount}
            onChange={(e) => {
              returnRentTouched.current = true
              patch({ period_rent_amount: e.target.value })
            }}
            hint={`إجمالي مبلغ العقد (${formatNumber(bookedDays)} يوم): ${formatMoney(frozenTotal)} — أيام الاستخدام: ${formatNumber(usageDays)} يوم. الرقم هنا هو إجمالي إيجار المدة النهائي؛ خليه زي ما هو (الإجمالي الكامل) أو نزّله لما يقابل أيام الاستخدام أو أي مبلغ تريده — مش لازم يكون مقابل أيام كاملة.`}
          />
        ) : null}
        {action === 'return' && returnSurplus > 0 ? (
          <div
            className="rpm-due-banner"
            role="status"
            style={{
              gridColumn: '1 / -1',
              padding: '0.9rem 1rem',
              borderRadius: 'var(--radius-sm, 12px)',
              background: 'var(--warning-soft)',
              color: 'var(--warning-ink)',
              border: '1px solid color-mix(in srgb, var(--warning) 40%, var(--border))',
              display: 'grid',
              gap: '0.55rem',
            }}
          >
            <strong>فائض للعميل {formatMoney(returnSurplus)} — كيف تم تسوية الفرق؟</strong>
            <span className="muted" style={{ color: 'inherit', opacity: 0.9 }}>
              العميل دفع {formatMoney(selected?.ledger?.paid || 0)} والإجمالي النهائي {formatMoney(returnExpectedTotal)} (فرق {formatMoney(returnSurplus)}).
            </span>
            <label style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', fontWeight: 700, cursor: 'pointer' }}>
              <input
                type="radio"
                name="surplus_action"
                checked={form.surplus_action !== 'credit'}
                onChange={() => patch({ surplus_action: 'refund' })}
              />
              رد الفائض للعميل الآن (يُسجَّل رد نقدي/تحويل على العقد ويُخصم من الحسابات)
            </label>
            <label style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', fontWeight: 700, cursor: 'pointer' }}>
              <input
                type="radio"
                name="surplus_action"
                checked={form.surplus_action === 'credit'}
                onChange={() => patch({ surplus_action: 'credit' })}
              />
              ترحيله رصيد دائن للعميل (يُخصم من عقد لاحق أو يُرد لاحقاً من العقد/ملف العميل)
            </label>
            {form.surplus_action !== 'credit' ? (
              <SelectField
                label="طريقة رد الفائض للعميل"
                options={[
                  { value: 'cash', label: 'نقدي' },
                  { value: 'card', label: 'بطاقة' },
                  { value: 'transfer', label: 'تحويل' },
                ]}
                value={form.surplus_payment_method}
                onChange={(e) => patch({ surplus_payment_method: e.target.value })}
              />
            ) : null}
            <span className="muted" style={{ color: 'inherit', opacity: 0.85, fontSize: '0.85rem' }}>
              {form.surplus_action !== 'credit'
                ? `النتيجة: صافي المدفوع على العقد = ${formatMoney(returnExpectedTotal)} · مردود للعميل ${formatMoney(returnSurplus)} · رصيد دائن 0 ج.م.`
                : `النتيجة: المدفوع يبقى ${formatMoney(selected?.ledger?.paid || 0)} · يُضاف ${formatMoney(returnSurplus)} لرصيد العميل الدائن.`}
            </span>
          </div>
        ) : null}
        {action === 'return' && handoverContract && timing?.state === 'late' ? (
          <MoneyField
            label="رسوم التأخير"
            value={form.late_fee_amount}
            onChange={(e) => patch({ late_fee_amount: e.target.value })}
            hint={`المقترح ${formatMoney(suggestedLateFee)} — مدة التأخير ${timing.label} · محاسبة ${formatNumber(timing.lateStartedDays)} يوم × ${formatMoney(selected?.frozen_daily_rate || 0)}. الرقم المكتوب هو النهائي؛ اكتب 0 لعدم التحصيل أو أي مبلغ أقل.`}
          />
        ) : null}
        {action === 'return' ? (
          <MoneyField
            label="إجمالي رسوم كيلو الزيادة"
            value={form.excess_km_amount}
            onChange={(e) => patch({ excess_km_amount: e.target.value })}
            hint="الرقم هنا إجمالي رسوم زيادة الكيلومترات النهائي — إن عُدّل فهو المعتمد وحده ولا تُضاف إليه الباقة المسبقة مرة ثانية."
          />
        ) : null}
        {action === 'return' && (selected?.open_violations_total ?? 0) > 0 ? (
          <div
            className="rpm-due-banner"
            role="status"
            style={{
              padding: '0.85rem 1rem',
              borderRadius: 'var(--radius-sm, 12px)',
              background: 'var(--warning-soft)',
              color: 'var(--warning-ink)',
              border: '1px solid color-mix(in srgb, var(--warning) 35%, var(--border))',
              display: 'grid',
              gap: '0.35rem',
            }}
          >
            <strong>مبلغ مطلوب · مخالفات مفتوحة</strong>
            <span style={{ fontSize: '1.15rem', fontWeight: 800 }}>{formatMoney(selected?.open_violations_total ?? 0)}</span>
            <span className="muted" style={{ color: 'inherit', opacity: 0.85 }}>للمتابعة التشغيلية</span>
            {(selected?.open_violations?.length ?? 0) > 0 ? (
              <ul style={{ margin: 0, paddingInlineStart: '1.1rem' }}>
                {(selected?.open_violations || []).map((v) => (
                  <li key={v.id}>
                    {formatMoney(v.amount)}
                    {v.occurred_at ? ` · ${formatDate(v.occurred_at)}` : ''}
                    {v.created_by_name ? ` · رفعها ${v.created_by_name}` : ''}
                  </li>
                ))}
              </ul>
            ) : (selected?.open_violations_count ?? 0) > 0 ? (
              <span>{selected?.open_violations_count} مخالفة مفتوحة على هذا الحجز</span>
            ) : null}
          </div>
        ) : null}
        {action === 'return' || action === 'swap' ? (
          <MoneyField label="رسوم أضرار" value={form.damage_fee} onChange={(e) => patch({ damage_fee: e.target.value })} />
        ) : null}
        {action === 'return' || action === 'swap' ? (
          <>
            <TextField label="موضع الضرر (إن وُجد)" value={form.damage_position} onChange={(e) => patch({ damage_position: e.target.value })} />
            <TextAreaField label="وصف الضرر" value={form.damage_description} onChange={(e) => patch({ damage_description: e.target.value })} />
            <MediaUpload
              label="صورة / فيديو الضرر"
              value={form.damage_photo_path || null}
              collection="inspection_damage"
              purpose="damage"
              accept="both"
              attachableType="contract"
              attachableId={selected?.id}
              onChange={(path) => patch({ damage_photo_path: path || '' })}
              hint="اختياري — يُحفظ محلياً مع سجل الفحص"
            />
          </>
        ) : null}
        {action === 'return' && returnOwed > 0 ? (
          <div
            className="rpm-due-banner"
            role="status"
            style={{
              gridColumn: '1 / -1',
              padding: '0.85rem 1rem',
              borderRadius: 'var(--radius-sm, 12px)',
              border: '1px solid var(--border)',
              display: 'grid',
              gap: '0.5rem',
            }}
          >
            <strong>المبلغ المتبقي على العميل {formatMoney(returnOwed)}</strong>
            <span className="muted">هل استلمت هذا المبلغ فعلاً عند الاستلام؟ (الأغلب نعم — حدّد طريقه إن استلمته، أو تاريخه إن سيظل مؤجلاً.)</span>
            <label style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', fontWeight: 700 }}>
              <input
                type="checkbox"
                checked={form.remaining_collected === '1'}
                onChange={(e) => patch({ remaining_collected: e.target.checked ? '1' : '0' })}
              />
              استلمته بالفعل
            </label>
            {form.remaining_collected === '1' ? (
              <SelectField
                label="طريقة تحصيل المتبقي"
                options={[
                  { value: 'cash', label: 'نقدي' },
                  { value: 'card', label: 'بطاقة' },
                  { value: 'transfer', label: 'تحويل' },
                ]}
                value={form.remaining_payment_method}
                onChange={(e) => patch({ remaining_payment_method: e.target.value })}
              />
            ) : (
              <DateField
                label="تاريخ تحصيل المتبقي"
                required
                value={form.balance_due_on}
                onChange={(e) => patch({ balance_due_on: e.target.value })}
                hint="سيظل المبلغ مطلوباً بهذا التاريخ ولا يُسجَّل كمحصّل."
              />
            )}
          </div>
        ) : null}
        {action === 'handover' || action === 'return' || action === 'swap' ? (
          <TextAreaField label="ملاحظات الفحص" value={form.notes} onChange={(e) => patch({ notes: e.target.value })} />
        ) : null}
        {action === 'handover' ? (
          <>
            {selected?.ledger ? (
              <div
                className="rpm-due-banner"
                role="status"
                style={{
                  gridColumn: '1 / -1',
                  padding: '0.85rem 1rem',
                  borderRadius: 'var(--radius-sm, 12px)',
                  border: '1px solid var(--border)',
                  display: 'grid',
                  gap: '0.25rem',
                }}
              >
                <strong>
                  مدفوع سابقاً {formatMoney(selected.ledger.paid)} · متبقي {formatMoney(selected.ledger.balance)} · إجمالي العقد {formatMoney(selected.ledger.contract_total)}
                </strong>
                <span className="muted">
                  {selected.ledger.balance > 0
                    ? `المتبقي هو ما يمكن تحصيله الآن (يشمل أي تمديد غير محصّل)${selected.balance_due_on ? ` · استحقاق ${formatDate(selected.balance_due_on)}` : ''} — إجمالي العقد للتوضيح فقط.`
                    : 'مسدد بالكامل — لا يوجد متبقي.'}
                </span>
              </div>
            ) : null}
            <MoneyField
              label="دفعة عند التسليم"
              value={form.payment_amount}
              onChange={(e) => patch({ payment_amount: e.target.value })}
              hint={selected?.ledger
                ? `المتبقي على العميل ${formatMoney(selected.ledger.balance)} — إجمالي العقد ${formatMoney(selected.ledger.contract_total)} (مدفوع منه ${formatMoney(selected.ledger.paid)})`
                : `يمكن دفع جزء من الإيجار — تقدير العقد ${formatMoney(estimatedTotal)}`}
            />
            <SelectField
              label="طريقة الدفعة"
              options={[
                { value: 'cash', label: 'نقدي' },
                { value: 'card', label: 'بطاقة' },
                { value: 'transfer', label: 'تحويل' },
              ]}
              value={form.payment_method}
              onChange={(e) => patch({ payment_method: e.target.value })}
            />
            {Number(form.payment_amount || 0) > 0 && Number(form.payment_amount || 0) < (selected?.ledger?.balance ?? estimatedTotal) ? (
              <DateField
                label="تاريخ تحصيل باقي المبلغ"
                required
                value={form.balance_due_on}
                onChange={(e) => patch({ balance_due_on: e.target.value })}
                hint="إشعار قبل الموعد بيومين حتى اكتمال السداد"
              />
            ) : null}
          </>
        ) : null}
        {action === 'collect' ? (
          <>
            <p className="muted">
              المتبقي الحالي: {formatMoney(selected?.ledger?.balance || 0)}
              {selected?.balance_due_on ? ` · استحقاق ${formatDate(selected.balance_due_on)}` : ''}
            </p>
            <MoneyField
              label="المبلغ المحصّل الآن"
              required
              value={form.payment_amount}
              onChange={(e) => patch({ payment_amount: e.target.value })}
            />
            <SelectField
              label="طريقة التحصيل"
              options={[
                { value: 'cash', label: 'نقدي' },
                { value: 'card', label: 'بطاقة' },
                { value: 'transfer', label: 'تحويل' },
              ]}
              value={form.payment_method}
              onChange={(e) => patch({ payment_method: e.target.value })}
            />
            {Number(form.payment_amount || 0) > 0
              && Number(form.payment_amount || 0) < (selected?.ledger?.balance || 0) ? (
                <DateField
                  label="تاريخ تحصيل الباقي التالي"
                  required
                  value={form.balance_due_on}
                  onChange={(e) => patch({ balance_due_on: e.target.value })}
                  hint="يُحدَّث موعد الاستحقاق ويُعاد التنبيه قبلها بيومين"
                />
              ) : (
                <p className="muted">إن سدّدت المتبقي بالكامل يُغلق التنبيه تلقائياً.</p>
              )}
            <TextAreaField label="ملاحظة" value={form.notes} onChange={(e) => patch({ notes: e.target.value })} />
          </>
        ) : null}
        {action === 'cancel' ? (
          <TextAreaField label="سبب الإلغاء" required value={form.reason} onChange={(e) => patch({ reason: e.target.value })} />
        ) : null}
        {action === 'extend' && selected ? (
          <>
            <NumberField
              label="مدة التمديد (أيام)"
              required
              value={form.extension_days}
              onChange={(e) => patchExtensionDays(e.target.value)}
              hint={
                extendPreview.newEnd
                  ? `النهاية الحالية ${formatDate(selected.planned_ends_at)} → ${formatDateTime(extendPreview.newEnd)} · إجمالي ${extendPreview.newDays} يوماً`
                  : `النهاية الحالية ${formatDate(selected.planned_ends_at)}`
              }
            />
            {extendPreview.newDays > 0 ? (
              <MoneyField
                label="إيجار مدة التمديد"
                required
                value={periodRentValue}
                onChange={(e) => patch({ period_rent: e.target.value })}
                hint={extendPriceHint(
                  extendPreview.basis,
                  extensionDaysNum,
                  extendPreview.unit,
                  extendPreview.previousRent,
                  Number(periodRentValue || 0),
                )}
              />
            ) : (
              <p className="muted" style={{ gridColumn: '1 / -1', margin: 0 }}>
                أدخل عدد أيام التمديد لعرض إيجار مدة التمديد فقط تلقائياً.
              </p>
            )}
            {extendPreview.newDays > 0 && Number(periodRentValue || 0) > 0 ? (
              <>
                <div
                  className="rpm-due-banner"
                  role="status"
                  style={{
                    gridColumn: '1 / -1',
                    padding: '0.85rem 1rem',
                    borderRadius: 'var(--radius-sm, 12px)',
                    border: '1px solid var(--border)',
                    display: 'grid',
                    gap: '0.25rem',
                  }}
                >
                  <strong>
                    إجمالي مبلغ العقد بعد التمديد: {formatMoney(extendPreview.previousRent + Math.round(Number(periodRentValue || 0)))}
                  </strong>
                  <span className="muted">
                    السابق {formatMoney(extendPreview.previousRent)} + تمديد {formatMoney(Math.round(Number(periodRentValue || 0)))} = الإجمالي الجديد.
                  </span>
                </div>
                <MoneyField
                  label="المحصّل عند التمديد"
                  value={form.payment_amount}
                  onChange={(e) => patch({ payment_amount: e.target.value })}
                  hint="اتركه 0 إن لم يُحصَّل شيء بعد؛ يُسجَّل دفعة في حساب العقد."
                />
                <SelectField
                  label="طريقة التحصيل"
                  options={[
                    { value: 'cash', label: 'نقدي' },
                    { value: 'card', label: 'بطاقة' },
                    { value: 'transfer', label: 'تحويل' },
                  ]}
                  value={form.payment_method}
                  onChange={(e) => patch({ payment_method: e.target.value })}
                />
                {Number(form.payment_amount || 0) > 0 && Number(form.payment_amount || 0) < Math.round(Number(periodRentValue || 0)) ? (
                  <DateField
                    label="تاريخ تحصيل باقي مبلغ التمديد"
                    required
                    value={form.balance_due_on}
                    onChange={(e) => patch({ balance_due_on: e.target.value })}
                    hint="إشعار قبل الموعد بيومين حتى اكتمال السداد"
                  />
                ) : null}
              </>
            ) : null}
          </>
        ) : null}
        {action === 'swap' ? (
          <SelectField
            label="العربية البديلة"
            required
            options={vehicles
              .filter((v) => v.id !== selected?.vehicle_id)
              .map((v) => vehicleSelectOption(v))}
            value={form.replacement_vehicle_id}
            onChange={(e) => patch({ replacement_vehicle_id: e.target.value })}
          />
        ) : null}
        {action === 'deposit' || action === 'refund' ? (
          <>
            <SelectField
              label={action === 'refund' ? 'طريقة الرد' : 'طريقة التحصيل'}
              required
              options={[
                { value: 'cash', label: 'نقدي' },
                { value: 'card', label: 'بطاقة' },
                { value: 'transfer', label: 'تحويل' },
              ]}
              value={form.method}
              onChange={(e) => patch({ method: e.target.value })}
            />
            <TextField label="رقم الإيصال" required value={form.receipt_number} onChange={(e) => patch({ receipt_number: e.target.value })} />
            {action === 'deposit' ? (
              <p className="muted">
                المبلغ: {formatDepositAmount(selected?.frozen_agreed_deposit || 0, selected?.frozen_deposit_currency)} (خارج إجمالي العقد)
              </p>
            ) : null}
          </>
        ) : null}
        {action === 'deduct' ? (
          <>
            <MoneyField label="مبلغ الخصم" required value={form.deduct_amount} onChange={(e) => patch({ deduct_amount: e.target.value })} />
            <TextAreaField label="سبب الخصم" required value={form.deduct_reason} onChange={(e) => patch({ deduct_reason: e.target.value })} />
          </>
        ) : null}
      </div>
    </Sheet>
  )
}
