import { useCallback, useEffect, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { api, type ApiError } from '@/shared/api/client'
import { DEFAULT_DEPOSIT_CURRENCY, formatDate, formatDateTime, formatDepositAmount, formatMoney, formatNumber } from '@/shared/lib/format'
import { useAuth } from '@/shared/auth/AuthContext'
import {
  Button, BackNavButton, StatusPill, MetricCardGrid, DetailList, SkeletonBlock, ErrorState, EmptyState,
  RentalProgressBar, IconCash, IconWallet, IconClipboard, IconKey, IconAlert, IconTrash, PhoneActions,
  Sheet, SwitchField, TextAreaField, TextField, NumberField, MoneyField, SelectField, VehicleThumb, useToast,
} from '@/shared/ui'
import {
  DepositBadge, inspectionTypeLabel, statusLabel, timelineLabel, type Contract,
} from '@/shared/contracts/contractModel'
import { ContractActionsBar } from '@/shared/contracts/ContractActionsBar'
import { ContractActionSheet } from '@/shared/contracts/ContractActionSheet'
import { useContractLifecycle } from '@/shared/contracts/useContractLifecycle'
import { useContractPrint } from '@/shared/contracts/ContractPrintSheet'
import { shareContractInvoiceWhatsApp } from '@/shared/contracts/shareContractInvoice'
import { estimateReturnExcess, excessPreviewHint } from '@/shared/contracts/returnExcessPreview'
import { isHandoverBasis, returnTiming, startedUsageDays } from '@/shared/contracts/contractTiming'
import './pages.css'
import './ContractDetailPage.css'

function priceEditDays(row: Contract): number {
  const approved = Number(row.approved_days || 0)
  if (approved > 0) return approved
  const booked = Number(row.booked_days || 0)
  if (booked > 0) return booked
  const start = new Date(row.starts_at).getTime()
  const endSource = row.status === 'completed' && row.actual_ends_at ? row.actual_ends_at : row.planned_ends_at
  const end = new Date(endSource).getTime()
  if (!Number.isFinite(start) || !Number.isFinite(end) || end <= start) return 0
  if (row.rental_day_basis === 'calendar_inclusive') {
    const startDay = new Date(row.starts_at)
    const endDay = new Date(endSource)
    startDay.setHours(0, 0, 0, 0)
    endDay.setHours(0, 0, 0, 0)
    return Math.max(1, Math.round((endDay.getTime() - startDay.getTime()) / 86_400_000) + 1)
  }
  if (row.rental_day_basis === 'handover_24h') {
    return Math.max(1, Math.ceil(((end - start) / 1000 - 3600) / 86_400))
  }
  return Math.max(1, Math.floor((end - start) / 86_400_000))
}

function priceEditTier(row: Contract): 'daily' | 'half_monthly' | 'monthly' {
  if (row.rent_basis === 'half_monthly' || row.rent_basis === 'weekly') return 'half_monthly'
  if (row.rent_basis === 'monthly') return 'monthly'
  return 'daily'
}

function unitRateFromPeriodRent(days: number, tier: 'daily' | 'half_monthly' | 'monthly', periodRent: number): number {
  if (days < 1 || periodRent < 1) return 0
  if (tier === 'half_monthly') return Math.max(1, Math.round((periodRent * 15) / days))
  if (tier === 'monthly') return Math.max(1, Math.round((periodRent * 30) / days))
  return Math.max(1, Math.round(periodRent / days))
}

function tierBasisHint(tier: 'daily' | 'half_monthly' | 'monthly', unitRate: number, days: number): string {
  if (tier === 'half_monthly') {
    return `لمدة ${days} يوم (شريحة نص شهري) · محسوب من سعر نص الشهر ${unitRate} · يوم الزيادة = ÷ 15`
  }
  if (tier === 'monthly') {
    return `لمدة ${days} يوم (شريحة شهري) · محسوب من السعر الشهري ${unitRate} · يوم الزيادة = ÷ 30`
  }
  return `لمدة ${days} يوم · محسوب من سعر اليوم ${unitRate}`
}

const relationLabel: Record<string, string> = {
  extended_from: 'مُمدَّد منه',
  swapped_from: 'مُبدَّل منه',
  extension: 'عقد تمديد',
  swap: 'عقد تبديل',
}

export function ContractDetailPage() {
  const { id } = useParams()
  const navigate = useNavigate()
  const { isIntegrator, can } = useAuth()
  const toast = useToast()
  const contractId = Number(id)
  const [row, setRow] = useState<Contract | null>(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [vehicleValueOpen, setVehicleValueOpen] = useState(false)
  const [includeVehicleValue, setIncludeVehicleValue] = useState(false)
  const [vehicleValueText, setVehicleValueText] = useState('')
  const [vehicleValueError, setVehicleValueError] = useState('')
  const [savingVehicleValue, setSavingVehicleValue] = useState(false)
  const [correctOpen, setCorrectOpen] = useState(false)
  const [correctOdo, setCorrectOdo] = useState('')
  const [correctExcess, setCorrectExcess] = useState('')
  const [correctNotes, setCorrectNotes] = useState('')
  const [correctSaving, setCorrectSaving] = useState(false)
  const [autoLateOpen, setAutoLateOpen] = useState(false)
  const [autoLatePreview, setAutoLatePreview] = useState<{
    old_final_total: number
    new_final_total: number
    removed_auto_late_fee: number
    days_deflated: boolean
    old_approved_days: number
    new_approved_days: number
    delta_final: number
  } | null>(null)
  const [autoLateSurplus, setAutoLateSurplus] = useState<'credit' | 'refund'>('credit')
  const [autoLateSaving, setAutoLateSaving] = useState(false)
  const [autoLateLoading, setAutoLateLoading] = useState(false)
  const [refundOpen, setRefundOpen] = useState(false)
  const [refundAmount, setRefundAmount] = useState('')
  const [refundMethod, setRefundMethod] = useState('cash')
  const [refundNotes, setRefundNotes] = useState('')
  const [refundSaving, setRefundSaving] = useState(false)
  const [priceOpen, setPriceOpen] = useState(false)
  const [priceSaving, setPriceSaving] = useState(false)
  const [priceForm, setPriceForm] = useState({
    daily_rate: '',
    half_monthly_rate: '',
    monthly_rate: '',
    period_rent_amount: '',
    daily_km_allowance: '',
    excess_km_rate: '',
    deposit: '',
    deposit_currency: '',
    prepaid_excess_km: '',
    has_delivery_service: false,
    delivery_service_fee: '',
    delivery_service_notes: '',
    notes: '',
  })

  const load = useCallback(async () => {
    if (!Number.isFinite(contractId) || contractId <= 0) {
      setError('معرّف العقد غير صالح.')
      setLoading(false)
      return
    }
    setLoading(true)
    setError('')
    try {
      const res = await api<{ data: Contract }>(`/contracts/${contractId}`)
      setRow(res.data)
    } catch (e) {
      setError((e as ApiError).message)
    } finally {
      setLoading(false)
    }
  }, [contractId])

  useEffect(() => { void load() }, [load])

  const life = useContractLifecycle(() => void load())
  const { openPrint, printSheet } = useContractPrint()

  async function shareInvoice(contract: Contract) {
    const result = await shareContractInvoiceWhatsApp({
      contractId: contract.id,
      phone: contract.customer?.phone,
    })
    if (result.ok) {
      toast.success('تم فتح واتساب بالفاتورة مع رابط يفتح بدون تسجيل دخول.')
    } else {
      toast.error(result.error)
    }
  }

  if (loading && !row) return <div className="cd"><SkeletonBlock rows={10} /></div>
  if (error || !row) {
    return (
      <div className="cd">
        <ErrorState
          title="تعذّر تحميل العقد"
          description={error || 'لا توجد بيانات'}
          action={
            <div className="rpm-actions-row">
              <BackNavButton to="/bookings" label="رجوع للعقود" />
              <Button onClick={() => void load()}>إعادة المحاولة</Button>
            </div>
          }
        />
      </div>
    )
  }

  const vehicleLabel = row.vehicle ? `${row.vehicle.brand} ${row.vehicle.model} · ${row.vehicle.plate}` : '—'
  const vehicleWithPhoto = row.vehicle ? (
    <span className="rpm-vehicle-inline">
      <VehicleThumb
        url={row.vehicle.primary_photo_url}
        alt={`${row.vehicle.brand} ${row.vehicle.model}`}
        size="md"
      />
      <span>{vehicleLabel}</span>
    </span>
  ) : '—'
  const catalogDaily = row.vehicle?.daily_rate != null ? Number(row.vehicle.daily_rate) : null
  const frozenDaily = Number(row.frozen_daily_rate || 0)
  const dailyRateAdjusted = catalogDaily != null && catalogDaily > 0 && frozenDaily > 0 && frozenDaily !== catalogDaily
  const ledger = row.ledger
  const settlement = row.settlement ?? null
  const creditMovements = row.credit_movements ?? []
  const inspections = row.inspections ?? []
  const payments = row.payments ?? []
  const documents = row.documents ?? []
  const related = row.related ?? []
  const extensions = row.extension_history ?? []
  const timeline = row.timeline ?? []
  const canEditContract = isIntegrator && row.status !== 'cancelled'
  const canEditVehicleValue = canEditContract
    && (row.status === 'pending' || row.status === 'approved')
  const canCorrectReturn = isIntegrator && row.status === 'completed'
  const canCorrectAutoLate = isIntegrator && row.status === 'completed'
  const canRefundCredit = can('payments.create')
  const canEditPricing = canEditContract

  async function openAutoLateCorrection() {
    if (!row) return
    setAutoLateLoading(true)
    setAutoLatePreview(null)
    setAutoLateSurplus('credit')
    setAutoLateOpen(true)
    try {
      const res = await api<{ data: NonNullable<typeof autoLatePreview> }>(
        `/contracts/${row.id}/correct-auto-late?dry_run=1`,
        { method: 'POST', json: { dry_run: true } },
      )
      setAutoLatePreview(res.data)
    } catch (e) {
      toast.error((e as ApiError).message || 'العقد لا يطابق نمط التأخير التلقائي.')
      setAutoLateOpen(false)
    } finally {
      setAutoLateLoading(false)
    }
  }

  async function applyAutoLateCorrection() {
    if (!row || !autoLatePreview) return
    setAutoLateSaving(true)
    try {
      await api(`/contracts/${row.id}/correct-auto-late`, {
        method: 'POST',
        json: { surplus_action: autoLateSurplus },
      })
      toast.success('تم تصحيح رسوم/أيام التأخير التلقائية.')
      setAutoLateOpen(false)
      await load()
    } catch (e) {
      toast.error((e as ApiError).message || 'تعذّر التصحيح.')
    } finally {
      setAutoLateSaving(false)
    }
  }

  function openRefundCredit() {
    if (!settlement || settlement.refundable_credit <= 0) return
    setRefundAmount(String(settlement.refundable_credit))
    setRefundMethod('cash')
    setRefundNotes(`رد فائض إنهاء مبكر للعقد ${row?.number || ''}`)
    setRefundOpen(true)
  }

  async function submitRefundCredit() {
    if (!row?.customer?.id) return
    const amt = Math.round(Number(refundAmount || 0))
    if (!Number.isFinite(amt) || amt <= 0) {
      toast.error('أدخل مبلغاً صحيحاً أكبر من صفر.')
      return
    }
    setRefundSaving(true)
    try {
      const res = await api<{ message?: string }>(`/customers/${row.customer.id}/refund-credit`, {
        method: 'POST',
        json: {
          amount: amt,
          method: refundMethod,
          contract_id: row.id,
          notes: refundNotes.trim() || undefined,
        },
      })
      toast.success(res.message || 'تم رد الفائض للعميل وتسجيل الحركة في الحسابات.')
      setRefundOpen(false)
      await load()
    } catch (e) {
      toast.error((e as ApiError).message)
    } finally {
      setRefundSaving(false)
    }
  }
  const handoverBasis = isHandoverBasis(row.rental_day_basis)
  const handedOver = row.status === 'active' || row.status === 'completed'
  const returnBanner = (() => {
    if (row.status === 'completed' && row.actual_ends_at) {
      const t = returnTiming(row.planned_ends_at, row.actual_ends_at)
      if (!t || t.state === 'on_time') {
        return { tone: 'ok', title: 'تم الاستلام في الموعد', detail: `وقت الاستلام ${formatDateTime(row.actual_ends_at)}` }
      }
      const base = `النهاية المخططة ${formatDateTime(row.planned_ends_at)} · وقت الاستلام الفعلي ${formatDateTime(row.actual_ends_at)}`
      return t.state === 'early'
        ? { tone: 'ok', title: `استلام مبكر — قبل الموعد المخطط (المتبقي ${t.label})`, detail: base }
        : {
            tone: 'late',
            title: `استلام متأخر — مدة التأخير ${t.label}`,
            detail: `${base}${(row.late_fee_amount ?? 0) > 0 ? ` · رسوم التأخير المعتمدة ${formatMoney(row.late_fee_amount || 0)}` : ''}`,
          }
    }
    if (row.status === 'active') {
      const t = returnTiming(row.planned_ends_at, null)
      if (t?.state === 'late') {
        return {
          tone: 'late',
          title: `متأخر عن موعد الاستلام — مدة التأخير ${t.label}`,
          detail: `النهاية المخططة ${formatDateTime(row.planned_ends_at)} — عند الاستلام تُحدَّد رسوم التأخير يدوياً.`,
        }
      }
    }
    return null
  })()

  async function saveCorrectReturn() {
    if (!row) return
    setCorrectSaving(true)
    try {
      const payload: { odometer_in?: number; excess_km_amount?: number; notes?: string } = {}
      if (correctOdo !== '') payload.odometer_in = Math.max(0, Math.round(Number(correctOdo) || 0))
      // الحقل ظاهر دائماً؛ إرسال المبلغ المعروض (بما فيه 0). فارغ فقط = إعادة حساب من العداد في الـAPI.
      if (correctExcess.trim() !== '') {
        payload.excess_km_amount = Math.max(0, Math.round(Number(correctExcess) || 0))
      }
      if (correctNotes.trim()) payload.notes = correctNotes.trim()
      if (payload.odometer_in === undefined && payload.excess_km_amount === undefined) {
        toast.error('أدخل عداد العودة أو مبلغ رسوم الزيادة.')
        return
      }
      await api(`/contracts/${row.id}/correct-return`, { method: 'POST', json: payload })
      toast.success('تم تصحيح الاستلام ورسوم كم الزيادة.')
      setCorrectOpen(false)
      await load()
    } catch (e) {
      toast.error((e as ApiError).message || 'تعذّر التصحيح.')
    } finally {
      setCorrectSaving(false)
    }
  }

  async function savePricing() {
    if (!row) return
    setPriceSaving(true)
    try {
      await api(`/contracts/${row.id}/pricing`, {
        method: 'POST',
        json: {
          daily_rate: Math.max(0, Math.round(Number(priceForm.daily_rate) || 0)),
          half_monthly_rate: priceForm.half_monthly_rate === '' ? null : Math.max(0, Math.round(Number(priceForm.half_monthly_rate) || 0)),
          monthly_rate: priceForm.monthly_rate === '' ? null : Math.max(0, Math.round(Number(priceForm.monthly_rate) || 0)),
          period_rent_amount: priceForm.period_rent_amount === '' ? null : Math.max(0, Math.round(Number(priceForm.period_rent_amount) || 0)),
          daily_km_allowance: Math.max(0, Math.round(Number(priceForm.daily_km_allowance) || 0)),
          excess_km_rate: Math.max(0, Math.round(Number(priceForm.excess_km_rate) || 0)),
          deposit: Math.max(0, Math.round(Number(priceForm.deposit) || 0)),
          deposit_currency: priceForm.deposit_currency.trim() || null,
          prepaid_excess_km: Math.max(0, Math.round(Number(priceForm.prepaid_excess_km) || 0)),
          has_delivery_service: priceForm.has_delivery_service,
          delivery_service_fee: priceForm.has_delivery_service ? Math.max(0, Math.round(Number(priceForm.delivery_service_fee) || 0)) : 0,
          delivery_service_notes: priceForm.has_delivery_service ? priceForm.delivery_service_notes.trim() || null : null,
          notes: priceForm.notes.trim() || null,
        },
      })
      toast.success('تم تعديل الأسعار وتحديث الحسابات.')
      setPriceOpen(false)
      await load()
    } catch (e) {
      toast.error((e as ApiError).message || 'تعذّر تعديل الأسعار.')
    } finally {
      setPriceSaving(false)
    }
  }

  async function saveVehicleValue() {
    if (!row) return
    if (includeVehicleValue && !vehicleValueText.trim()) {
      setVehicleValueError('اكتب نص ثمن العربية عند تفعيل الالتزام')
      return
    }
    setSavingVehicleValue(true)
    setVehicleValueError('')
    try {
      const res = await api<{ data: Contract }>(`/contracts/${row.id}/vehicle-value`, {
        method: 'POST',
        json: {
          include_vehicle_value_obligation: includeVehicleValue,
          vehicle_value_text: includeVehicleValue ? vehicleValueText.trim() : null,
        },
      })
      setRow(res.data)
      setVehicleValueOpen(false)
      toast.success('تم تحديث التزام ثمن العربية')
      void load()
    } catch (e) {
      setVehicleValueError((e as ApiError).message)
      toast.error((e as ApiError).message)
    } finally {
      setSavingVehicleValue(false)
    }
  }

  const balanceDue = Number(ledger?.balance ?? 0)
  const actualUsageDays = handoverBasis && row.status === 'active'
    ? startedUsageDays(row.starts_at, Math.max(1, row.approved_days ?? row.booked_days ?? 1), row.planned_ends_at)
    : null

  return (
    <div className="cd">
      <header className="cd-hero">
        <div className="cd-hero__top">
          <BackNavButton to="/bookings" label="رجوع للعقود" />
          {isIntegrator ? (
            <button
              type="button"
              className="rpm-icon-btn cd-hero__delete"
              aria-label="حذف"
              title="حذف"
              onClick={() => {
                void life.softDelete(row.id).then((ok) => {
                  if (ok) navigate('/bookings', { replace: true })
                })
              }}
            >
              <IconTrash size={16} />
            </button>
          ) : null}
        </div>
        <div className="cd-identity">
          <div className="cd-identity__pills">
            <StatusPill status={row.status} label={statusLabel[row.status] || row.status} />
            <DepositBadge
              deposit={row.deposit}
              agreedAmount={row.frozen_agreed_deposit}
              currency={row.frozen_deposit_currency}
            />
            <span className="cd-code">{row.number}</span>
          </div>
          <div className="cd-identity__who">
            <div className="cd-identity__who-row">
              <h1>{row.customer?.full_name || 'عقد'}</h1>
              {row.customer?.phone ? (
                <PhoneActions phone={row.customer.phone} name={row.customer.full_name} compact />
              ) : null}
            </div>
            <p className="cd-identity__vehicle">{vehicleWithPhoto}</p>
          </div>
          <div className={`cd-identity__progress${balanceDue > 0 ? ' has-deferred' : ''}`}>
            <RentalProgressBar progress={row.progress} />
            {balanceDue > 0 ? (
              <div className={`cd-deferred${!row.balance_due_on ? ' is-missing-due' : ''}`}>
                <span className="cd-deferred__label">المتبقي على العميل</span>
                <strong className="cd-deferred__amount tabular-nums">{formatMoney(balanceDue)}</strong>
                {row.balance_due_on ? (
                  <span className="cd-deferred__due muted">تحصيل بتاريخ {formatDate(row.balance_due_on)}</span>
                ) : (
                  <span className="cd-deferred__due cd-deferred__due--warn">بدون تاريخ تحصيل — حدّد موعداً</span>
                )}
              </div>
            ) : null}
          </div>
        </div>
        <ContractActionsBar
          contract={row}
          onApprove={() => void life.approve(row.id)}
          onAction={(kind) => void life.openAction(kind, row)}
          onPrint={(kind = 'contract') => openPrint(row.id, kind)}
          onShareInvoice={() => void shareInvoice(row)}
          onEdit={canEditPricing ? () => {
            setPriceForm({
              daily_rate: String(row.frozen_daily_rate ?? ''),
              half_monthly_rate: String(row.frozen_half_monthly_rate ?? ''),
              monthly_rate: String(row.frozen_monthly_rate ?? ''),
              period_rent_amount: String(row.display_period_rent ?? row.period_rent ?? ''),
              daily_km_allowance: String(row.frozen_daily_km_allowance ?? ''),
              excess_km_rate: String(row.frozen_excess_km_rate ?? ''),
              deposit: String(row.frozen_agreed_deposit ?? ''),
              deposit_currency: String(row.frozen_deposit_currency || DEFAULT_DEPOSIT_CURRENCY),
              prepaid_excess_km: String(row.prepaid_excess_km ?? 0),
              has_delivery_service: Boolean(row.has_delivery_service),
              delivery_service_fee: String(row.delivery_service_fee ?? ''),
              delivery_service_notes: String(row.delivery_service_notes ?? ''),
              notes: String(row.notes ?? ''),
            })
            setPriceOpen(true)
          } : undefined}
        />
      </header>
      {printSheet}

      <MetricCardGrid
        className="cd-metrics"
        label="ملخص مالي"
        mobile="wrap"
        items={[
          {
            id: 'rate',
            label: row.rent_basis === 'half_monthly' || row.rent_basis === 'weekly'
              ? 'سعر نص الشهر (١٥ يوماً)'
              : row.rent_basis === 'monthly'
                ? 'السعر الشهري (٣٠ يوماً)'
                : 'السعر اليومي',
            value: row.rent_basis === 'half_monthly' || row.rent_basis === 'weekly'
              ? (row.frozen_half_monthly_rate ?? row.frozen_daily_rate)
              : row.rent_basis === 'monthly'
                ? (row.frozen_monthly_rate ?? row.frozen_daily_rate)
                : row.frozen_daily_rate,
            format: 'money',
            icon: <IconCash size={16} />,
            tone: dailyRateAdjusted ? 'warning' : undefined,
            hint: dailyRateAdjusted
              ? `سعر اليوم المثبّت معدّل: ${formatMoney(frozenDaily)} (العربية ${formatMoney(catalogDaily!)})`
              : row.rent_basis === 'half_monthly' || row.rent_basis === 'weekly'
                ? 'أيام الزيادة = نص الشهر ÷ 15'
                : row.rent_basis === 'monthly'
                  ? 'أيام الزيادة = الشهري ÷ 30'
                  : 'الشريحة حسب المدة: ١–١٠ يومي · ١١–٢٠ نص شهري · ٢١+ شهري',
          },
          { id: 'deposit', label: 'تأمين محتجز', value: ledger?.deposit_held ?? 0, format: 'money', tone: 'info', icon: <IconWallet size={16} /> },
          {
            id: 'total',
            label: 'إجمالي العقد',
            value: ledger?.contract_total ?? row.final_total ?? 0,
            format: 'money',
            tone: (settlement?.rent_reduction ?? 0) > 0 ? 'info' : undefined,
            icon: <IconClipboard size={16} />,
            hint: (settlement?.rent_reduction ?? 0) > 0
              ? `الأصلي ${formatMoney(settlement!.original_total)} · تخفيض استلام مبكر −${formatMoney(settlement!.rent_reduction)}`
              : undefined,
          },
          {
            id: 'balance',
            label: (ledger?.surplus ?? 0) > 0 ? 'فائض للعميل' : 'المتبقي على العميل',
            value: (ledger?.surplus ?? 0) > 0 ? (ledger?.surplus ?? 0) : (ledger?.balance ?? 0),
            format: 'money',
            tone: (ledger?.surplus ?? 0) > 0 ? 'info' : (ledger?.balance ?? 0) > 0 ? 'warning' : 'success',
            icon: <IconKey size={16} />,
            hint: ledger
              ? (ledger.paid_out ?? 0) > 0
                ? `مقبوض ${formatMoney(ledger.paid_in ?? ledger.paid)} · مردود ${formatMoney(ledger.paid_out ?? 0)} · صافي ${formatMoney(ledger.paid)}`
                : (ledger.surplus ?? 0) > 0
                  ? `مدفوع ${formatMoney(ledger.paid)} · مُرحَّل رصيد دائن للعميل`
                  : `مدفوع ${formatMoney(ledger.paid)}`
              : undefined,
          },
          {
            id: 'violations',
            label: 'مخالفات مفتوحة (مطلوب)',
            value: row.open_violations_total ?? ledger?.violations_due ?? 0,
            format: 'money',
            tone: (row.open_violations_total ?? ledger?.violations_due ?? 0) > 0 ? 'warning' : 'success',
            icon: <IconAlert size={16} />,
            hint: 'متابعة تشغيلية',
          },
        ]}
      />

      {returnBanner ? (
        <section
          className="rpm-panel"
          role="status"
          style={{
            borderInlineStart: `4px solid ${returnBanner.tone === 'late' ? 'var(--danger, #dc2626)' : 'var(--success, #16a34a)'}`,
            display: 'grid',
            gap: '0.25rem',
          }}
        >
          <strong>{returnBanner.title}</strong>
          <span className="muted">{returnBanner.detail}</span>
        </section>
      ) : null}

      {settlement && (settlement.rent_reduction > 0 || settlement.surplus > 0 || settlement.paid_out > 0 || settlement.credited_amount > 0) ? (
        <section
          className="rpm-panel"
          role="status"
          style={{
            borderInlineStart: `4px solid ${settlement.surplus > 0 || settlement.refundable_credit > 0 ? 'var(--warning, #d97706)' : 'var(--info, #2563eb)'}`,
            display: 'grid',
            gap: '0.6rem',
          }}
        >
          <div className="rpm-panel__head" style={{ marginBlockEnd: 0 }}>
            <h3>تسوية الاستلام المبكر والفائض</h3>
            {settlement.refundable_credit > 0 && canRefundCredit ? (
              <Button size="sm" variant="primary" onClick={openRefundCredit}>
                رد الفائض للعميل ({formatMoney(settlement.refundable_credit)})
              </Button>
            ) : null}
          </div>
          <div className="rpm-dense-list">
            {settlement.rent_reduction > 0 ? (
              <div className="rpm-dense-row">
                <div>
                  <strong>تعديل إيجار المدة عند الاستلام المبكر</strong>
                  <p className="muted">
                    قيمة العقد الأصلية {formatMoney(settlement.original_total)} ← النهائية بعد الاستلام {formatMoney(settlement.final_total)}
                  </p>
                </div>
                <strong className="tabular-nums">−{formatMoney(settlement.rent_reduction)}</strong>
              </div>
            ) : null}
            <div className="rpm-dense-row">
              <div>
                <strong>حركة الدفع على العقد</strong>
                <p className="muted">
                  مقبوض {formatMoney(settlement.paid_in)}
                  {settlement.paid_out > 0 ? ` · مردود للعميل ${formatMoney(settlement.paid_out)}` : ''}
                  {` · صافي المدفوع ${formatMoney(settlement.net_paid)}`}
                </p>
              </div>
              <strong className="tabular-nums">{formatMoney(settlement.net_paid)}</strong>
            </div>
            {settlement.surplus > 0 || settlement.credited_amount > 0 || settlement.paid_out > 0 ? (
              <div className="rpm-dense-row">
                <div>
                  <strong>مصير الفائض</strong>
                  <p className="muted">
                    {settlement.refundable_credit > 0
                      ? `مُرحَّل إلى رصيد العميل الدائن (${formatMoney(settlement.credited_amount)}) — الرصيد الدائن الحالي للعميل ${formatMoney(settlement.customer_credit_balance)}. يمكنك ردّه نقداً/تحويلاً الآن ليُخصم من الحسابات أو تركه لخصمه من عقد لاحق.`
                      : settlement.paid_out > 0
                        ? `تم رد ${formatMoney(settlement.paid_out)} للعميل وخصمه من الحسابات — العقد مُسوّى بالكامل.`
                        : `مُرحَّل رصيد دائن للعميل (${formatMoney(settlement.credited_amount)})${settlement.customer_credit_balance === 0 ? ' وتمت تسويته بالكامل.' : '.'}`}
                  </p>
                </div>
                {row.customer?.id ? (
                  <Link className="rpm-link" to={`/customers/${row.customer.id}`}>ملف العميل</Link>
                ) : null}
              </div>
            ) : null}
          </div>
        </section>
      ) : null}

      <section className="rpm-panel">
        <div className="rpm-panel__head"><h3>بيانات العقد</h3></div>
        <DetailList
          rows={[
            {
              label: 'العميل',
              value: (
                <span className="rpm-inline-stack">
                  {row.customer?.full_name || '—'}
                  {row.customer?.phone ? <PhoneActions phone={row.customer.phone} name={row.customer.full_name} compact /> : null}
                </span>
              ),
              wide: true,
            },
            { label: 'العربية', value: vehicleWithPhoto, wide: true },
            handoverBasis
              ? {
                  label: handedOver ? 'بداية الحساب (لحظة التسليم)' : 'بداية الحجز',
                  value: handedOver
                    ? formatDateTime(row.starts_at)
                    : `${formatDate(row.starts_at)} · الساعة تُثبَّت عند التسليم`,
                }
              : { label: 'البداية', value: formatDate(row.starts_at) },
            ...(handoverBasis && handedOver && row.scheduled_starts_at
              ? [{ label: 'بداية الحجز المجدولة', value: formatDate(row.scheduled_starts_at) }]
              : []),
            {
              label: 'النهاية المخططة',
              value: handoverBasis && handedOver ? formatDateTime(row.planned_ends_at) : formatDate(row.planned_ends_at),
            },
            ...(handoverBasis && (row.booked_days ?? 0) > 0
              ? [{ label: 'أيام الحجز (٢٤ ساعة لكل يوم)', value: formatNumber(row.booked_days || 0) }]
              : []),
            handoverBasis
              ? {
                  label: 'أيام الاستخدام الفعلية',
                  value: row.status === 'active' && actualUsageDays != null
                    ? formatNumber(actualUsageDays)
                    : (row.approved_days != null ? formatNumber(row.approved_days) : '—'),
                }
              : {
                  label: 'أيام معتمدة',
                  value: row.approved_days != null ? formatNumber(row.approved_days) : '—',
                },
            {
              label: 'تمديدات',
              value: extensions.length > 0 ? `${formatNumber(extensions.length)} تمديد` : 'لا يوجد',
            },
            {
              label: 'وقت الاستلام الفعلي',
              value: row.actual_ends_at ? formatDateTime(row.actual_ends_at) : '—',
            },
            ...((() => {
              const lateT = returnTiming(row.planned_ends_at, row.actual_ends_at || null)
              if ((row.late_fee_amount ?? 0) <= 0 && (row.tagged_late_days ?? 0) <= 0 && lateT?.state !== 'late') {
                return []
              }
              const parts: string[] = []
              if ((row.late_fee_amount ?? 0) > 0 || (row.tagged_late_days ?? 0) > 0) {
                parts.push(formatMoney(row.late_fee_amount || 0))
              }
              if (lateT?.state === 'late') {
                parts.push(`المدة ${lateT.label}`)
              }
              if ((row.tagged_late_days ?? 0) > 0) {
                parts.push(`${formatNumber(row.tagged_late_days || 0)} يوم محاسبة`)
              }
              return [{ label: 'رسوم التأخير', value: parts.join(' · ') || '—' }]
            })()),
            { label: 'التأمين المتفق', value: formatDepositAmount(row.frozen_agreed_deposit || 0, row.frozen_deposit_currency) },
            {
              label: 'سعر اليوم المثبّت',
              value: dailyRateAdjusted
                ? `${formatMoney(frozenDaily)} · معدّل عن سعر العربية ${formatMoney(catalogDaily!)}`
                : formatMoney(frozenDaily),
            },
            {
              label: 'إيجار المدة',
              value: (() => {
                const rent = row.display_period_rent ?? row.period_rent
                return rent != null && Number(rent) > 0
                  ? formatMoney(rent)
                  : 'يُحسب من الأسعار المجمّدة حتى الإقفال'
              })(),
            },
            {
              label: 'بدل الكيلومتر اليومي',
              value: row.frozen_daily_km_allowance != null
                ? `${formatNumber(row.frozen_daily_km_allowance)} كم/يوم`
                : '—',
            },
            {
              label: 'سعر الكيلومتر الزائد',
              value: row.frozen_excess_km_rate != null
                ? formatMoney(row.frozen_excess_km_rate)
                : '—',
            },
            {
              label: 'كم زيادة مدفوعة مقدماً',
              value: (row.prepaid_excess_km ?? 0) > 0
                ? `${formatNumber(row.prepaid_excess_km || 0)} كم · ${formatMoney(row.prepaid_excess_km_amount || 0)}`
                : '—',
            },
            {
              label: 'تاريخ تحصيل المتبقي',
              value: row.balance_due_on
                ? formatDate(row.balance_due_on)
                : ((ledger?.balance ?? 0) > 0 ? 'غير محدّد' : '—'),
            },
            { label: 'أنشأه', value: row.created_by || row.sales_user?.name || '—' },
            { label: 'عداد الخروج', value: row.odometer_out != null ? `${formatNumber(row.odometer_out)} كم` : '—' },
            { label: 'عداد العودة', value: row.odometer_in != null ? `${formatNumber(row.odometer_in)} كم` : '—' },
            {
              label: 'كم زيادة فعلية',
              value: row.excess_km != null ? `${formatNumber(row.excess_km)} كم` : '—',
            },
            {
              label: 'إجمالي رسوم زيادة',
              value: row.excess_km_amount ? formatMoney(row.excess_km_amount) : '—',
            },
            { label: 'رسوم أضرار', value: row.damage_fee ? formatMoney(row.damage_fee) : '—' },
            {
              label: 'خدمة تسليم واستلام',
              value: row.has_delivery_service || (row.delivery_service_fee ?? 0) > 0
                ? `${formatMoney(row.delivery_service_fee || 0)}${row.delivery_service_notes ? ` · ${row.delivery_service_notes}` : ''}`
                : '—',
              wide: true,
            },
            {
              label: 'ثمن العربية (عقد/إقرار)',
              value: row.include_vehicle_value_obligation
                ? (row.frozen_vehicle_value_text || 'مفعّل بلا نص')
                : 'غير ملزم — البند مخفي',
              wide: true,
            },
            { label: 'ملاحظات', value: row.notes || '—', wide: true },
          ]}
        />
        <div className="rpm-actions-row" style={{ marginBlockStart: '0.75rem' }}>
          {canCorrectReturn ? (
            <Button
              variant="secondary"
              onClick={() => {
                const odo = row.odometer_in != null ? String(row.odometer_in) : ''
                setCorrectOdo(odo)
                // أظهر التكلفة المعتمدة الحالية وخلّها قابلة للتعديل فوراً
                setCorrectExcess(
                  row.excess_km_amount != null && row.excess_km_amount !== undefined
                    ? String(Math.max(0, Math.round(Number(row.excess_km_amount) || 0)))
                    : '0',
                )
                setCorrectNotes('')
                setCorrectOpen(true)
              }}
            >
              تصحيح عداد / كم الزيادة
            </Button>
          ) : null}
          {canCorrectAutoLate ? (
            <Button variant="secondary" onClick={() => void openAutoLateCorrection()}>
              تصحيح تأخير تلقائي
            </Button>
          ) : null}
          {canEditVehicleValue ? (
            <Button
              variant="secondary"
              onClick={() => {
                setIncludeVehicleValue(Boolean(row.include_vehicle_value_obligation))
                setVehicleValueText(row.frozen_vehicle_value_text || '')
                setVehicleValueError('')
                setVehicleValueOpen(true)
              }}
            >
              تعديل التزام ثمن العربية
            </Button>
          ) : null}
        </div>
      </section>

      <Sheet
        open={priceOpen}
        onClose={() => !priceSaving && setPriceOpen(false)}
        title="تعديل العقد"
        footer={(
          <div className="rpm-actions-row">
            <Button variant="secondary" disabled={priceSaving} onClick={() => setPriceOpen(false)}>إلغاء</Button>
            <Button disabled={priceSaving} onClick={() => void savePricing()}>
              {priceSaving ? 'جارٍ الحفظ…' : 'حفظ الأسعار'}
            </Button>
          </div>
        )}
      >
        <div className="rpm-form-grid">
          <p className="muted rpm-form-grid__span">
            نفس شاشة الإضافة: سعر اليوم يُضرب في أيام العقد ويملأ إيجار المدة. تعديل إيجار المدة يحدّث سعر الشريحة. بعد الحفظ يتحدّث الإجمالي والمتبقي والحسابات.
          </p>
          <MoneyField
            label="سعر اليوم"
            required
            value={priceForm.daily_rate}
            hint={`يُضرب في ${priceEditDays(row) || '—'} يوم ويملأ إيجار المدة`}
            onChange={(e) => {
              const daily_rate = e.target.value
              const days = priceEditDays(row)
              const daily = Math.max(0, Math.round(Number(daily_rate) || 0))
              if (days < 1 || daily < 1) {
                setPriceForm({ ...priceForm, daily_rate })
                return
              }
              const period = Math.round(daily * days)
              const tier = priceEditTier(row)
              const unit = unitRateFromPeriodRent(days, tier, period)
              setPriceForm({
                ...priceForm,
                daily_rate,
                period_rent_amount: String(period),
                half_monthly_rate: tier === 'daily' ? String(Math.round(daily * 15)) : tier === 'half_monthly' ? String(unit) : priceForm.half_monthly_rate,
                monthly_rate: tier === 'daily' ? String(Math.round(daily * 22)) : tier === 'monthly' ? String(unit) : priceForm.monthly_rate,
              })
            }}
          />
          <MoneyField
            label="إيجار المدة"
            required
            value={priceForm.period_rent_amount}
            hint={
              Number(priceForm.daily_rate) > 0 && priceEditDays(row) > 0 && Number(priceForm.period_rent_amount) === Math.round(Number(priceForm.daily_rate) * priceEditDays(row))
                ? `محسوب من سعر اليوم ${Math.round(Number(priceForm.daily_rate))} × ${priceEditDays(row)} يوم`
                : tierBasisHint(
                    priceEditTier(row),
                    priceEditTier(row) === 'half_monthly'
                      ? Number(priceForm.half_monthly_rate) || 0
                      : priceEditTier(row) === 'monthly'
                        ? Number(priceForm.monthly_rate) || 0
                        : Number(priceForm.daily_rate) || 0,
                    priceEditDays(row),
                  )
            }
            onChange={(e) => {
              const period_rent_amount = e.target.value
              const days = priceEditDays(row)
              const period = Math.max(0, Math.round(Number(period_rent_amount) || 0))
              const tier = priceEditTier(row)
              const unit = unitRateFromPeriodRent(days, tier, period)
              if (days < 1 || (unit < 1 && period > 0)) {
                setPriceForm({ ...priceForm, period_rent_amount })
                return
              }
              setPriceForm({
                ...priceForm,
                period_rent_amount,
                daily_rate: tier === 'daily' && unit > 0 ? String(unit) : priceForm.daily_rate,
                half_monthly_rate: tier === 'daily' && unit > 0 ? String(Math.round(unit * 15)) : tier === 'half_monthly' && unit > 0 ? String(unit) : priceForm.half_monthly_rate,
                monthly_rate: tier === 'daily' && unit > 0 ? String(Math.round(unit * 22)) : tier === 'monthly' && unit > 0 ? String(unit) : priceForm.monthly_rate,
              })
            }}
          />
          <NumberField label="بدل الكيلومتر اليومي" required value={priceForm.daily_km_allowance} onChange={(e) => setPriceForm({ ...priceForm, daily_km_allowance: e.target.value })} />
          <MoneyField label="سعر الكيلومتر الزائد" required value={priceForm.excess_km_rate} onChange={(e) => setPriceForm({ ...priceForm, excess_km_rate: e.target.value })} />
          <MoneyField label="التأمين النقدي المتفق" required value={priceForm.deposit} unit={priceForm.deposit_currency.trim() || DEFAULT_DEPOSIT_CURRENCY} onChange={(e) => setPriceForm({ ...priceForm, deposit: e.target.value })} />
          <TextField label="عملة التأمين" required value={priceForm.deposit_currency} onChange={(e) => setPriceForm({ ...priceForm, deposit_currency: e.target.value })} hint="اكتب العملة كما هي — جنيه مصري · دولار · ريال · يورو …" />
          <NumberField
            label="كيلومترات زيادة مدفوعة مقدماً"
            value={priceForm.prepaid_excess_km}
            onChange={(e) => setPriceForm({ ...priceForm, prepaid_excess_km: e.target.value })}
            hint="اختياري — باقة كم زيادة تُدفع مع الاتفاق؛ الزائد عنها يُحسب عند الاستلام"
          />
          <div className="rpm-form-grid__span">
            <SwitchField
              label="خدمة تسليم واستلام"
              checked={priceForm.has_delivery_service}
              onChange={(checked) => setPriceForm({ ...priceForm, has_delivery_service: checked })}
            />
          </div>
          {priceForm.has_delivery_service ? (
            <>
              <MoneyField label="مبلغ الخدمة (ج.م)" required value={priceForm.delivery_service_fee} onChange={(e) => setPriceForm({ ...priceForm, delivery_service_fee: e.target.value })} />
              <TextField label="ملاحظات التسليم/المكان" value={priceForm.delivery_service_notes} onChange={(e) => setPriceForm({ ...priceForm, delivery_service_notes: e.target.value })} />
            </>
          ) : null}
          <div className="rpm-form-grid__span">
            <TextAreaField label="ملاحظات" value={priceForm.notes} onChange={(e) => setPriceForm({ ...priceForm, notes: e.target.value })} hint="نص حر فقط — لا ينشئ قواعد مالية" />
          </div>
        </div>
      </Sheet>

      <Sheet
        open={correctOpen}
        onClose={() => !correctSaving && setCorrectOpen(false)}
        title="تصحيح الاستلام"
        footer={(
          <div className="rpm-actions-row">
            <Button variant="secondary" disabled={correctSaving} onClick={() => setCorrectOpen(false)}>إلغاء</Button>
            <Button disabled={correctSaving} onClick={() => void saveCorrectReturn()}>
              {correctSaving ? 'جارٍ الحفظ…' : 'حفظ التصحيح'}
            </Button>
          </div>
        )}
      >
        <div className="rpm-form-grid">
          <p className="muted" style={{ gridColumn: '1 / -1', margin: 0 }}>
            لغلط إدخال عداد العودة أو مبلغ كم الزيادة بعد الإقفال. التكلفة الحالية ظاهرة ويمكن تعديلها يدوياً؛ يُعاد حساب الإجمالي ويُصحَّح إيراد كم الزيادة بقيد تعويضي.
          </p>
          <NumberField
            label="عداد العودة الصحيح"
            value={correctOdo}
            onChange={(e) => {
              const odo = e.target.value
              setCorrectOdo(odo)
              const n = Number(odo)
              const preview = Number.isFinite(n) && odo !== ''
                ? estimateReturnExcess({
                    odometerIn: n,
                    startsAt: row.starts_at,
                    odometerOut: row.odometer_out,
                    dailyKmAllowance: row.frozen_daily_km_allowance,
                    excessKmRate: row.frozen_excess_km_rate,
                    prepaidExcessKm: row.prepaid_excess_km,
                    minDays: row.frozen_min_days ?? row.min_days,
                    kmBasis: row.return_km_basis,
                    returnedAt: row.actual_ends_at || undefined,
                    handover: handoverBasis
                      ? { bookedDays: row.approved_days || row.booked_days || 1, plannedEndsAt: row.planned_ends_at }
                      : null,
                  })
                : null
              if (preview?.ok) setCorrectExcess(String(preview.totalFee))
            }}
            hint={
              row.odometer_out != null
                ? `عداد الخروج ${formatNumber(row.odometer_out)} · السعر المثبّت ${formatMoney(row.frozen_excess_km_rate || 0)}/كم`
                : `السعر المثبّت ${formatMoney(row.frozen_excess_km_rate || 0)}/كم`
            }
          />
          {(() => {
            const n = Number(correctOdo)
            const preview = Number.isFinite(n) && correctOdo !== ''
              ? estimateReturnExcess({
                  odometerIn: n,
                  startsAt: row.starts_at,
                  odometerOut: row.odometer_out,
                  dailyKmAllowance: row.frozen_daily_km_allowance,
                  excessKmRate: row.frozen_excess_km_rate,
                  prepaidExcessKm: row.prepaid_excess_km,
                  minDays: row.frozen_min_days ?? row.min_days,
                  kmBasis: row.return_km_basis,
                  returnedAt: row.actual_ends_at || undefined,
                  handover: handoverBasis
                    ? { bookedDays: row.approved_days || row.booked_days || 1, plannedEndsAt: row.planned_ends_at }
                    : null,
                })
              : null
            const currentFee = Math.max(0, Math.round(Number(row.excess_km_amount) || 0))
            return (
              <div
                className="rpm-due-banner"
                role="status"
                style={{
                  gridColumn: '1 / -1',
                  padding: '0.85rem 1rem',
                  borderRadius: 'var(--radius-sm, 12px)',
                  background: 'var(--warning-soft, color-mix(in srgb, var(--warning, #f59e0b) 12%, var(--surface)))',
                  color: 'var(--warning-ink, var(--text))',
                  border: '1px solid color-mix(in srgb, var(--warning, #f59e0b) 35%, var(--border))',
                  display: 'grid',
                  gap: '0.35rem',
                }}
              >
                <strong>التكلفة الحالية المعتمدة: {formatMoney(currentFee)}</strong>
                {preview ? (
                  <>
                    <span className="muted" style={{ color: 'inherit', opacity: 0.9 }}>
                      {excessPreviewHint(preview)}
                    </span>
                    {preview.ok ? (
                      <span className="muted" style={{ color: 'inherit', opacity: 0.85, fontSize: '0.85rem' }}>
                        المقطوع {formatNumber(preview.drivenKm)} كم · المسموح {formatNumber(preview.allowedKm)} كم
                        {preview.excessKm > 0 ? ` · الزيادة ${formatNumber(preview.excessKm)} كم` : ''}
                        {preview.prepaidKm > 0 ? ` · مسبق ${formatNumber(preview.prepaidKm)} كم` : ''}
                        {` · تقدير إجمالي من العداد ${formatMoney(preview.totalFee)}`}
                      </span>
                    ) : null}
                    {preview.ok && String(preview.totalFee) !== correctExcess ? (
                      <Button
                        size="sm"
                        variant="secondary"
                        onClick={() => setCorrectExcess(String(preview.totalFee))}
                      >
                        استخدام إجمالي التقدير ({formatMoney(preview.totalFee)})
                      </Button>
                    ) : null}
                  </>
                ) : (
                  <span className="muted" style={{ color: 'inherit', opacity: 0.9 }}>
                    عدّل العداد لعرض تقدير الرسوم، أو عدّل المبلغ يدوياً بالأسفل.
                  </span>
                )}
              </div>
            )
          })()}
          <MoneyField
            label="إجمالي رسوم كيلو الزيادة المعتمد"
            value={correctExcess}
            onChange={(e) => setCorrectExcess(e.target.value)}
            hint="هذا إجمالي رسوم الزيادة النهائي — عند حفظه يُعتمد وحده ولا تُضاف إليه الباقة المسبقة مرة ثانية. ضع 0 لإلغاء الرسوم."
          />
          <TextAreaField
            label="سبب التصحيح"
            value={correctNotes}
            onChange={(e) => setCorrectNotes(e.target.value)}
          />
        </div>
      </Sheet>

      <Sheet
        open={autoLateOpen}
        onClose={() => !autoLateSaving && setAutoLateOpen(false)}
        title="تصحيح تأخير تلقائي"
        footer={(
          <div className="rpm-actions-row">
            <Button variant="secondary" disabled={autoLateSaving} onClick={() => setAutoLateOpen(false)}>إلغاء</Button>
            <Button
              disabled={autoLateSaving || autoLateLoading || !autoLatePreview}
              onClick={() => void applyAutoLateCorrection()}
            >
              {autoLateSaving ? 'جارٍ التصحيح…' : 'تطبيق التصحيح'}
            </Button>
          </div>
        )}
      >
        <div className="rpm-form-grid">
          <p className="muted" style={{ gridColumn: '1 / -1', margin: 0 }}>
            يزيل رسوم التأخير التلقائية (يوم × سعر يومي) ويخفّض أيام الإيجار المُضخَّمة إن وُجدت، بقيد تعويضي بلا مسح قيد الإقفال. فائض المدفوع يُرحَّل رصيداً دائناً أو يُردّ للعميل.
          </p>
          {autoLateLoading ? (
            <p className="muted" style={{ gridColumn: '1 / -1' }}>جارٍ معاينة التصحيح…</p>
          ) : autoLatePreview ? (
            <>
              <DetailList
                rows={[
                  { label: 'الإجمالي الحالي', value: formatMoney(autoLatePreview.old_final_total) },
                  { label: 'الإجمالي بعد التصحيح', value: formatMoney(autoLatePreview.new_final_total) },
                  { label: 'رسوم تأخير تُزال', value: formatMoney(autoLatePreview.removed_auto_late_fee) },
                  {
                    label: 'الأيام',
                    value: autoLatePreview.days_deflated
                      ? `${autoLatePreview.old_approved_days} → ${autoLatePreview.new_approved_days}`
                      : 'بدون تغيير',
                  },
                  { label: 'التخفيض', value: formatMoney(autoLatePreview.delta_final) },
                ]}
              />
              <SelectField
                label="تسوية فائض المدفوع"
                value={autoLateSurplus}
                onChange={(e) => setAutoLateSurplus(e.target.value === 'refund' ? 'refund' : 'credit')}
                options={[
                  { value: 'credit', label: 'رصيد دائن للعميل' },
                  { value: 'refund', label: 'رد نقدي للعميل الآن' },
                ]}
              />
            </>
          ) : null}
        </div>
      </Sheet>

      <Sheet
        open={vehicleValueOpen}
        onClose={() => !savingVehicleValue && setVehicleValueOpen(false)}
        title="التزام ثمن العربية"
      >
        <div className="rpm-form-grid">
          <SwitchField
            label="ملزم بثمن العربية في العقد والإقرار"
            checked={includeVehicleValue}
            onChange={setIncludeVehicleValue}
          />
          {includeVehicleValue ? (
            <TextAreaField
              label="نص ثمن العربية"
              required
              value={vehicleValueText}
              error={vehicleValueError}
              onChange={(e) => setVehicleValueText(e.target.value)}
              hint="نص حر يُجمَّد على هذا العقد فقط — لا يغيّر ثمن العربية في بطاقة الأسطول"
            />
          ) : (
            <p className="muted">عند الإيقاف يختفي البند السادس من العقد وفقرة الثمن من الإقرار.</p>
          )}
          <div className="rpm-actions-row">
            <Button variant="secondary" disabled={savingVehicleValue} onClick={() => setVehicleValueOpen(false)}>إلغاء</Button>
            <Button disabled={savingVehicleValue} onClick={() => void saveVehicleValue()}>
              {savingVehicleValue ? 'جارٍ الحفظ…' : 'حفظ'}
            </Button>
          </div>
        </div>
      </Sheet>

      <section className="rpm-panel">
        <div className="rpm-panel__head"><h3>فحوصات التسليم والاستلام</h3></div>
        {inspections.length === 0 ? <EmptyState title="لا فحوصات بعد" description="تظهر هنا بعد التسليم أو الاستلام." /> : (
          <div className="cd-stack">
            {inspections.map((ins) => (
              <article key={ins.id} className="cd-inspect">
                <header>
                  <strong>{inspectionTypeLabel[ins.type] || ins.type}</strong>
                  <span className="muted">{ins.inspected_at ? formatDateTime(ins.inspected_at) : '—'}</span>
                </header>
                <p className="muted">
                  عداد {ins.odometer != null ? `${formatNumber(ins.odometer)} كم` : '—'}
                </p>
                {ins.notes ? <p>{ins.notes}</p> : null}
                {(ins.damages ?? []).map((d, i) => (
                  <p key={d.id ?? i} className="cd-damage">{d.position}: {d.description}</p>
                ))}
              </article>
            ))}
          </div>
        )}
      </section>

      <section className="rpm-panel">
        <div className="rpm-panel__head"><h3>دفتر الدفعات</h3></div>
        {payments.length === 0 && creditMovements.length === 0 ? <EmptyState title="لا حركات مالية بعد" /> : (
          <div className="rpm-dense-list">
            {payments.map((p) => (
              <div key={p.id} className="rpm-dense-row">
                <div>
                  <strong>{p.direction === 'in' ? 'مقبوض' : 'مدفوع للعميل (رد)'} · {formatMoney(p.amount)}</strong>
                  <p className="muted">
                    {p.link_type === 'deposit' ? 'تأمين' : 'عقد'}
                    {p.method ? ` · ${p.method}` : ''}
                    {p.reference ? ` · ${p.reference}` : ''}
                    {p.date ? ` · ${formatDateTime(p.date)}` : ''}
                    {p.notes ? ` · ${p.notes}` : ''}
                  </p>
                </div>
              </div>
            ))}
            {creditMovements.map((m) => (
              <div key={`cr-${m.id}`} className="rpm-dense-row">
                <div>
                  <strong>
                    {m.direction === 'credit' ? 'ترحيل فائض لرصيد العميل الدائن' : 'خصم/رد من رصيد العميل الدائن'}
                    {' · '}
                    {formatMoney(m.amount)}
                  </strong>
                  <p className="muted">
                    {m.reason === 'early_termination'
                      ? 'فائض إنهاء مبكر'
                      : m.reason === 'refund'
                        ? 'رد رصيد للعميل'
                        : m.reason === 'contract_payment'
                          ? 'سداد عقد من الرصيد'
                          : (m.reason || 'حركة رصيد')}
                    {m.moved_at ? ` · ${formatDateTime(m.moved_at)}` : ''}
                    {m.notes ? ` · ${m.notes}` : ''}
                  </p>
                </div>
              </div>
            ))}
          </div>
        )}
      </section>

      <Sheet
        open={refundOpen}
        onClose={() => !refundSaving && setRefundOpen(false)}
        title={`رد فائض للعميل · ${row.number}`}
        footer={
          <>
            <Button loading={refundSaving} onClick={() => void submitRefundCredit()}>تأكيد الرد</Button>
            <Button variant="secondary" disabled={refundSaving} onClick={() => setRefundOpen(false)}>إلغاء</Button>
          </>
        }
      >
        <div className="rpm-form-grid">
          <p className="muted" style={{ margin: 0, gridColumn: '1 / -1' }}>
            يُسجّل حركة صرف للعميل (نقدي/بطاقة/تحويل) على هذا العقد، ويخصم المبلغ من رصيد العميل الدائن ومن صافي حسابات اليوم والشهر.
          </p>
          <MoneyField
            label="مبلغ الرد"
            required
            value={refundAmount}
            onChange={(e) => setRefundAmount(e.target.value)}
            hint={settlement ? `الحد المتاح للرد: ${formatMoney(settlement.refundable_credit)}` : undefined}
          />
          <SelectField
            label="طريقة الرد"
            options={[
              { value: 'cash', label: 'نقدي' },
              { value: 'card', label: 'بطاقة' },
              { value: 'transfer', label: 'تحويل' },
            ]}
            value={refundMethod}
            onChange={(e) => setRefundMethod(e.target.value)}
          />
          <TextAreaField
            label="ملاحظات"
            value={refundNotes}
            onChange={(e) => setRefundNotes(e.target.value)}
          />
        </div>
      </Sheet>

      <section className="rpm-panel">
        <div className="rpm-panel__head"><h3>المستندات</h3></div>
        {documents.length === 0 ? <EmptyState title="لا مرفقات بعد" /> : (
          <div className="rpm-media-grid">
            {documents.map((d) => (
              <a key={d.id} className="rpm-media-chip" href={d.url} target="_blank" rel="noreferrer">
                <strong>{d.original_name}</strong>
                <span className="muted">{d.purpose || d.kind}{d.created_at ? ` · ${formatDateTime(d.created_at)}` : ''}</span>
              </a>
            ))}
          </div>
        )}
      </section>

      {extensions.length > 0 ? (
        <section className="rpm-panel">
          <div className="rpm-panel__head"><h3>سجل التمديدات</h3></div>
          <div className="rpm-dense-list">
            {extensions.map((ext, idx) => (
              <div key={`${ext.extended_at || 'ext'}-${idx}`} className="rpm-dense-row">
                <div>
                  <strong>
                    تمديد #{idx + 1}
                    {ext.approved_days != null ? ` · ${formatNumber(ext.approved_days)} يوماً` : ''}
                  </strong>
                  <p className="muted">
                    من {ext.previous_planned_ends_at ? formatDateTime(ext.previous_planned_ends_at) : '—'}
                    {' → '}
                    {ext.planned_ends_at ? formatDateTime(ext.planned_ends_at) : '—'}
                    {ext.extended_at ? ` · ${formatDateTime(ext.extended_at)}` : ''}
                  </p>
                  {ext.extension_rent != null || ext.payment_amount != null ? (
                    <p className="muted">
                      إيجار التمديد {ext.extension_rent != null ? formatMoney(ext.extension_rent) : '—'}
                      {ext.payment_amount != null
                        ? ` · المحصّل ${formatMoney(ext.payment_amount)}`
                        : ''}
                      {ext.remaining != null && ext.remaining > 0
                        ? ` · المتبقي ${formatMoney(ext.remaining)}${ext.balance_due_on ? ` · استحقاق ${formatDate(ext.balance_due_on)}` : ' · بلا موعد تحصيل'}`
                        : ext.payment_amount != null && ext.payment_amount > 0
                          ? ' · مدفوع'
                          : ''}
                      {ext.period_rent != null
                        ? ` · إجمالي العقد بعد التمديد ${formatMoney(ext.period_rent)}`
                        : ''}
                    </p>
                  ) : null}
                </div>
              </div>
            ))}
          </div>
        </section>
      ) : null}

      {related.length ? (
        <section className="rpm-panel">
          <div className="rpm-panel__head"><h3>عقود مرتبطة</h3></div>
          <div className="rpm-dense-list">
            {related.map((c) => (
              <Link key={c.id} to={`/contracts/${c.id}`} className="rpm-dense-row is-link">
                <div>
                  <strong>{c.number}</strong>
                  <p className="muted">{relationLabel[c.relation] || c.relation} · {statusLabel[c.status] || c.status}</p>
                </div>
              </Link>
            ))}
          </div>
        </section>
      ) : null}

      {timeline.length ? (
        <section className="rpm-panel">
          <div className="rpm-panel__head"><h3>سجل الدورة</h3></div>
          <ol className="cd-timeline">
            {timeline.map((t) => (
              <li key={t.id}>
                <strong>{t.summary || timelineLabel[t.action] || t.action}</strong>
                <span className="muted">{t.user || 'النظام'} · {t.at ? formatDateTime(t.at) : '—'}</span>
              </li>
            ))}
          </ol>
        </section>
      ) : null}

      <ContractActionSheet
        action={life.action}
        selected={life.selected}
        vehicles={life.vehicles}
        saving={life.saving}
        form={life.actionForm}
        onChange={life.setActionForm}
        onConfirm={(override) => void life.runAction(override)}
        onClose={life.closeAction}
      />
    </div>
  )
}
