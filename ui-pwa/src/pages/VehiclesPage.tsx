import { useEffect, useMemo, useState } from 'react'
import { useLatestRequest } from '@/shared/lib/useLatestRequest'
import { useLocation, useNavigate, useSearchParams } from 'react-router-dom'
import { detailNavState } from '@/shared/lib/detailNav'
import { pinScrollForNavigation, readScrollY, routeScrollKey } from '@/shared/lib/scrollMemory'
import { api, type ApiError } from '@/shared/api/client'
import { addCivilDays, todayCivilIso } from '@/shared/lib/dates'
import { formatDate, formatMoney, formatNumber } from '@/shared/lib/format'
import { shareVehicleWhatsApp, shareVehicleWhatsAppError } from '@/shared/lib/shareVehicleWhatsApp'
import { useQueryTab } from '@/shared/lib/useQueryTab'
import { useAuth } from '@/shared/auth/AuthContext'
import {
  PageHeader, MetricCardGrid, FilterBar, CollapsibleFilters, Button, StatusPill, Badge, Fab, DataTable,
  useToast, EmptyState, ErrorState, IconEye, IconCalendar, IconClipboard, IconCar, IconCheck, IconKey, IconWrench, IconEdit,
  Sheet, MoneyField, DateField, TextAreaField, SelectField, AuthMediaImage,
  type DataColumn, type MenuItem, type SelectOption,
} from '@/shared/ui'
import { VehicleFormSheet } from '@/shared/forms/VehicleFormSheet'
import './pages.css'
import './VehiclesPage.css'

const VEHICLE_TABS = [
  'all', 'available', 'rented', 'reserved', 'maintenance',
  'expiring', 'license_expiring', 'sim_recharge', 'owner_agreement_expiring',
] as const
const STATUS_FILTER_OPTIONS = [
  { value: '', label: 'كل الحالات' },
  { value: 'available', label: 'متاحة' },
  { value: 'reserved', label: 'محجوزة' },
  { value: 'rented', label: 'مؤجرة' },
  { value: 'maintenance', label: 'في صيانة' },
]
const SORT_OPTIONS = [
  { value: '', label: 'الترتيب الافتراضي' },
  { value: 'id_desc', label: 'الأحدث أولاً' },
  { value: 'id_asc', label: 'الأقدم أولاً' },
  { value: 'plate_asc', label: 'اللوحة أ→ي' },
  { value: 'plate_desc', label: 'اللوحة ي→أ' },
  { value: 'brand_asc', label: 'الماركة أ→ي' },
  { value: 'daily_rate_asc', label: 'سعر اليوم ↑' },
  { value: 'daily_rate_desc', label: 'سعر اليوم ↓' },
]
const ALLOWED_SORT = new Set(['id_desc', 'id_asc', 'plate_asc', 'plate_desc', 'brand_asc', 'daily_rate_asc', 'daily_rate_desc'])
const ALLOWED_STATUS_FILTER = new Set(['available', 'reserved', 'rented', 'maintenance'])
const EXPIRING_PRESETS = [1, 2, 3, 7] as const
const LICENSE_EXPIRING_PRESETS = [7, 14, 30] as const
const LICENSE_EXPIRING_DEFAULT_DAYS = 30
const SIM_RECHARGE_PRESETS = [3, 7, 14, 30] as const
const SIM_RECHARGE_DEFAULT_DAYS = 14
const OWNER_AGREEMENT_PRESETS = [7, 14, 30] as const
const OWNER_AGREEMENT_DEFAULT_DAYS = 30
const LIST_PER_PAGE = 20

function addDaysIso(base: string, days: number): string {
  return addCivilDays(base, days)
}

function todayIso(): string {
  return todayCivilIso()
}

type OwnerOption = { id: number; full_name: string; phone?: string | null }

type Vehicle = {
  id: number
  code: string
  plate: string
  brand: string
  model: string
  year: number
  category: string
  fuel_type: string
  odometer: number
  daily_rate: number
  half_monthly_rate?: number | null
  monthly_rate?: number | null
  default_deposit: number
  status: string
  tracker_device_number?: string | null
  tracker_sim_number?: string | null
  tracker_sim_last_recharged_on?: string | null
  tracker_sim_last_recharge_amount?: number | null
  tracker_sim_next_recharge_on?: string | null
  tracker_sim_recharge_cycle_days?: number | null
  notes?: string | null
  is_active?: boolean
  owner_id?: number | null
  owner_monthly_amount?: number | null
  owner_since?: string | null
  owner_agreement_starts_on?: string | null
  owner_agreement_ends_on?: string | null
  owner?: OwnerOption | null
  active_contract_ends_at?: string | null
  license_expires_on?: string | null
  primary_photo_url?: string | null
  accessories?: Array<{ id?: number; name?: string | null }> | null
  purchase_value_estimate?: number | null
  color?: string | null
  transmission?: string | null
  chassis_number?: string | null
  engine_number?: string | null
  engine_capacity?: string | null
  seats?: number | null
}

function vehicleListPhoto(v: Vehicle) {
  if (!v.primary_photo_url) {
    return <span className="vh-list-photo is-empty" aria-hidden />
  }
  return (
    <AuthMediaImage
      src={v.primary_photo_url}
      alt={`${v.brand} ${v.model}`}
      className="vh-list-photo"
    />
  )
}

const photoColumn: DataColumn<Vehicle> = {
  id: 'photo',
  header: 'صورة',
  cell: vehicleListPhoto,
  mobile: 'thumb',
  width: '4.25rem',
}

const statusLabel: Record<string, string> = {
  available: 'متاحة',
  reserved: 'محجوزة',
  rented: 'مؤجرة',
  maintenance: 'في صيانة',
  out_of_service: 'خارج الخدمة',
  expiring: 'قاربت على الانتهاء',
}

export function VehiclesPage() {
  const toast = useToast()
  const navigate = useNavigate()
  const location = useLocation()
  const [searchParams, setSearchParams] = useSearchParams()
  const { can, isIntegrator } = useAuth()
  const canView = can('vehicles.view')
  const canCreate = can('vehicles.create')
  const canOwners = can('owners.view') || isIntegrator
  const openVehicle = (id: number) => {
    pinScrollForNavigation(routeScrollKey(location.pathname, location.search), readScrollY())
    navigate(`/vehicles/${id}`, { state: detailNavState(location.pathname, location.search) })
  }
  const [rows, setRows] = useState<Vehicle[]>([])
  const [summary, setSummary] = useState({
    total: 0, available: 0, rented: 0, reserved: 0, maintenance: 0,
    license_expiring: 0, sim_recharge: 0, owner_agreement_expiring: 0,
  })
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const [meta, setMeta] = useState<{ current_page: number; last_page: number; total: number }>({
    current_page: 1, last_page: 1, total: 0,
  })
  const [chip, setChip] = useQueryTab({ allowed: VEHICLE_TABS, defaultValue: 'all' })
  const dateFrom = searchParams.get('from') || ''
  const dateTo = searchParams.get('to') || ''
  const statusFilterRaw = searchParams.get('status_filter') || ''
  const statusFilter = ALLOWED_STATUS_FILTER.has(statusFilterRaw) ? statusFilterRaw : ''
  const sortRaw = searchParams.get('sort') || ''
  const sort = ALLOWED_SORT.has(sortRaw) ? sortRaw : ''
  const ownerFilter = searchParams.get('owner_id') || ''
  const [ownerOptions, setOwnerOptions] = useState<SelectOption[]>([{ value: '', label: 'كل الملاك' }])
  const [withinDays, setWithinDays] = useState(2)

  function patchFilters(patch: Record<string, string | null>) {
    setSearchParams((prev) => {
      const next = new URLSearchParams(prev)
      for (const [key, value] of Object.entries(patch)) {
        if (value == null || value === '') next.delete(key)
        else next.set(key, value)
      }
      return next
    }, { replace: true })
    setPage(1)
  }

  useEffect(() => {
    if (!canOwners) return
    let cancelled = false
    void (async () => {
      try {
        const res = await api<{ data: { id: number; full_name: string }[] }>('/owners?per_page=200&active_only=1')
        if (cancelled) return
        setOwnerOptions([
          { value: '', label: 'كل الملاك' },
          ...res.data.map((o) => ({ value: String(o.id), label: o.full_name })),
        ])
      } catch {
        // فلتر الملاك اختياري — القائمة تفضل بدون خيارات لو فشل التحميل
      }
    })()
    return () => { cancelled = true }
  }, [canOwners])
  const [licenseWithinDays, setLicenseWithinDays] = useState(LICENSE_EXPIRING_DEFAULT_DAYS)
  const [simWithinDays, setSimWithinDays] = useState(SIM_RECHARGE_DEFAULT_DAYS)
  const [simDueOnly, setSimDueOnly] = useState(false)
  const [agreementWithinDays, setAgreementWithinDays] = useState(OWNER_AGREEMENT_DEFAULT_DAYS)
  const [customDays, setCustomDays] = useState('')
  const [licenseCustomDays, setLicenseCustomDays] = useState('')
  const [simCustomDays, setSimCustomDays] = useState('')
  const [agreementCustomDays, setAgreementCustomDays] = useState('')
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const beginRequest = useLatestRequest()
  const [open, setOpen] = useState(false)
  const [editVehicle, setEditVehicle] = useState<Vehicle | null>(null)
  const [simTarget, setSimTarget] = useState<Vehicle | null>(null)
  const [simAmount, setSimAmount] = useState('')
  const [simRechargedOn, setSimRechargedOn] = useState(todayIso())
  const [simNextOn, setSimNextOn] = useState('')
  const [simNotes, setSimNotes] = useState('')
  const [simSaving, setSimSaving] = useState(false)
  const [simFieldErrors, setSimFieldErrors] = useState<Record<string, string>>({})

  const chips = useMemo(
    () => [
      { id: 'all', label: 'الكل' },
      { id: 'available', label: 'متاحة' },
      {
        id: 'rented',
        label: 'مؤجرة',
        attention: summary.rented > 0 ? ('warning' as const) : null,
        attentionLabel: `${summary.rented} عربية مؤجرة`,
      },
      {
        id: 'reserved',
        label: 'محجوزة',
        attention: summary.reserved > 0 ? ('warning' as const) : null,
        attentionLabel: 'حجوزات بانتظار التسليم',
      },
      {
        id: 'maintenance',
        label: 'صيانة',
        attention: summary.maintenance > 0 ? ('critical' as const) : null,
        attentionLabel: 'عربيات في الصيانة',
      },
      {
        id: 'expiring',
        label: 'تأجير قارب الانتهاء',
        attention: 'warning' as const,
        attentionLabel: `متأخر + خلال ${withinDays} يوم`,
      },
      {
        id: 'license_expiring',
        label: 'رخص قاربت الانتهاء',
        attention: summary.license_expiring > 0 ? ('warning' as const) : null,
        attentionLabel: `${summary.license_expiring} رخصة خلال ${LICENSE_EXPIRING_DEFAULT_DAYS} يوماً أو أقل`,
      },
      {
        id: 'sim_recharge',
        label: 'شحن شرائح التتبع',
        attention: summary.sim_recharge > 0 ? ('warning' as const) : null,
        attentionLabel: `${summary.sim_recharge} شريحة خلال ${SIM_RECHARGE_DEFAULT_DAYS} يوماً أو أقل`,
      },
      {
        id: 'owner_agreement_expiring',
        label: 'عقود ملاك قاربت الانتهاء',
        attention: summary.owner_agreement_expiring > 0 ? ('warning' as const) : null,
        attentionLabel: `${summary.owner_agreement_expiring} عقد خلال ${OWNER_AGREEMENT_DEFAULT_DAYS} يوماً أو أقل`,
      },
    ],
    [
      summary.rented, summary.reserved, summary.maintenance,
      summary.license_expiring, summary.sim_recharge, summary.owner_agreement_expiring, withinDays,
    ],
  )

  async function load(
    nextSearch = search,
    nextChip = chip,
    days = withinDays,
    licenseDays = licenseWithinDays,
    simDays = simWithinDays,
    agreementDays = agreementWithinDays,
    nextPage = page,
  ) {
    const isCurrent = beginRequest()
    setLoading(true)
    setError('')
    try {
      const qs = new URLSearchParams()
      qs.set('page', String(nextPage))
      qs.set('per_page', String(LIST_PER_PAGE))
      if (nextSearch.trim()) qs.set('search', nextSearch.trim())
      // من/إلى بدون حالة صريحة = عربيات بلا حجز في المدة (حتى من تاب الكل).
      const periodActive = Boolean(dateFrom || dateTo)
      const effectiveStatus = statusFilter
        || (nextChip !== 'all' ? nextChip : '')
        || (periodActive ? 'available' : '')
      if (effectiveStatus) qs.set('status', effectiveStatus)
      if (nextChip === 'expiring' && !statusFilter) qs.set('within_days', String(days))
      if (nextChip === 'license_expiring' && !statusFilter) qs.set('within_days', String(licenseDays))
      if (nextChip === 'sim_recharge' && !statusFilter && simDueOnly) {
        qs.set('due_only', '1')
        qs.set('within_days', String(simDays))
      }
      if (nextChip === 'owner_agreement_expiring' && !statusFilter) qs.set('within_days', String(agreementDays))
      // من/إلى: نافذة توفر/حجز/تأجير — تُرسل مع كل التابات؛ الـAPI يطبّقها على المتاح/المحجوز/المؤجر.
      if (dateFrom) qs.set('from', dateFrom)
      if (dateTo) qs.set('to', dateTo)
      if (sort) qs.set('sort', sort)
      if (ownerFilter) qs.set('owner_id', ownerFilter)
      const res = await api<{
        data: Vehicle[]
        summary: typeof summary
        meta?: { current_page: number; last_page: number; total: number }
      }>(`/vehicles?${qs}`)
      if (!isCurrent()) return
      setRows(res.data)
      setMeta({
        current_page: res.meta?.current_page ?? nextPage,
        last_page: res.meta?.last_page ?? 1,
        total: res.meta?.total ?? res.data.length,
      })
      setPage(res.meta?.current_page ?? nextPage)
      const s = res.summary
      setSummary({
        total: s.total ?? 0,
        available: s.available ?? 0,
        rented: s.rented ?? 0,
        reserved: s.reserved ?? 0,
        maintenance: s.maintenance ?? 0,
        license_expiring: s.license_expiring ?? 0,
        sim_recharge: s.sim_recharge ?? 0,
        owner_agreement_expiring: s.owner_agreement_expiring ?? 0,
      })
    } catch (e) {
      if (!isCurrent()) return
      setError((e as ApiError).message)
    } finally {
      if (isCurrent()) setLoading(false)
    }
  }

  useEffect(() => {
    if (!canView) {
      setLoading(false)
      setRows([])
      setError('')
      return
    }
    const t = window.setTimeout(() => void load(), 250)
    return () => window.clearTimeout(t)
  }, [canView, search, chip, withinDays, licenseWithinDays, simWithinDays, simDueOnly, agreementWithinDays, page, dateFrom, dateTo, statusFilter, sort, ownerFilter])

  const columns: DataColumn<Vehicle>[] = useMemo(() => {
    if (chip === 'owner_agreement_expiring') {
      return [
        photoColumn,
        {
          id: 'plate',
          header: 'رقم العربية',
          cell: (v) => (
            <>
              <strong className="rpm-table__primary tabular-nums">{v.plate}</strong>
              <span className="rpm-table__sub">{v.brand} {v.model}</span>
            </>
          ),
          sortValue: (v) => v.plate,
          mobile: 'title',
        },
        {
          id: 'owner',
          header: 'المالك',
          cell: (v) => v.owner?.full_name || '—',
          sortValue: (v) => v.owner?.full_name || '',
        },
        {
          id: 'agreement_start',
          header: 'البداية',
          cell: (v) => (v.owner_agreement_starts_on ? formatDate(v.owner_agreement_starts_on) : '—'),
          sortValue: (v) => v.owner_agreement_starts_on || '',
        },
        {
          id: 'agreement_end',
          header: 'النهاية',
          cell: (v) => (v.owner_agreement_ends_on ? formatDate(v.owner_agreement_ends_on) : '—'),
          sortValue: (v) => v.owner_agreement_ends_on || '',
          mobile: 'badge',
        },
        {
          id: 'owner_amount',
          header: 'الشهري',
          cell: (v) => (v.owner_monthly_amount != null ? formatMoney(v.owner_monthly_amount) : '—'),
          sortValue: (v) => v.owner_monthly_amount ?? 0,
          mobile: 'hidden',
        },
      ]
    }

    if (chip === 'sim_recharge') {
      return [
        photoColumn,
        {
          id: 'plate',
          header: 'العربية',
          cell: (v) => (
            <>
              <strong className="rpm-table__primary tabular-nums">{v.plate}</strong>
              <span className="rpm-table__sub">{v.brand} {v.model}</span>
            </>
          ),
          sortValue: (v) => v.plate,
          mobile: 'title',
        },
        {
          id: 'sim',
          header: 'رقم الشريحة',
          cell: (v) => (
            <strong className="vh-sim-num tabular-nums" dir="ltr">{v.tracker_sim_number || '—'}</strong>
          ),
          sortValue: (v) => v.tracker_sim_number || '',
          wide: true,
        },
        {
          id: 'last_recharge',
          header: 'آخر شحن',
          cell: (v) => (
            <>
              <strong>{v.tracker_sim_last_recharged_on ? formatDate(v.tracker_sim_last_recharged_on) : '—'}</strong>
              {v.tracker_sim_last_recharge_amount != null ? (
                <span className="rpm-table__sub">{formatMoney(v.tracker_sim_last_recharge_amount)}</span>
              ) : null}
            </>
          ),
          sortValue: (v) => v.tracker_sim_last_recharged_on || '',
          wide: true,
        },
        {
          id: 'next_recharge',
          header: 'الشحن القادم',
          cell: (v) => (
            <Badge tone="warning" dot={false}>
              {v.tracker_sim_next_recharge_on ? formatDate(v.tracker_sim_next_recharge_on) : '—'}
            </Badge>
          ),
          sortValue: (v) => v.tracker_sim_next_recharge_on || '',
          mobile: 'badge',
        },
        {
          id: 'device',
          header: 'جهاز التتبع',
          cell: (v) => v.tracker_device_number || '—',
          sortValue: (v) => v.tracker_device_number || '',
          mobile: 'hidden',
        },
      ]
    }

    return [
      photoColumn,
      {
        id: 'vehicle',
        header: 'العربية',
        cell: (v) => (
          <>
            <strong className="rpm-table__primary">{v.brand} {v.model}</strong>
            <span className="rpm-table__sub">{v.year} · {v.fuel_type}</span>
          </>
        ),
        sortValue: (v) => `${v.brand} ${v.model}`,
        mobile: 'title',
      },
      {
        id: 'code',
        header: 'الكود',
        cell: (v) => <span className="rpm-table__code">{v.code}</span>,
        sortValue: (v) => v.code,
      },
      { id: 'plate', header: 'اللوحة', cell: (v) => v.plate, sortValue: (v) => v.plate },
      { id: 'category', header: 'الفئة', cell: (v) => v.category, sortValue: (v) => v.category, mobile: 'hidden' },
      {
        id: 'year',
        header: 'السنة',
        cell: (v) => <span className="tabular-nums">{v.year}</span>,
        sortValue: (v) => v.year,
        mobile: 'hidden',
      },
      {
        id: 'status',
        header: 'الحالة',
        cell: (v) => (
          <div style={{ display: 'flex', flexDirection: 'column', gap: '0.25rem', alignItems: 'flex-start' }}>
            <StatusPill status={v.status} label={statusLabel[v.status] || v.status} />
            {chip === 'expiring' && v.active_contract_ends_at ? (
              <span className="rpm-table__sub">
                {new Date(v.active_contract_ends_at).getTime() < Date.now()
                  ? `متأخر · كان ${formatDate(v.active_contract_ends_at)}`
                  : `ينتهي ${formatDate(v.active_contract_ends_at)}`}
              </span>
            ) : null}
            {chip === 'license_expiring' && v.license_expires_on ? (
              <span className="rpm-table__sub">الرخصة {formatDate(v.license_expires_on)}</span>
            ) : null}
          </div>
        ),
        sortValue: (v) => v.license_expires_on || v.active_contract_ends_at || v.status,
        mobile: 'badge',
      },
      {
        id: 'odometer',
        header: 'العداد',
        cell: (v) => `${formatNumber(v.odometer)} كم`,
        sortValue: (v) => Number(v.odometer),
      },
      {
        id: 'deposit',
        header: 'التأمين',
        cell: (v) => formatMoney(v.default_deposit),
        sortValue: (v) => Number(v.default_deposit),
        mobile: 'hidden',
      },
      {
        id: 'rate',
        header: 'اليومي',
        cell: (v) => formatMoney(v.daily_rate),
        sortValue: (v) => Number(v.daily_rate),
      },
      {
        id: 'owner',
        header: 'المالك',
        cell: (v) => v.owner?.full_name || 'الشركة',
        sortValue: (v) => v.owner?.full_name || 'الشركة',
        mobile: 'hidden',
      },
    ]
  }, [chip])

  async function openEdit(v: Vehicle) {
    try {
      const res = await api<{ data: Vehicle }>(`/vehicles/${v.id}`)
      setEditVehicle(res.data)
    } catch {
      setEditVehicle(v)
    }
  }

  function openSimRecharge(v: Vehicle) {
    const cycle = v.tracker_sim_recharge_cycle_days && v.tracker_sim_recharge_cycle_days > 0
      ? v.tracker_sim_recharge_cycle_days
      : 30
    const last = todayIso()
    setSimTarget(v)
    setSimAmount(v.tracker_sim_last_recharge_amount != null ? String(v.tracker_sim_last_recharge_amount) : '')
    setSimRechargedOn(last)
    setSimNextOn(addDaysIso(last, cycle))
    setSimNotes('')
    setSimFieldErrors({})
  }

  async function saveSimRecharge() {
    if (!simTarget) return
    const amount = Number(simAmount)
    const errors: Record<string, string> = {}
    if (!Number.isFinite(amount) || amount < 1) errors.amount = 'أدخل مبلغ الشحن.'
    if (!simRechargedOn) errors.recharged_on = 'تاريخ الشحن مطلوب.'
    if (!simNextOn) errors.next_recharge_on = 'ميعاد الشحن القادم مطلوب.'
    if (simRechargedOn && simNextOn && simNextOn < simRechargedOn) {
      errors.next_recharge_on = 'الميعاد القادم لا يسبق تاريخ الشحن.'
    }
    setSimFieldErrors(errors)
    if (Object.keys(errors).length > 0) return

    setSimSaving(true)
    try {
      const res = await api<{ message?: string }>(`/vehicles/${simTarget.id}/sim-recharge`, {
        method: 'POST',
        json: {
          amount: Math.round(amount),
          recharged_on: simRechargedOn,
          next_recharge_on: simNextOn,
          notes: simNotes.trim() || null,
        },
      })
      toast.success(res.message || `تم تسجيل الشحن · القادم ${formatDate(simNextOn)}`)
      setSimTarget(null)
      void load()
    } catch (e) {
      const err = e as ApiError
      if (err.errors) {
        const next: Record<string, string> = {}
        for (const [k, msgs] of Object.entries(err.errors)) next[k] = msgs[0] || err.message
        setSimFieldErrors(next)
      }
      toast.error(err.message || 'تعذّر تسجيل الشحن.')
    } finally {
      setSimSaving(false)
    }
  }

  async function shareVehicleOnWhatsApp(v: Vehicle) {
    try {
      await shareVehicleWhatsApp(v.id)
    } catch (e) {
      toast.error(shareVehicleWhatsAppError(e))
    }
  }

  function vehicleMenu(v: Vehicle): MenuItem[] {
    const items: MenuItem[] = [
      { id: 'open', label: 'فتح الملف الكامل', icon: <IconEye size={16} />, onSelect: () => openVehicle(v.id) },
      { id: 'edit', label: 'تعديل بيانات العربية', icon: <IconEdit size={16} />, onSelect: () => void openEdit(v) },
      { id: 'whatsapp', label: 'مشاركة واتساب', icon: <IconClipboard size={16} />, onSelect: () => void shareVehicleOnWhatsApp(v) },
    ]
    if (chip === 'sim_recharge' || v.tracker_sim_number) {
      items.push({
        id: 'copy-sim',
        label: 'نسخ رقم الشريحة',
        icon: <IconClipboard size={16} />,
        onSelect: () => {
          if (!v.tracker_sim_number) {
            toast.error('لا يوجد رقم شريحة.')
            return
          }
          void navigator.clipboard?.writeText(v.tracker_sim_number).then(
            () => toast.success('تم نسخ رقم الشريحة.'),
            () => toast.error('تعذّر النسخ.'),
          )
        },
      })
      items.push({
        id: 'mark-sim',
        label: 'شحن الشريحة',
        icon: <IconCheck size={16} />,
        onSelect: () => openSimRecharge(v),
      })
    }
    items.push(
      { id: 'calendar', label: 'تقويم العربيات', icon: <IconCalendar size={16} />, onSelect: () => navigate('/calendar') },
      {
        id: 'copy',
        label: 'نسخ رقم اللوحة',
        icon: <IconClipboard size={16} />,
        onSelect: () => {
          void navigator.clipboard?.writeText(v.plate).then(
            () => toast.success('تم نسخ رقم اللوحة.'),
            () => toast.error('تعذّر النسخ.'),
          )
        },
      },
    )
    return items
  }

  function applyCustomDays() {
    const n = Number(customDays)
    if (!Number.isFinite(n) || n < 0 || n > 60) {
      toast.error('أدخل عدد أيام بين 0 و 60.')
      return
    }
    setWithinDays(Math.round(n))
    setPage(1)
  }

  function applyLicenseCustomDays() {
    const n = Number(licenseCustomDays)
    if (!Number.isFinite(n) || n < 0 || n > 90) {
      toast.error('أدخل عدد أيام بين 0 و 90.')
      return
    }
    setLicenseWithinDays(Math.round(n))
    setPage(1)
  }

  function applySimCustomDays() {
    const n = Number(simCustomDays)
    if (!Number.isFinite(n) || n < 0 || n > 90) {
      toast.error('أدخل عدد أيام بين 0 و 90.')
      return
    }
    setSimWithinDays(Math.round(n))
    setPage(1)
  }

  function applyAgreementCustomDays() {
    const n = Number(agreementCustomDays)
    if (!Number.isFinite(n) || n < 0 || n > 120) {
      toast.error('أدخل عدد أيام بين 0 و 120.')
      return
    }
    setAgreementWithinDays(Math.round(n))
    setPage(1)
  }

  if (!canView && canCreate) {
    return (
      <div className="rpm-stack">
        <PageHeader
          title="العربيات"
          subtitle="صلاحية إضافة عربية بدون عرض القائمة"
          action={<Button onClick={() => setOpen(true)}>إضافة عربية</Button>}
          mobileFab
        />
        <Fab label="إضافة عربية" onClick={() => setOpen(true)} />
        <EmptyState
          title="إضافة عربية فقط"
          description="يمكنك تسجيل عربية جديدة من هنا دون صلاحية عرض بيانات الأسطول."
          action={<Button onClick={() => setOpen(true)}>إضافة عربية</Button>}
        />
        <VehicleFormSheet
          open={open}
          mode="create"
          onClose={() => setOpen(false)}
          onSaved={() => setOpen(false)}
        />
      </div>
    )
  }

  return (
    <div className="rpm-stack">
      <PageHeader
        title="العربيات"
        subtitle="أسطول التشغيل — اضغط عرض لفتح الملف الكامل"
        action={canCreate ? <Button onClick={() => setOpen(true)}>إضافة عربية</Button> : null}
        mobileFab={canCreate}
      />
      {canCreate ? <Fab label="إضافة عربية" onClick={() => setOpen(true)} /> : null}

      <MetricCardGrid
        label="ملخص الأسطول"
        mobile="scroll"
        items={[
          { id: 'total', label: 'إجمالي الأسطول', value: summary.total, icon: <IconCar size={16} /> },
          {
            id: 'available', label: 'متاحة', value: summary.available, tone: 'success', icon: <IconCheck size={16} />,
            hint: summary.total ? `${Math.round((summary.available / summary.total) * 100)}% من الأسطول` : undefined,
          },
          {
            id: 'rented', label: 'مؤجرة', value: summary.rented, tone: 'info', icon: <IconKey size={16} />,
            hint: summary.total ? `إشغال ${Math.round((summary.rented / summary.total) * 100)}%` : undefined,
          },
          { id: 'reserved', label: 'محجوزة', value: summary.reserved, tone: 'warning', icon: <IconCalendar size={16} /> },
          { id: 'maintenance', label: 'في الصيانة', value: summary.maintenance, tone: 'danger', icon: <IconWrench size={16} /> },
        ]}
      />

      <FilterBar
        search={search}
        onSearchChange={(v) => { setSearch(v); setPage(1) }}
        chips={chips}
        activeChip={chip}
        onChipChange={(id) => { setChip(id); setPage(1) }}
        placeholder="بحث بالكود أو اللوحة أو الموديل أو المالك…"
      />

      <CollapsibleFilters
        label="فلاتر المدة والحالة"
        activeCount={[dateFrom, dateTo, statusFilter, sort, ownerFilter].filter(Boolean).length}
        onClear={() => patchFilters({ from: null, to: null, status_filter: null, sort: null, owner_id: null })}
        hint={dateFrom || dateTo
          ? 'من/إلى يعرض العربيات اللي معلههاش حجز أو تأجير يتقاطع مع المدة دي.'
          : undefined}
      >
        <DateField
          label="من تاريخ"
          value={dateFrom}
          onChange={(e) => patchFilters({ from: e.target.value })}
        />
        <DateField
          label="إلى تاريخ"
          value={dateTo}
          onChange={(e) => patchFilters({ to: e.target.value })}
        />
        <SelectField
          label="الحالة"
          options={STATUS_FILTER_OPTIONS}
          value={statusFilter}
          onChange={(e) => patchFilters({ status_filter: e.target.value })}
          placeholder="كل الحالات"
        />
        <SelectField
          label="الترتيب"
          options={SORT_OPTIONS}
          value={sort}
          onChange={(e) => patchFilters({ sort: e.target.value })}
          placeholder="الترتيب الافتراضي"
        />
        {canOwners ? (
          <SelectField
            label="المالك"
            searchable
            searchPlaceholder="بحث عن مالك…"
            options={ownerOptions}
            value={ownerFilter}
            onChange={(e) => patchFilters({ owner_id: e.target.value })}
            placeholder="كل الملاك"
          />
        ) : null}
      </CollapsibleFilters>

      {chip === 'expiring' ? (
        <div className="vh-expiring-bar" role="group" aria-label="نافذة قرب انتهاء التأجير">
          <span className="vh-expiring-bar__label">خلال:</span>
          <div className="vh-expiring-bar__pills">
            {EXPIRING_PRESETS.map((d) => (
              <Button
                key={d}
                type="button"
                size="sm"
                variant={withinDays === d && customDays === '' ? 'accent' : 'secondary'}
                onClick={() => { setWithinDays(d); setCustomDays(''); setPage(1) }}
              >
                {d === 1 ? '1 يوم' : d === 2 ? '2 يوم' : `${d} أيام`}
              </Button>
            ))}
          </div>
          <span className="vh-expiring-bar__sep" aria-hidden />
          <label className="vh-expiring-bar__custom">
            <span className="vh-expiring-bar__custom-label">مخصص:</span>
            <input
              className="vh-expiring-bar__input"
              type="number"
              min={0}
              max={60}
              value={customDays}
              placeholder={String(withinDays)}
              onChange={(e) => setCustomDays(e.target.value)}
              onBlur={() => { if (customDays !== '') applyCustomDays() }}
              onKeyDown={(e) => { if (e.key === 'Enter') applyCustomDays() }}
              aria-label="عدد الأيام المخصص"
            />
            <span className="vh-expiring-bar__unit">يوم</span>
          </label>
        </div>
      ) : null}

      {chip === 'license_expiring' ? (
        <div className="vh-expiring-bar" role="group" aria-label="نافذة قرب انتهاء رخصة التسيير">
          <span className="vh-expiring-bar__label">خلال:</span>
          <div className="vh-expiring-bar__pills">
            {LICENSE_EXPIRING_PRESETS.map((d) => (
              <Button
                key={d}
                type="button"
                size="sm"
                variant={licenseWithinDays === d && licenseCustomDays === '' ? 'accent' : 'secondary'}
                onClick={() => { setLicenseWithinDays(d); setLicenseCustomDays(''); setPage(1) }}
              >
                {d} يوماً
              </Button>
            ))}
          </div>
          <span className="vh-expiring-bar__sep" aria-hidden />
          <label className="vh-expiring-bar__custom">
            <span className="vh-expiring-bar__custom-label">مخصص:</span>
            <input
              className="vh-expiring-bar__input"
              type="number"
              min={0}
              max={90}
              value={licenseCustomDays}
              placeholder={String(licenseWithinDays)}
              onChange={(e) => setLicenseCustomDays(e.target.value)}
              onBlur={() => { if (licenseCustomDays !== '') applyLicenseCustomDays() }}
              onKeyDown={(e) => { if (e.key === 'Enter') applyLicenseCustomDays() }}
              aria-label="عدد أيام قرب انتهاء الرخصة"
            />
            <span className="vh-expiring-bar__unit">يوم</span>
          </label>
        </div>
      ) : null}

      {chip === 'sim_recharge' ? (
        <div className="vh-expiring-bar" role="group" aria-label="فلتر شرائح التتبع">
          <span className="vh-expiring-bar__label">عرض:</span>
          <div className="vh-expiring-bar__pills">
            <Button
              type="button"
              size="sm"
              variant={!simDueOnly ? 'accent' : 'secondary'}
              onClick={() => { setSimDueOnly(false); setPage(1) }}
            >
              كل الشرائح
            </Button>
            <Button
              type="button"
              size="sm"
              variant={simDueOnly ? 'accent' : 'secondary'}
              onClick={() => { setSimDueOnly(true); setPage(1) }}
            >
              مستحق قريباً
            </Button>
          </div>
          {simDueOnly ? (
            <>
              <span className="vh-expiring-bar__sep" aria-hidden />
              <span className="vh-expiring-bar__label">خلال:</span>
              <div className="vh-expiring-bar__pills">
                {SIM_RECHARGE_PRESETS.map((d) => (
                  <Button
                    key={d}
                    type="button"
                    size="sm"
                    variant={simWithinDays === d && simCustomDays === '' ? 'accent' : 'secondary'}
                    onClick={() => { setSimWithinDays(d); setSimCustomDays(''); setPage(1) }}
                  >
                    {d} يوماً
                  </Button>
                ))}
              </div>
              <span className="vh-expiring-bar__sep" aria-hidden />
              <label className="vh-expiring-bar__custom">
                <span className="vh-expiring-bar__custom-label">مخصص:</span>
                <input
                  className="vh-expiring-bar__input"
                  type="number"
                  min={0}
                  max={90}
                  value={simCustomDays}
                  placeholder={String(simWithinDays)}
                  onChange={(e) => setSimCustomDays(e.target.value)}
                  onBlur={() => { if (simCustomDays !== '') applySimCustomDays() }}
                  onKeyDown={(e) => { if (e.key === 'Enter') applySimCustomDays() }}
                  aria-label="عدد أيام قرب شحن الشريحة"
                />
                <span className="vh-expiring-bar__unit">يوم</span>
              </label>
            </>
          ) : null}
        </div>
      ) : null}

      {chip === 'owner_agreement_expiring' ? (
        <div className="vh-expiring-bar" role="group" aria-label="نافذة قرب انتهاء عقد المالك">
          <span className="vh-expiring-bar__label">خلال:</span>
          <div className="vh-expiring-bar__pills">
            {OWNER_AGREEMENT_PRESETS.map((d) => (
              <Button
                key={d}
                type="button"
                size="sm"
                variant={agreementWithinDays === d && agreementCustomDays === '' ? 'accent' : 'secondary'}
                onClick={() => { setAgreementWithinDays(d); setAgreementCustomDays(''); setPage(1) }}
              >
                {d} يوماً
              </Button>
            ))}
          </div>
          <span className="vh-expiring-bar__sep" aria-hidden />
          <label className="vh-expiring-bar__custom">
            <span className="vh-expiring-bar__custom-label">مخصص:</span>
            <input
              className="vh-expiring-bar__input"
              type="number"
              min={0}
              max={120}
              value={agreementCustomDays}
              placeholder={String(agreementWithinDays)}
              onChange={(e) => setAgreementCustomDays(e.target.value)}
              onBlur={() => { if (agreementCustomDays !== '') applyAgreementCustomDays() }}
              onKeyDown={(e) => { if (e.key === 'Enter') applyAgreementCustomDays() }}
              aria-label="عدد أيام قرب انتهاء عقد المالك"
            />
            <span className="vh-expiring-bar__unit">يوم</span>
          </label>
        </div>
      ) : null}

      {error && rows.length === 0 ? (
        <ErrorState title="تعذّر تحميل العربيات" description={error} action={<Button onClick={() => void load()}>إعادة المحاولة</Button>} />
      ) : (
        <>
      {error ? (
        <ErrorState title="تعذّر تحديث العربيات" description={error} action={<Button onClick={() => void load()}>إعادة المحاولة</Button>} />
      ) : null}
        <DataTable
          label="العربيات"
          rows={rows}
          columns={columns}
          rowKey={(v) => v.id}
          rowLabel={(v) => `${v.brand} ${v.model} · ${v.plate}`}
          loading={loading}
          onRowClick={(v) => openVehicle(v.id)}
          rowActions={vehicleMenu}
          emptyTitle="لا توجد عربيات مطابقة"
          emptyDescription="جرّب كلمة بحث أخرى أو غيّر فلتر الحالة."
          serverPagination={{
            page: meta.current_page,
            lastPage: meta.last_page,
            total: meta.total,
            perPage: LIST_PER_PAGE,
            onPageChange: setPage,
          }}
        />
        </>
      )}

      <VehicleFormSheet
        open={open}
        mode="create"
        onClose={() => setOpen(false)}
        onSaved={(id) => {
          void load()
          if (id) navigate(`/vehicles/${id}`)
        }}
      />

      <VehicleFormSheet
        open={!!editVehicle}
        mode="edit"
        vehicleId={editVehicle?.id}
        initial={editVehicle}
        onClose={() => setEditVehicle(null)}
        onSaved={() => {
          setEditVehicle(null)
          void load()
        }}
      />

      <Sheet
        open={!!simTarget}
        title={simTarget ? `شحن شريحة · ${simTarget.plate}` : 'شحن الشريحة'}
        onClose={() => setSimTarget(null)}
        footer={
          <>
            <Button loading={simSaving} onClick={() => void saveSimRecharge()}>حفظ الشحن</Button>
            <Button variant="secondary" onClick={() => setSimTarget(null)}>إلغاء</Button>
          </>
        }
      >
        <div className="rpm-form-grid">
          {simTarget?.tracker_sim_number ? (
            <p className="muted" style={{ margin: 0 }} dir="ltr">
              الشريحة: {simTarget.tracker_sim_number}
            </p>
          ) : null}
          <MoneyField
            label="مبلغ الشحن"
            required
            value={simAmount}
            error={simFieldErrors.amount}
            onChange={(e) => setSimAmount(e.target.value)}
          />
          <DateField
            label="تاريخ الشحن"
            required
            value={simRechargedOn}
            error={simFieldErrors.recharged_on}
            onChange={(e) => {
              const last = e.target.value
              const cycle = simTarget?.tracker_sim_recharge_cycle_days && simTarget.tracker_sim_recharge_cycle_days > 0
                ? simTarget.tracker_sim_recharge_cycle_days
                : 30
              setSimRechargedOn(last)
              if (last) setSimNextOn(addDaysIso(last, cycle))
            }}
          />
          <DateField
            label="ميعاد الشحن القادم"
            required
            value={simNextOn}
            error={simFieldErrors.next_recharge_on}
            onChange={(e) => setSimNextOn(e.target.value)}
            hint="يُحدَّث تنبيه الشحن القادم وفق هذا التاريخ"
          />
          <TextAreaField
            label="ملاحظة"
            value={simNotes}
            onChange={(e) => setSimNotes(e.target.value)}
          />
        </div>
      </Sheet>
    </div>
  )
}
