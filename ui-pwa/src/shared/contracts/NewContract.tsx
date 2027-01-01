import { useCallback, useEffect, useMemo, useState, type ReactNode } from 'react'
import { api, type ApiError } from '@/shared/api/client'
import { useAuth } from '@/shared/auth/AuthContext'
import {
  Button, Sheet, TextField, SelectField, MoneyField, TextAreaField, DateTimeField, DateField, MediaUpload, NumberField, SwitchField, useToast,
} from '@/shared/ui'
import { formatMoney, formatDepositAmount, DEFAULT_DEPOSIT_CURRENCY, countCalendarRentalDays, toApiDayStart, addCalendarDays } from '@/shared/lib/format'
import { DEFAULT_NATIONALITY } from '@/shared/lib/nationalities'
import { NationalityField } from '@/shared/forms/NationalityField'
import { vehicleSelectOption } from '@/shared/lib/vehicleSelect'
import { NewContractContext, type NewContractOptions } from './newContractContext'

type Customer = { id: number; full_name: string; phone: string }
type Accessory = { id: number; name: string; qty?: number }
type Vehicle = {
  id: number
  brand: string
  model: string
  plate: string
  daily_rate: number
  half_monthly_rate?: number | null
  monthly_rate?: number | null
  default_deposit: number
  purchase_value_estimate?: number | null
  odometer?: number
  primary_photo_url?: string | null
  accessories?: Accessory[]
}

const DEFAULT_DELIVERY_FEE = 1000
const DEFAULT_DAILY_KM = 200
const DEFAULT_EXCESS_KM_RATE = 5

const HALF_MONTHLY_FACTOR = 15
const MONTHLY_FACTOR = 22
const HALF_MONTH_UNIT_DAYS = 15
const MONTH_UNIT_DAYS = 30

function packRent(days: number, unitDays: number, unitRate: number): number {
  if (days < 1 || unitDays < 1 || unitRate < 1) return 0
  const full = Math.floor(days / unitDays)
  const extra = days % unitDays
  return full * unitRate + Math.round((extra * unitRate) / unitDays)
}

function resolveRentTier(days: number): 'daily' | 'half_monthly' | 'monthly' {
  if (days <= 10) return 'daily'
  if (days <= 20) return 'half_monthly'
  return 'monthly'
}

function estimatePeriodRent(days: number, daily: number, halfMonthly: number, monthly: number): number {
  if (!days || !daily) return 0
  const tier = resolveRentTier(days)
  if (tier === 'half_monthly') {
    return packRent(days, HALF_MONTH_UNIT_DAYS, halfMonthly || Math.round(daily * HALF_MONTHLY_FACTOR))
  }
  if (tier === 'monthly') {
    return packRent(days, MONTH_UNIT_DAYS, monthly || Math.round(daily * MONTHLY_FACTOR))
  }
  return days * daily
}

/** عكس packRent تقريباً: من إيجار المدة → سعر وحدة الشريحة المجمّد. */
function unitRateFromPeriodRent(days: number, tier: 'daily' | 'half_monthly' | 'monthly', periodRent: number): number {
  if (days < 1 || periodRent < 1) return 0
  if (tier === 'daily') return Math.max(1, Math.round(periodRent / days))
  if (tier === 'half_monthly') {
    return Math.max(1, Math.round((periodRent * HALF_MONTH_UNIT_DAYS) / days))
  }
  return Math.max(1, Math.round((periodRent * MONTH_UNIT_DAYS) / days))
}

function tierBasisHint(tier: 'daily' | 'half_monthly' | 'monthly', unitRate: number, days: number): string {
  if (tier === 'daily') {
    return `لمدة ${days} يوم (شريحة يومي ١–١٠) · محسوب من السعر اليومي ${formatMoney(unitRate)}`
  }
  if (tier === 'half_monthly') {
    return `لمدة ${days} يوم (شريحة نص شهري ١١–٢٠) · محسوب من سعر نص الشهر ${formatMoney(unitRate)} · يوم الزيادة = ÷ ${HALF_MONTH_UNIT_DAYS}`
  }
  return `لمدة ${days} يوم (شريحة شهري ٢١+) · محسوب من السعر الشهري ${formatMoney(unitRate)} · يوم الزيادة = ÷ ${MONTH_UNIT_DAYS}`
}

const emptyForm = {
  customer_id: '', vehicle_id: '', starts_at: '', planned_ends_at: '', duration_days: '',
  daily_rate: '', half_monthly_rate: '', monthly_rate: '',
  deposit: '', deposit_currency: DEFAULT_DEPOSIT_CURRENCY, odometer: '', notes: '',
  daily_km_allowance: String(DEFAULT_DAILY_KM),
  excess_km_rate: String(DEFAULT_EXCESS_KM_RATE),
  prepaid_excess_km: '',
  include_vehicle_value_obligation: false,
  vehicle_value_text: '',
  has_delivery_service: false,
  delivery_service_fee: String(DEFAULT_DELIVERY_FEE),
  delivery_service_notes: '',
  payment_amount: '', payment_method: 'cash', payment_notes: '', balance_due_on: '',
}

function suggestVehicleValueText(estimate?: number | null): string {
  if (estimate == null || Number(estimate) <= 0) return ''
  return String(Math.round(Number(estimate)))
}

const emptyCustomer = {
  full_name: '',
  phone: '',
  phone_alt: '',
  nationality: DEFAULT_NATIONALITY,
  national_id: '',
  national_id_issued_from: '',
  national_id_issued_on: '',
  address: '',
  birth_date: '1990-01-01',
  license_number: '',
  license_issued_from: '',
  license_expires_on: '2030-01-01',
  notes: '',
  national_id_image_path: '',
  national_id_back_path: '',
  license_image_path: '',
  license_back_path: '',
}

export function NewContractProvider({ children }: { children: ReactNode }) {
  const toast = useToast()
  const { can } = useAuth()
  const canViewCustomers = can('customers.view')
  const canCreateCustomers = can('customers.create')
  const [open, setOpen] = useState(false)
  const [createdVersion, setCreatedVersion] = useState(0)
  const [customers, setCustomers] = useState<Customer[]>([])
  const [vehicles, setVehicles] = useState<Vehicle[]>([])
  const [customerSearching, setCustomerSearching] = useState(false)
  const [vehicleSearching, setVehicleSearching] = useState(false)
  const [inlineCustomer, setInlineCustomer] = useState(false)
  const [newCustomer, setNewCustomer] = useState(emptyCustomer)
  const [saving, setSaving] = useState(false)
  const [form, setForm] = useState(emptyForm)
  const [accessoryIds, setAccessoryIds] = useState<number[]>([])
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [lockedVehicleId, setLockedVehicleId] = useState<number | undefined>()
  const [periodRentDraft, setPeriodRentDraft] = useState<string | null>(null)
  /** حاسبة اختيارية: سعر يوم × المدة → إيجار المدة · بلا تخزين مستقل */
  const [dailyCalcDraft, setDailyCalcDraft] = useState('')

  const loadVehicles = useCallback(async (starts?: string, ends?: string, preferredId?: number) => {
    // القائمة تُصفّى بفترة الإيجار فقط — بلا بداية ونهاية لا تُعرض عربيات مؤجرة أو محجوزة.
    if (!starts || !ends) {
      if (!preferredId) {
        setVehicles([])
        return [] as Vehicle[]
      }
      try {
        const one = await api<{ data: Vehicle }>(`/vehicles/${preferredId}`)
        const rows = one.data ? [one.data] : []
        setVehicles(rows)
        return rows
      } catch {
        setVehicles([])
        return [] as Vehicle[]
      }
    }
    const params = new URLSearchParams()
    params.set('from', toApiDayStart(starts))
    params.set('to', toApiDayStart(ends))
    const path = `/vehicles/recommend?${params}`
    try {
      const v = await api<{ data: Vehicle[] }>(path)
      let rows = v.data
      // عربية مقفولة من سياق (صفحة العربية) فقط — بلا حقن من قائمة غير مفلترة
      if (preferredId && !rows.some((x) => x.id === preferredId)) {
        try {
          const one = await api<{ data: Vehicle }>(`/vehicles/${preferredId}`)
          if (one.data) rows = [{ ...one.data }, ...rows.filter((p) => p.id !== one.data.id)]
        } catch {
          /* تجاهل — تبقى قائمة المتاح فقط */
        }
      }
      setVehicles(rows)
      return rows
    } catch {
      try {
        const fb = new URLSearchParams({ per_page: '50', status: 'available' })
        fb.set('from', toApiDayStart(starts))
        fb.set('to', toApiDayStart(ends))
        const fallback = await api<{ data: Vehicle[] }>(`/vehicles?${fb}`)
        setVehicles(fallback.data)
        return fallback.data
      } catch {
        setVehicles([])
        return [] as Vehicle[]
      }
    }
  }, [])

  const searchCustomers = useCallback(async (q: string) => {
    if (!canViewCustomers) {
      setCustomers([])
      return
    }
    setCustomerSearching(true)
    try {
      const params = new URLSearchParams({ per_page: '30' })
      if (q) params.set('search', q)
      const c = await api<{ data: Customer[] }>(`/customers?${params}`)
      setCustomers(c.data)
    } catch {
      setCustomers([])
    } finally {
      setCustomerSearching(false)
    }
  }, [canViewCustomers])

  const searchVehicles = useCallback(async (q: string) => {
    setVehicleSearching(true)
    try {
      // نفس مصدر التوفر المستخدم بعد الاختيار (recommend) — ممنوع /vehicles بلا status
      // وإلا تظهر عربيات محجوزة ثم تُرفض فور الاختيار.
      if (!(form.starts_at && form.planned_ends_at)) {
        setVehicles([])
        return
      }
      const params = new URLSearchParams()
      params.set('from', toApiDayStart(form.starts_at))
      params.set('to', toApiDayStart(form.planned_ends_at))
      const v = await api<{ data: Vehicle[] }>(`/vehicles/recommend?${params}`)
      const needle = q.trim().toLowerCase()
      setVehicles(
        needle
          ? v.data.filter((x) =>
            `${x.plate} ${x.brand} ${x.model}`.toLowerCase().includes(needle))
          : v.data,
      )
    } finally {
      setVehicleSearching(false)
    }
  }, [form.starts_at, form.planned_ends_at])

  const applyVehicleDefaults = useCallback((v: Vehicle | undefined, prev: typeof emptyForm) => {
    if (!v) return prev
    const daily = Number(v.daily_rate || 0)
    const half = v.half_monthly_rate != null && Number(v.half_monthly_rate) > 0
      ? Number(v.half_monthly_rate)
      : Math.round(daily * HALF_MONTHLY_FACTOR)
    const monthly = v.monthly_rate != null && Number(v.monthly_rate) > 0
      ? Number(v.monthly_rate)
      : Math.round(daily * MONTHLY_FACTOR)
    const suggested = suggestVehicleValueText(v.purchase_value_estimate)
    return {
      ...prev,
      vehicle_id: String(v.id),
      daily_rate: String(v.daily_rate),
      half_monthly_rate: String(half),
      monthly_rate: String(monthly),
      deposit: String(v.default_deposit),
      odometer: v.odometer != null ? String(v.odometer) : prev.odometer,
      vehicle_value_text: prev.include_vehicle_value_obligation
        ? (prev.vehicle_value_text.trim() || suggested)
        : prev.vehicle_value_text,
    }
  }, [])

  const openNewContract = useCallback((opts?: NewContractOptions) => {
    setOpen(true)
    // بدون عرض عملاء: افتح تسجيل عميل جديد مباشرة إن وُجدت صلاحية الإضافة.
    setInlineCustomer(!canViewCustomers && canCreateCustomers)
    setErrors({})
    setNewCustomer(emptyCustomer)
    setAccessoryIds([])
    setPeriodRentDraft(null)
    setDailyCalcDraft('')
    setLockedVehicleId(opts?.vehicleId)
    const startsPrefill = opts?.startsAt ? opts.startsAt.slice(0, 10) : ''
    const prefillDays = opts?.startsAt && opts?.plannedEndsAt
      ? countCalendarRentalDays(opts.startsAt, opts.plannedEndsAt)
      : 0
    const durationPrefill = prefillDays > 0 ? String(prefillDays) : ''
    const endsPrefill = startsPrefill && prefillDays > 0 ? addCalendarDays(startsPrefill, prefillDays) : ''
    setForm({
      ...emptyForm,
      vehicle_id: opts?.vehicleId ? String(opts.vehicleId) : '',
      customer_id: opts?.customerId ? String(opts.customerId) : '',
      starts_at: startsPrefill,
      duration_days: durationPrefill,
      planned_ends_at: endsPrefill,
    })
    const customersPromise = canViewCustomers
      ? api<{ data: Customer[] }>('/customers?per_page=30').catch(() => ({ data: [] as Customer[] }))
      : Promise.resolve({ data: [] as Customer[] })
    void Promise.all([
      customersPromise,
      loadVehicles(
        startsPrefill || undefined,
        endsPrefill || undefined,
        opts?.vehicleId,
      ),
      api<{ data: { operational?: Record<string, unknown> } }>('/settings/tenant')
        .catch(() => ({ data: { operational: {} as Record<string, unknown> } })),
    ])
      .then(([c, v, tenant]) => {
        setCustomers(c.data)
        const ops = tenant.data?.operational || {}
        const kmDefault = Number(
          ops.default_daily_km_allowance ?? ops.default_daily_km ?? DEFAULT_DAILY_KM,
        )
        const excessDefault = Number(
          ops.default_excess_km_rate ?? ops.excess_km_rate ?? DEFAULT_EXCESS_KM_RATE,
        )
        setForm((f) => {
          const next = {
            ...f,
            customer_id: opts?.customerId ? String(opts.customerId) : f.customer_id,
            starts_at: startsPrefill || f.starts_at,
            planned_ends_at: endsPrefill || f.planned_ends_at,
            daily_km_allowance: String(Number.isFinite(kmDefault) ? kmDefault : DEFAULT_DAILY_KM),
            excess_km_rate: String(Number.isFinite(excessDefault) ? excessDefault : DEFAULT_EXCESS_KM_RATE),
          }
          if (!opts?.vehicleId) return next
          const picked = v.find((x) => x.id === opts.vehicleId)
          if (!picked) return next
          setAccessoryIds((picked.accessories || []).map((a) => a.id))
          return applyVehicleDefaults(picked, next)
        })
      })
      .catch((e) => toast.error((e as ApiError).message))
  }, [applyVehicleDefaults, canCreateCustomers, canViewCustomers, loadVehicles, toast])

  // بعد اختيار الفترة: امسح القائمة القديمة فوراً ثم حمّل المتاح — حتى لا تُختار عربية من قائمة ما قبل الفلترة.
  useEffect(() => {
    if (!open) return
    if (!form.starts_at || !form.planned_ends_at) {
      if (!lockedVehicleId) setVehicles([])
      return
    }
    const starts = form.starts_at
    const ends = form.planned_ends_at
    setVehicles([])
    setVehicleSearching(true)
    const handle = window.setTimeout(() => {
      void loadVehicles(starts, ends, lockedVehicleId)
        .then((list) => {
          // اقرأ الاختيار الحالي عند وصول الرد (قد يكون المستخدم اختار أثناء التحميل)
          setForm((f) => {
            if (!f.vehicle_id) return f
            if (Number(f.vehicle_id) === lockedVehicleId) return f
            if (list.some((v) => String(v.id) === f.vehicle_id)) return f
            setAccessoryIds([])
            setDailyCalcDraft('')
            setPeriodRentDraft(null)
            toast.info('العربية المختارة غير متاحة في هذه الفترة — اختر عربية أخرى.')
            return {
              ...f,
              vehicle_id: '',
              daily_rate: '',
              half_monthly_rate: '',
              monthly_rate: '',
              deposit: '',
              deposit_currency: DEFAULT_DEPOSIT_CURRENCY,
              odometer: '',
            }
          })
        })
        .finally(() => setVehicleSearching(false))
    }, 350)
    return () => {
      window.clearTimeout(handle)
      setVehicleSearching(false)
    }
  }, [open, form.starts_at, form.planned_ends_at, loadVehicles, lockedVehicleId, toast])

  function setSchedule(patch: { starts_at?: string; duration_days?: string }) {
    setForm((f) => {
      const starts = patch.starts_at !== undefined ? patch.starts_at : f.starts_at
      const duration = patch.duration_days !== undefined ? patch.duration_days : f.duration_days
      const n = Math.floor(Number(duration || 0))
      return {
        ...f,
        starts_at: starts,
        duration_days: duration,
        planned_ends_at: starts && Number.isFinite(n) && n >= 1 ? addCalendarDays(starts, n) : '',
      }
    })
  }

  function close() {
    setOpen(false)
  }

  async function addInlineCustomer() {
    try {
      const res = await api<{ data: Customer; message: string }>('/customers', {
        method: 'POST',
        json: {
          full_name: newCustomer.full_name,
          phone: newCustomer.phone,
          phone_alt: newCustomer.phone_alt || null,
          nationality: newCustomer.nationality || DEFAULT_NATIONALITY,
          national_id: newCustomer.national_id || null,
          birth_date: newCustomer.birth_date,
          license_number: newCustomer.license_number,
          license_expires_on: newCustomer.license_expires_on,
          notes: newCustomer.notes || null,
          national_id_image_path: newCustomer.national_id_image_path || null,
          national_id_back_path: newCustomer.national_id_back_path || null,
          license_image_path: newCustomer.license_image_path || null,
          license_back_path: newCustomer.license_back_path || null,
        },
      })
      setCustomers((prev) => [res.data, ...prev])
      setForm((f) => ({ ...f, customer_id: String(res.data.id) }))
      setInlineCustomer(false)
      setNewCustomer(emptyCustomer)
      toast.success('تم تسجيل العميل وربطه بالعقد.')
    } catch (e) {
      toast.error((e as ApiError).message)
    }
  }

  async function onSave() {
    setErrors({})
    const paidRaw = form.payment_amount.trim()
    const paid = paidRaw === '' ? 0 : Number(paidRaw)
    const rate = Number(form.daily_rate || 0)
    const halfMonthly = Number(form.half_monthly_rate || 0)
    const monthly = Number(form.monthly_rate || 0)
    const durationDays = Math.floor(Number(form.duration_days || 0))
    if (!form.starts_at) {
      setErrors({ starts_at: 'حدد تاريخ البداية' })
      toast.error('حدد تاريخ البداية')
      return
    }
    if (!Number.isFinite(durationDays) || durationDays < 1) {
      setErrors({ duration_days: 'اكتب عدد الأيام (١ أو أكثر)' })
      toast.error('اكتب عدد الأيام')
      return
    }
    const days = durationDays
    const excessRate = Number(form.excess_km_rate || 0)
    const prepaidKm = Math.max(0, Number(form.prepaid_excess_km || 0))
    const prepaidAmount = prepaidKm * (Number.isFinite(excessRate) ? excessRate : 0)
    const deliveryNow = form.has_delivery_service ? Math.max(0, Number(form.delivery_service_fee || 0)) : 0
    const rentNow = days && rate ? estimatePeriodRent(days, rate, halfMonthly, monthly) : 0
    const total = rentNow ? rentNow + deliveryNow + prepaidAmount : 0
    if (!Number.isFinite(paid) || paid < 0) {
      setErrors({ payment_amount: 'لا يجوز مبلغ سالب' })
      toast.error('لا يجوز مبلغ سالب')
      return
    }
    if (total > 0 && paid > total) {
      setErrors({ payment_amount: `لا يجوز أن تتجاوز الدفعة إجمالي العقد التقديري (${total} ج.م)` })
      toast.error('الدفعة أكبر من إجمالي العقد التقديري')
      return
    }
    const left = Math.max(0, total - paid)
    if (left > 0 && !form.balance_due_on) {
      setErrors({ balance_due_on: 'حدد تاريخ تحصيل المتبقي على العميل' })
      toast.error(paid < 1
        ? 'حدد تاريخ تحصيل المبلغ — العقد بلا دفعة والمتبقي كله على العميل'
        : 'حدد تاريخ تحصيل باقي المبلغ')
      return
    }
    if (form.include_vehicle_value_obligation && !form.vehicle_value_text.trim()) {
      setErrors({ vehicle_value_text: 'اكتب نص ثمن العربية عند تفعيل الالتزام' })
      toast.error('اكتب نص ثمن العربية')
      return
    }

    setSaving(true)
    try {
      await api('/contracts', {
        method: 'POST',
        json: {
          customer_id: Number(form.customer_id),
          vehicle_id: Number(form.vehicle_id),
          starts_at: toApiDayStart(form.starts_at),
          duration_days: durationDays,
          daily_rate: form.daily_rate ? Number(form.daily_rate) : undefined,
          half_monthly_rate: form.half_monthly_rate ? Number(form.half_monthly_rate) : undefined,
          monthly_rate: form.monthly_rate ? Number(form.monthly_rate) : undefined,
          deposit: form.deposit ? Number(form.deposit) : undefined,
          deposit_currency: form.deposit_currency?.trim() || DEFAULT_DEPOSIT_CURRENCY,
          daily_km_allowance: form.daily_km_allowance !== '' ? Number(form.daily_km_allowance) : undefined,
          excess_km_rate: form.excess_km_rate !== '' ? Number(form.excess_km_rate) : undefined,
          prepaid_excess_km: form.prepaid_excess_km !== '' ? Number(form.prepaid_excess_km) : 0,
          include_vehicle_value_obligation: form.include_vehicle_value_obligation,
          vehicle_value_text: form.include_vehicle_value_obligation
            ? form.vehicle_value_text.trim()
            : undefined,
          odometer: form.odometer !== '' ? Number(form.odometer) : undefined,
          accessory_ids: accessoryIds,
          has_delivery_service: form.has_delivery_service,
          delivery_service_fee: form.has_delivery_service
            ? Number(form.delivery_service_fee || 0)
            : 0,
          delivery_service_notes: form.has_delivery_service
            ? (form.delivery_service_notes || undefined)
            : undefined,
          payment_amount: paid,
          payment_method: form.payment_method || 'cash',
          payment_notes: form.payment_notes || undefined,
          balance_due_on: form.balance_due_on || undefined,
          notes: form.notes || undefined,
        },
      })
      toast.success('تم إنشاء العقد.')
      setForm(emptyForm)
      setAccessoryIds([])
      setOpen(false)
      setCreatedVersion((v) => v + 1)
    } catch (e) {
      const err = e as ApiError
      const next: Record<string, string> = {}
      if (err.errors) for (const [k, v] of Object.entries(err.errors)) next[k] = v[0]
      setErrors(next)
      toast.error(err.message)
    } finally {
      setSaving(false)
    }
  }

  const value = useMemo(() => ({ openNewContract, createdVersion }), [openNewContract, createdVersion])
  const selected = vehicles.find((v) => String(v.id) === form.vehicle_id)
  const availableAccessories = selected?.accessories || []

  const estimatedDays = useMemo(() => {
    if (!form.starts_at || !form.planned_ends_at) return 0
    const n = Math.floor(Number(form.duration_days || 0))
    return Number.isFinite(n) && n >= 1 ? n : 0
  }, [form.starts_at, form.planned_ends_at, form.duration_days])

  const rentTier = useMemo(() => resolveRentTier(estimatedDays), [estimatedDays])
  const rentEstimate = useMemo(() => {
    const rate = Number(form.daily_rate || 0)
    if (!estimatedDays || !rate) return 0
    return estimatePeriodRent(
      estimatedDays,
      rate,
      Number(form.half_monthly_rate || 0),
      Number(form.monthly_rate || 0),
    )
  }, [estimatedDays, form.daily_rate, form.half_monthly_rate, form.monthly_rate])

  const tierUnitRate = useMemo(() => {
    if (rentTier === 'half_monthly') {
      const half = Number(form.half_monthly_rate || 0)
      const daily = Number(form.daily_rate || 0)
      return half > 0 ? half : Math.round(daily * HALF_MONTHLY_FACTOR)
    }
    if (rentTier === 'monthly') {
      const monthly = Number(form.monthly_rate || 0)
      const daily = Number(form.daily_rate || 0)
      return monthly > 0 ? monthly : Math.round(daily * MONTHLY_FACTOR)
    }
    return Number(form.daily_rate || 0)
  }, [rentTier, form.daily_rate, form.half_monthly_rate, form.monthly_rate])

  // إعادة تطبيق حاسبة سعر اليوم عند تغيّر المدة/الشريحة؛ وإلا صفّر مسودة إيجار المدة.
  useEffect(() => {
    if (!dailyCalcDraft.trim()) {
      setPeriodRentDraft(null)
      return
    }
    const daily = Number(dailyCalcDraft)
    if (!Number.isFinite(daily) || daily < 1 || estimatedDays < 1) {
      setPeriodRentDraft(null)
      return
    }
    const period = Math.round(daily * estimatedDays)
    setPeriodRentDraft(String(period))
    const unit = unitRateFromPeriodRent(estimatedDays, rentTier, period)
    setForm((prev) => {
      if (rentTier === 'daily') {
        return {
          ...prev,
          daily_rate: String(daily),
          half_monthly_rate: String(Math.round(daily * HALF_MONTHLY_FACTOR)),
          monthly_rate: String(Math.round(daily * MONTHLY_FACTOR)),
        }
      }
      if (rentTier === 'half_monthly') {
        return { ...prev, daily_rate: String(daily), half_monthly_rate: String(unit) }
      }
      return { ...prev, daily_rate: String(daily), monthly_rate: String(unit) }
    })
    // dailyCalcDraft يُدار يدوياً عبر applyDailyCalc؛ هنا فقط إعادة الضرب عند تغيّر الأيام
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [estimatedDays, rentTier])

  const periodRentFieldValue = periodRentDraft ?? (rentEstimate > 0 ? String(rentEstimate) : '')
  const periodRentFieldError =
    rentTier === 'daily'
      ? errors.daily_rate
      : rentTier === 'half_monthly'
        ? errors.half_monthly_rate
        : errors.monthly_rate

  function applyDailyCalc(raw: string) {
    setDailyCalcDraft(raw)
    if (raw.trim() === '') {
      setPeriodRentDraft(null)
      const v = vehicles.find((x) => String(x.id) === form.vehicle_id)
      if (v) setForm(applyVehicleDefaults(v, form))
      return
    }
    const daily = Number(raw)
    if (!Number.isFinite(daily) || daily < 0 || estimatedDays < 1) return
    if (daily < 1) return
    const period = Math.round(daily * estimatedDays)
    setPeriodRentDraft(String(period))
    const unit = unitRateFromPeriodRent(estimatedDays, rentTier, period)
    if (rentTier === 'daily') {
      setForm({
        ...form,
        daily_rate: String(daily),
        half_monthly_rate: String(Math.round(daily * HALF_MONTHLY_FACTOR)),
        monthly_rate: String(Math.round(daily * MONTHLY_FACTOR)),
      })
      return
    }
    if (rentTier === 'half_monthly') {
      setForm({ ...form, daily_rate: String(daily), half_monthly_rate: String(unit) })
      return
    }
    setForm({ ...form, daily_rate: String(daily), monthly_rate: String(unit) })
  }

  function applyPeriodRentEdit(raw: string) {
    setDailyCalcDraft('')
    setPeriodRentDraft(raw)
    const period = Number(raw)
    if (!Number.isFinite(period) || period < 0 || estimatedDays < 1) return
    const unit = unitRateFromPeriodRent(estimatedDays, rentTier, period)
    if (unit < 1 && period > 0) return
    if (rentTier === 'daily') {
      setForm({
        ...form,
        daily_rate: String(unit),
        half_monthly_rate: unit > 0 ? String(Math.round(unit * HALF_MONTHLY_FACTOR)) : form.half_monthly_rate,
        monthly_rate: unit > 0 ? String(Math.round(unit * MONTHLY_FACTOR)) : form.monthly_rate,
      })
      return
    }
    if (rentTier === 'half_monthly') {
      setForm({ ...form, half_monthly_rate: String(unit) })
      return
    }
    setForm({ ...form, monthly_rate: String(unit) })
  }

  const prepaidKmEstimate = Math.max(0, Number(form.prepaid_excess_km || 0))
  const prepaidAmountEstimate = prepaidKmEstimate * Math.max(0, Number(form.excess_km_rate || 0))
  const deliveryFee = form.has_delivery_service ? Math.max(0, Number(form.delivery_service_fee || 0)) : 0
  const depositEstimate = Math.max(0, Number(form.deposit || 0))
  const estimatedTotal = rentEstimate + deliveryFee + prepaidAmountEstimate
  const dueWithDepositLabel = rentEstimate + deliveryFee + prepaidAmountEstimate + depositEstimate

  const paidNow = Number(form.payment_amount || 0)
  const remainingBalance = Math.max(0, estimatedTotal - paidNow)

  return (
    <NewContractContext.Provider value={value}>
      {children}
      <Sheet
        open={open}
        title="عقد جديد"
        onClose={close}
        footer={
          <>
            <Button loading={saving} onClick={() => void onSave()}>حفظ</Button>
            <Button variant="secondary" onClick={close}>إلغاء</Button>
          </>
        }
      >
        <div className="rpm-form-grid">
          <div className="rpm-inline-create">
            {canViewCustomers || customers.length > 0 ? (
              <SelectField
                label="العميل"
                required
                options={customers.map((c) => ({ value: String(c.id), label: `${c.full_name} · ${c.phone}` }))}
                value={form.customer_id}
                error={errors.customer_id}
                onChange={(e) => setForm({ ...form, customer_id: e.target.value })}
                onRemoteSearch={canViewCustomers ? searchCustomers : undefined}
                remoteSearching={customerSearching}
                searchPlaceholder="ابحث بالاسم أو الهاتف…"
              />
            ) : (
              <p className="rpm-inline-box__title" style={{ margin: 0 }}>
                {canCreateCustomers
                  ? 'سجّل عميلاً جديداً أدناه لربطه بالعقد (بدون صلاحية عرض قائمة العملاء).'
                  : 'تحتاج صلاحية عرض العملاء أو إضافتهم لاختيار عميل للعقد.'}
                {errors.customer_id ? <span className="rpm-field__error"> {errors.customer_id}</span> : null}
              </p>
            )}
            {canCreateCustomers ? (
              <Button type="button" variant="secondary" size="sm" onClick={() => setInlineCustomer((v) => !v)}>
                {inlineCustomer ? 'إخفاء تسجيل العميل' : '+ تسجيل عميل جديد'}
              </Button>
            ) : null}
          </div>

          {inlineCustomer ? (
            <div className="rpm-inline-box">
              <p className="rpm-inline-box__title">تسجيل عميل كامل</p>
              <TextField label="الاسم الكامل" required value={newCustomer.full_name} onChange={(e) => setNewCustomer({ ...newCustomer, full_name: e.target.value })} />
              <TextField label="الهاتف" required value={newCustomer.phone} onChange={(e) => setNewCustomer({ ...newCustomer, phone: e.target.value })} />
              <TextField label="هاتف بديل" value={newCustomer.phone_alt} onChange={(e) => setNewCustomer({ ...newCustomer, phone_alt: e.target.value })} />
              <NationalityField
                value={newCustomer.nationality}
                onChange={(nationality) => setNewCustomer({ ...newCustomer, nationality })}
              />
              <TextField label="الرقم القومي / رقم الهوية" value={newCustomer.national_id} onChange={(e) => setNewCustomer({ ...newCustomer, national_id: e.target.value })} />
              <TextField label="صادرة من (البطاقة)" value={newCustomer.national_id_issued_from} onChange={(e) => setNewCustomer({ ...newCustomer, national_id_issued_from: e.target.value })} />
              <TextField label="تاريخ صدور البطاقة" type="month" value={newCustomer.national_id_issued_on} onChange={(e) => setNewCustomer({ ...newCustomer, national_id_issued_on: e.target.value })} />
              <TextField label="محل الإقامة" value={newCustomer.address} onChange={(e) => setNewCustomer({ ...newCustomer, address: e.target.value })} />
              <TextField label="تاريخ الميلاد" required type="date" value={newCustomer.birth_date} onChange={(e) => setNewCustomer({ ...newCustomer, birth_date: e.target.value })} />
              <TextField label="رقم الرخصة" required value={newCustomer.license_number} onChange={(e) => setNewCustomer({ ...newCustomer, license_number: e.target.value })} />
              <TextField label="صادرة من (الرخصة)" value={newCustomer.license_issued_from} onChange={(e) => setNewCustomer({ ...newCustomer, license_issued_from: e.target.value })} />
              <TextField label="انتهاء الرخصة" required type="date" value={newCustomer.license_expires_on} onChange={(e) => setNewCustomer({ ...newCustomer, license_expires_on: e.target.value })} />
              <TextAreaField label="ملاحظات" value={newCustomer.notes} onChange={(e) => setNewCustomer({ ...newCustomer, notes: e.target.value })} />
              <MediaUpload
                label="صورة البطاقة — وش"
                value={newCustomer.national_id_image_path || null}
                collection="customers_id"
                purpose="national_id"
                accept="image"
                onChange={(path) => setNewCustomer({ ...newCustomer, national_id_image_path: path || '' })}
              />
              <MediaUpload
                label="صورة البطاقة — ضهر"
                value={newCustomer.national_id_back_path || null}
                collection="customers_id"
                purpose="national_id_back"
                accept="image"
                onChange={(path) => setNewCustomer({ ...newCustomer, national_id_back_path: path || '' })}
              />
              <MediaUpload
                label="صورة الرخصة — وش"
                value={newCustomer.license_image_path || null}
                collection="customers_id"
                purpose="license"
                accept="image"
                onChange={(path) => setNewCustomer({ ...newCustomer, license_image_path: path || '' })}
              />
              <MediaUpload
                label="صورة الرخصة — ضهر"
                value={newCustomer.license_back_path || null}
                collection="customers_id"
                purpose="license_back"
                accept="image"
                onChange={(path) => setNewCustomer({ ...newCustomer, license_back_path: path || '' })}
              />
              <Button type="button" size="sm" onClick={() => void addInlineCustomer()}>حفظ واختيار</Button>
            </div>
          ) : null}

          <DateTimeField
            label="تاريخ بداية الحجز"
            required
            hint="الحساب الفعلي يبدأ من لحظة تسليم العربية — كل يوم ٢٤ ساعة"
            value={form.starts_at}
            error={errors.starts_at}
            onChange={(e) => setSchedule({ starts_at: e.target.value })}
          />
          <NumberField
            label="عدد الأيام"
            required
            min={1}
            step={1}
            inputMode="numeric"
            placeholder="مثال: 5"
            value={form.duration_days}
            error={errors.duration_days}
            onChange={(e) => setSchedule({ duration_days: e.target.value })}
          />
          <DateField
            label="تاريخ الانتهاء المتوقع (تلقائي)"
            hint="يُحسب من البداية + عدد الأيام، ويُعاد حسابه عند التسليم الفعلي"
            value={form.planned_ends_at}
            disabled
            onChange={() => undefined}
          />

          <SelectField
            label="العربية المتاحة في الفترة"
            required
            hint={
              !(form.starts_at && form.planned_ends_at)
                ? 'حدد فترة الحجز أولاً لتصفية المتاح'
                : vehicleSearching
                  ? 'جاري تصفية العربيات حسب الفترة…'
                  : 'تُستبعد العربيات المحجوزة أو المؤجرة في نفس الفترة'
            }
            disabled={!(form.starts_at && form.planned_ends_at) && !lockedVehicleId}
            options={[
              {
                value: '',
                label: !(form.starts_at && form.planned_ends_at)
                  ? 'حدد البداية والمدة أولاً'
                  : vehicleSearching
                    ? 'جاري التحميل…'
                    : vehicles.length
                      ? 'اختر عربية…'
                      : 'لا عربيات متاحة في هذه الفترة',
              },
              ...vehicles.map((v) => vehicleSelectOption(v)),
            ]}
            value={form.vehicle_id}
            error={errors.vehicle_id}
            onRemoteSearch={searchVehicles}
            remoteSearching={vehicleSearching}
            searchPlaceholder="ابحث باللوحة أو الموديل…"
            onChange={(e) => {
              const id = e.target.value
              if (!id) {
                setForm({ ...form, vehicle_id: '', daily_rate: '', half_monthly_rate: '', monthly_rate: '', deposit: '', odometer: '' })
                setAccessoryIds([])
                return
              }
              const v = vehicles.find((x) => String(x.id) === id)
              if (!v) {
                toast.info('العربية غير موجودة في قائمة المتاح لهذه الفترة — اختر من القائمة بعد التحميل.')
                return
              }
              setDailyCalcDraft('')
              setPeriodRentDraft(null)
              setForm(applyVehicleDefaults(v, { ...form, vehicle_id: id }))
              setAccessoryIds((v.accessories || []).map((a) => a.id))
            }}
          />

          {estimatedDays < 1 ? (
            <p className="muted" style={{ gridColumn: '1 / -1' }}>
              حدد بداية ونهاية الحجز أولاً لعرض إيجار المدة حسب شريحة التسعير.
            </p>
          ) : (
            <>
              <MoneyField
                label="سعر اليوم"
                value={dailyCalcDraft}
                onChange={(e) => applyDailyCalc(e.target.value)}
                hint={`اختياري — حاسبة فقط: يُضرب في ${estimatedDays} يوم ويملأ إيجار المدة · لا يغيّر بطاقة العربية · اتركه فارغاً إن السعر حسب الشريحة`}
              />
              <MoneyField
                label="إيجار المدة"
                required
                value={periodRentFieldValue}
                error={periodRentFieldError}
                onChange={(e) => applyPeriodRentEdit(e.target.value)}
                hint={
                  dailyCalcDraft.trim()
                    ? `محسوب من سعر اليوم ${formatMoney(Number(dailyCalcDraft))} × ${estimatedDays} يوم`
                    : tierBasisHint(rentTier, tierUnitRate, estimatedDays)
                }
              />
            </>
          )}
          <MoneyField
            label="التأمين النقدي المتفق"
            value={form.deposit}
            unit={form.deposit_currency?.trim() || DEFAULT_DEPOSIT_CURRENCY}
            onChange={(e) => setForm({ ...form, deposit: e.target.value })}
          />
          <TextField
            label="عملة التأمين"
            required
            value={form.deposit_currency}
            onChange={(e) => setForm({ ...form, deposit_currency: e.target.value })}
            hint="اكتب العملة كما هي — جنيه مصري · دولار · ريال · يورو …"
          />
          <NumberField
            label="بدل الكيلومتر اليومي"
            required
            value={form.daily_km_allowance}
            error={errors.daily_km_allowance}
            onChange={(e) => setForm({ ...form, daily_km_allowance: e.target.value })}
            hint="كم مسموح يومياً — يُجمَّد مع العقد"
          />
          <MoneyField
            label="سعر الكيلومتر الزائد"
            required
            value={form.excess_km_rate}
            error={errors.excess_km_rate}
            onChange={(e) => setForm({ ...form, excess_km_rate: e.target.value })}
            hint="جنيه لكل كم زيادة عن البدل"
          />
          <NumberField
            label="كيلومترات زيادة مدفوعة مقدماً"
            value={form.prepaid_excess_km}
            error={errors.prepaid_excess_km}
            onChange={(e) => setForm({ ...form, prepaid_excess_km: e.target.value })}
            hint={
              prepaidAmountEstimate > 0
                ? `يُحسب الآن: ${formatMoney(prepaidAmountEstimate)} · غير المستخدم لا يُرد`
                : 'اختياري — باقة كم زيادة تُدفع مع الاتفاق؛ الزائد عنها يُحسب عند الاستلام'
            }
          />
          <NumberField
            label="العداد الحالي"
            value={form.odometer}
            error={errors.odometer}
            onChange={(e) => setForm({ ...form, odometer: e.target.value })}
            hint="يُحدَّث عداد العربية عند الحفظ"
          />

          <div style={{ gridColumn: '1 / -1' }}>
            <SwitchField
              label="ملزم بثمن العربية في العقد والإقرار"
              checked={form.include_vehicle_value_obligation}
              onChange={(checked) => {
                const selected = vehicles.find((v) => String(v.id) === form.vehicle_id)
                const suggested = suggestVehicleValueText(selected?.purchase_value_estimate)
                setForm({
                  ...form,
                  include_vehicle_value_obligation: checked,
                  vehicle_value_text: checked
                    ? (form.vehicle_value_text.trim() || suggested)
                    : form.vehicle_value_text,
                })
              }}
            />
          </div>
          {form.include_vehicle_value_obligation ? (
            <div style={{ gridColumn: '1 / -1' }}>
              <TextAreaField
                label="نص ثمن العربية"
                required
                value={form.vehicle_value_text}
                error={errors.vehicle_value_text}
                onChange={(e) => setForm({ ...form, vehicle_value_text: e.target.value })}
                hint="نص حر (أرقام وأحرف) يُطبع في البند السادس والإقرار — مثال: 50% من قيمة السيارة وهو مبلغ وقدره 500.000 فقط خمسمائة ألف جنيه"
                placeholder="مثال: قيمة السيارة وهو مبلغ وقدره 1000.000 فقط مليون جنيه"
              />
            </div>
          ) : null}

          <div style={{ gridColumn: '1 / -1' }}>
            <SwitchField
              label="خدمة تسليم واستلام"
              checked={form.has_delivery_service}
              onChange={(checked) => setForm({
                ...form,
                has_delivery_service: checked,
                delivery_service_fee: checked
                  ? (form.delivery_service_fee || String(DEFAULT_DELIVERY_FEE))
                  : form.delivery_service_fee,
              })}
            />
          </div>
          {form.has_delivery_service ? (
            <>
              <MoneyField
                label="مبلغ الخدمة (ج.م)"
                required
                value={form.delivery_service_fee}
                error={errors.delivery_service_fee}
                onChange={(e) => setForm({ ...form, delivery_service_fee: e.target.value })}
                hint={`الافتراضي ${formatMoney(DEFAULT_DELIVERY_FEE)}`}
              />
              <TextField
                label="ملاحظات التسليم/المكان"
                value={form.delivery_service_notes}
                error={errors.delivery_service_notes}
                placeholder="مثال: تسليم مطار القاهرة، استلام من الشيخ زايد..."
                onChange={(e) => setForm({ ...form, delivery_service_notes: e.target.value })}
              />
            </>
          ) : null}

          {estimatedDays > 0 && rentEstimate > 0 ? (
            <div className="rpm-inline-box" style={{ margin: 0, gridColumn: '1 / -1' }}>
              <p className="rpm-inline-box__title">ملخص المستحق</p>
              <p style={{ margin: 0 }}>
                قيمة الإيجار {formatMoney(rentEstimate)}
                {prepaidAmountEstimate > 0 ? ` + كم مدفوع مقدماً ${formatMoney(prepaidAmountEstimate)}` : ''}
                {deliveryFee > 0 ? ` + خدمة تسليم واستلام ${formatMoney(deliveryFee)}` : ''}
                {depositEstimate > 0 ? ` + التأمين ${formatDepositAmount(depositEstimate, form.deposit_currency)}` : ''}
                {' = '}
                <strong>{formatMoney(dueWithDepositLabel)}</strong>
              </p>
              <p className="muted" style={{ marginBlockStart: '0.35rem' }}>
                إجمالي بنود العقد (بدون التأمين) {formatMoney(estimatedTotal)}
                {` · مدفوع الآن ${formatMoney(paidNow)} · المتبقي على العميل ${formatMoney(remainingBalance)}`}
              </p>
            </div>
          ) : null}

          <MoneyField
            label="دفعة عند الإنشاء"
            value={form.payment_amount}
            error={errors.payment_amount}
            onChange={(e) => setForm({ ...form, payment_amount: e.target.value })}
            hint="صفر مسموح — المتبقي كله على العميل · لا تتجاوز إجمالي العقد التقديري (بدون التأمين)"
          />
          {paidNow > 0 ? (
            <SelectField
              label="طريقة الدفعة"
              value={form.payment_method}
              onChange={(e) => setForm({ ...form, payment_method: e.target.value })}
              options={[
                { value: 'cash', label: 'نقدي' },
                { value: 'card', label: 'بطاقة' },
                { value: 'transfer', label: 'تحويل' },
              ]}
            />
          ) : null}
          {remainingBalance > 0 ? (
            <DateField
              label={paidNow > 0 ? 'تاريخ تحصيل باقي المبلغ' : 'تاريخ تحصيل المبلغ على العميل'}
              required
              value={form.balance_due_on}
              error={errors.balance_due_on}
              onChange={(e) => setForm({ ...form, balance_due_on: e.target.value })}
              hint="يصل إشعار قبل الموعد بيومين ويتكرر حتى التحصيل بالكامل"
            />
          ) : null}
          <TextField
            label="ملاحظة الدفعة"
            value={form.payment_notes}
            onChange={(e) => setForm({ ...form, payment_notes: e.target.value })}
            hint="اختياري — نص حر على إيصال الدفعة"
          />

          {availableAccessories.length > 0 ? (
            <fieldset className="rpm-inline-box" style={{ margin: 0 }}>
              <legend className="rpm-inline-box__title">مستلزمات العربية</legend>
              <div className="rpm-form-grid" style={{ gap: '0.5rem' }}>
                {availableAccessories.map((a) => {
                  const checked = accessoryIds.includes(a.id)
                  return (
                    <label key={a.id} style={{ display: 'flex', alignItems: 'center', gap: '0.5rem' }}>
                      <input
                        type="checkbox"
                        checked={checked}
                        onChange={() => {
                          setAccessoryIds((prev) =>
                            checked ? prev.filter((id) => id !== a.id) : [...prev, a.id],
                          )
                        }}
                      />
                      <span>{a.name}{a.qty ? ` × ${a.qty}` : ''}</span>
                    </label>
                  )
                })}
              </div>
            </fieldset>
          ) : null}

          <TextAreaField label="ملاحظات" value={form.notes} onChange={(e) => setForm({ ...form, notes: e.target.value })} hint="نص حر فقط — لا ينشئ قواعد مالية" />
        </div>
      </Sheet>
    </NewContractContext.Provider>
  )
}
