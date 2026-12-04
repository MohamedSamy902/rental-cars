import { useEffect, useMemo, useState } from 'react'
import { useLocation, useNavigate, useSearchParams } from 'react-router-dom'
import { detailNavState } from '@/shared/lib/detailNav'
import { pinScrollForNavigation, readScrollY, routeScrollKey } from '@/shared/lib/scrollMemory'
import { api, type ApiError } from '@/shared/api/client'
import { formatDate, formatMoney } from '@/shared/lib/format'
import { useLatestRequest } from '@/shared/lib/useLatestRequest'
import { useQueryTab } from '@/shared/lib/useQueryTab'
import { useSharedAttentionSignals } from '@/shared/lib/useAttentionSignals'
import { useAuth } from '@/shared/auth/AuthContext'
import {
  PageHeader, MetricCardGrid, FilterBar, CollapsibleFilters, Button, StatusPill, Fab, DataTable, RentalProgressBar,
  EmptyState, ErrorState, IconClipboard, IconAlert, IconCheck, IconKey, PhoneActions, VehicleListPhoto, useToast,
  DateField, SelectField,
  type DataColumn,
} from '@/shared/ui'
import { useNewContract } from '@/shared/contracts/newContractContext'
import {
  contractMenu, DepositBadge, statusLabel, type Contract,
} from '@/shared/contracts/contractModel'
import { ContractActionSheet } from '@/shared/contracts/ContractActionSheet'
import { useContractLifecycle } from '@/shared/contracts/useContractLifecycle'
import { useContractPrint } from '@/shared/contracts/ContractPrintSheet'
import { shareContractInvoiceWhatsApp } from '@/shared/contracts/shareContractInvoice'
import './pages.css'
import './BookingsPage.css'

const BookingsPageTabs = ['all', 'due_receive', 'overdue_handover', 'handover_today', 'upcoming', 'pending', 'approved', 'active', 'completed', 'with_balance', 'cancelled'] as const
const SPECIAL_TABS = new Set(['upcoming', 'handover_today', 'overdue_handover', 'due_receive', 'with_balance'])
const STATUS_FILTER_OPTIONS = [
  { value: '', label: 'كل الحالات' },
  { value: 'pending', label: statusLabel.pending },
  { value: 'approved', label: statusLabel.approved },
  { value: 'active', label: statusLabel.active },
  { value: 'completed', label: statusLabel.completed },
  { value: 'cancelled', label: statusLabel.cancelled },
]
const SORT_OPTIONS = [
  { value: '', label: 'الترتيب الافتراضي' },
  { value: 'id_desc', label: 'الأحدث أولاً' },
  { value: 'id_asc', label: 'الأقدم أولاً' },
  { value: 'starts_at_asc', label: 'بداية الإيجار ↑' },
  { value: 'starts_at_desc', label: 'بداية الإيجار ↓' },
  { value: 'ends_at_asc', label: 'نهاية الإيجار ↑' },
  { value: 'ends_at_desc', label: 'نهاية الإيجار ↓' },
]
const ALLOWED_SORT = new Set(['id_desc', 'id_asc', 'starts_at_asc', 'starts_at_desc', 'ends_at_asc', 'ends_at_desc'])
const ALLOWED_STATUS = new Set(['pending', 'approved', 'active', 'completed', 'cancelled'])

/** استعجال الاستلام لتاب «تحتاج استلام». */
function receiveUrgency(plannedEndsAt?: string | null): 'overdue' | 'today' | 'tomorrow' | null {
  if (!plannedEndsAt) return null
  const end = new Date(plannedEndsAt)
  if (Number.isNaN(end.getTime())) return null
  const now = new Date()
  if (end.getTime() < now.getTime()) return 'overdue'
  const startToday = new Date(now.getFullYear(), now.getMonth(), now.getDate())
  const startTomorrow = new Date(startToday)
  startTomorrow.setDate(startTomorrow.getDate() + 1)
  const startDayAfter = new Date(startToday)
  startDayAfter.setDate(startDayAfter.getDate() + 2)
  if (end >= startToday && end < startTomorrow) return 'today'
  if (end >= startTomorrow && end < startDayAfter) return 'tomorrow'
  return null
}

const receiveUrgencyLabel: Record<'overdue' | 'today' | 'tomorrow', string> = {
  overdue: 'متأخر',
  today: 'اليوم',
  tomorrow: 'بكرة',
}

type PageMeta = { current_page: number; last_page: number; total: number }
const LIST_PER_PAGE = 20

export function BookingsPage() {
  const navigate = useNavigate()
  const location = useLocation()
  const { can, isIntegrator } = useAuth()
  const canView = can('contracts.view')
  const canCreate = can('contracts.create')
  const [searchParams, setSearchParams] = useSearchParams()
  const openContract = (id: number) => {
    pinScrollForNavigation(routeScrollKey(location.pathname, location.search), readScrollY())
    navigate(`/contracts/${id}`, { state: detailNavState(location.pathname, location.search) })
  }
  const [rows, setRows] = useState<Contract[]>([])
  const [page, setPage] = useState(1)
  const [meta, setMeta] = useState<PageMeta>({ current_page: 1, last_page: 1, total: 0 })
  const [summary, setSummary] = useState({
    total: 0, pending: 0, approved: 0, active: 0, completed: 0, upcoming: 0,
    handover_today: 0, overdue_handover: 0, due_receive: 0, with_balance: 0,
  })
  const [search, setSearch] = useState('')
  const [chip, setChip] = useQueryTab({ allowed: BookingsPageTabs, defaultValue: 'all' })
  const dateFrom = searchParams.get('from') || ''
  const dateTo = searchParams.get('to') || ''
  const statusFilterRaw = searchParams.get('status_filter') || ''
  const statusFilter = ALLOWED_STATUS.has(statusFilterRaw) ? statusFilterRaw : ''
  const sortRaw = searchParams.get('sort') || ''
  const sort = ALLOWED_SORT.has(sortRaw) ? sortRaw : ''
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const beginRequest = useLatestRequest()
  const { openNewContract, createdVersion } = useNewContract()
  const life = useContractLifecycle(() => void load(page))
  const { openPrint, printSheet } = useContractPrint()
  const toast = useToast()
  const { counts: attention } = useSharedAttentionSignals()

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

  async function shareInvoice(b: Contract) {
    const result = await shareContractInvoiceWhatsApp({
      contractId: b.id,
      phone: b.customer?.phone,
    })
    if (result.ok) {
      toast.success('تم فتح واتساب بالفاتورة مع رابط يفتح بدون تسجيل دخول.')
    } else {
      toast.error(result.error)
    }
  }

  const chips = useMemo(
    () => [
      { id: 'all', label: 'الكل' },
      {
        id: 'due_receive',
        label: 'تحتاج استلام',
        count: summary.due_receive > 0 ? summary.due_receive : null,
        attention: summary.due_receive > 0 ? ('critical' as const) : null,
        attentionLabel: 'متأخر · اليوم · بكرة',
      },
      {
        id: 'overdue_handover',
        label: 'متأخر',
        count: summary.overdue_handover > 0 ? summary.overdue_handover : null,
        attention: summary.overdue_handover > 0 ? ('critical' as const) : null,
        attentionLabel: 'تسليم فائت أو استلام متأخر عن الموعد',
      },
      {
        id: 'handover_today',
        label: 'تسليم العربية',
        attention: summary.handover_today > 0 ? ('warning' as const) : null,
        attentionLabel: 'تسليمات اليوم',
      },
      {
        id: 'upcoming',
        label: 'الحجوزات القادمة',
        attention: summary.upcoming > 0 ? ('warning' as const) : null,
        attentionLabel: 'حجوزات مستقبلية',
      },
      {
        id: 'pending',
        label: 'قيد المراجعة',
        attention: summary.pending > 0 ? ('warning' as const) : null,
        attentionLabel: 'بانتظار موافقة الإدارة',
      },
      {
        id: 'approved',
        label: 'بانتظار التسليم',
        attention: attention.pickups_today > 0 ? ('warning' as const) : null,
        attentionLabel: 'تسليمات اليوم',
      },
      {
        id: 'active',
        label: 'تم التسليم',
        attention:
          attention.overdue_returns > 0
            ? ('critical' as const)
            : attention.returning_today > 0
              ? ('warning' as const)
              : null,
        attentionLabel: attention.overdue_returns > 0 ? 'عقود متأخرة' : 'استلامات اليوم',
      },
      { id: 'completed', label: 'تم الاستلام' },
      {
        id: 'with_balance',
        label: 'فلوس متأجلة',
        count: summary.with_balance > 0 ? summary.with_balance : null,
        attentionLabel: `${summary.with_balance} عقد بمتبقي على العميل`,
      },
      { id: 'cancelled', label: 'تم الإلغاء' },
    ],
    [summary.pending, summary.upcoming, summary.handover_today, summary.overdue_handover, summary.due_receive, summary.with_balance, attention.pickups_today, attention.overdue_returns, attention.returning_today],
  )

  async function load(nextPage = page) {
    const isCurrent = beginRequest()
    setLoading(true)
    setError('')
    try {
      const qs = new URLSearchParams()
      qs.set('page', String(nextPage))
      qs.set('per_page', String(LIST_PER_PAGE))
      if (search.trim()) qs.set('search', search.trim())
      if (SPECIAL_TABS.has(chip)) {
        qs.set('tab', chip)
      } else if (chip !== 'all' && !statusFilter) {
        qs.set('status', chip)
      }
      // حالة صريحة تشتغل مع كل التابات (AND مع التاب).
      if (statusFilter) qs.set('status', statusFilter)
      if (dateFrom) qs.set('from', dateFrom)
      if (dateTo) qs.set('to', dateTo)
      if (sort) qs.set('sort', sort)
      const res = await api<{ data: Contract[]; summary: typeof summary; meta?: PageMeta }>(`/contracts?${qs}`)
      if (!isCurrent()) return
      setRows(res.data)
      setMeta({
        current_page: res.meta?.current_page ?? nextPage,
        last_page: res.meta?.last_page ?? 1,
        total: res.meta?.total ?? res.data.length,
      })
      setPage(res.meta?.current_page ?? nextPage)
      setSummary({
        total: res.summary.total ?? 0,
        pending: res.summary.pending ?? 0,
        approved: res.summary.approved ?? 0,
        active: res.summary.active ?? 0,
        completed: res.summary.completed ?? 0,
        upcoming: res.summary.upcoming ?? 0,
        handover_today: res.summary.handover_today ?? 0,
        overdue_handover: res.summary.overdue_handover ?? 0,
        due_receive: res.summary.due_receive ?? 0,
        with_balance: res.summary.with_balance ?? 0,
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
    const t = window.setTimeout(() => void load(page), 250)
    return () => window.clearTimeout(t)
  }, [canView, search, chip, createdVersion, page, dateFrom, dateTo, statusFilter, sort])

  const wantNew = searchParams.get('new') === '1'
  useEffect(() => {
    if (!wantNew || !canCreate) return
    openNewContract()
    const next = new URLSearchParams(searchParams)
    next.delete('new')
    setSearchParams(next, { replace: true })
  }, [wantNew, canCreate, openNewContract, searchParams, setSearchParams])

  const columns: DataColumn<Contract>[] = [
    {
      id: 'number',
      header: 'رقم العقد',
      cell: (b) => <span className="rpm-table__code">{b.number}</span>,
      sortValue: (b) => b.number,
      mobile: 'title',
    },
    {
      id: 'customer',
      header: 'العميل',
      cell: (b) => (
        <div className="rpm-contract-customer">
          <strong className="rpm-table__primary rpm-contract-customer__name">{b.customer?.full_name || '—'}</strong>
          {b.customer?.phone ? (
            <PhoneActions phone={b.customer.phone} name={b.customer.full_name} compact />
          ) : null}
        </div>
      ),
      sortValue: (b) => b.customer?.full_name,
      mobile: 'subtitle',
    },
    {
      id: 'photo',
      header: 'صورة',
      cell: (b) => (
        <VehicleListPhoto
          url={b.vehicle?.primary_photo_url}
          alt={b.vehicle ? `${b.vehicle.brand} ${b.vehicle.model}` : 'عربية'}
        />
      ),
      mobile: 'thumb',
      width: '4.25rem',
    },
    {
      id: 'vehicle',
      header: 'العربية',
      cell: (b) =>
        b.vehicle ? (
          <div className="rpm-vehicle-cell__text">
            <span className="rpm-table__primary">{b.vehicle.brand} {b.vehicle.model}</span>
            <span className="rpm-table__sub">{b.vehicle.plate}</span>
          </div>
        ) : '—',
      sortValue: (b) => (b.vehicle ? `${b.vehicle.brand} ${b.vehicle.model}` : null),
      wide: true,
    },
    {
      id: 'period',
      header: 'الفترة',
      cell: (b) => {
        const urgency = chip === 'due_receive' ? receiveUrgency(b.planned_ends_at) : null
        return (
          <>
            <span className="rpm-table__primary">{formatDate(b.starts_at)}</span>
            <span className="rpm-table__sub">حتى {formatDate(b.planned_ends_at)}</span>
            {urgency ? (
              <StatusPill
                status={urgency === 'overdue' ? 'cancelled' : urgency === 'today' ? 'pending' : 'approved'}
                label={receiveUrgencyLabel[urgency]}
              />
            ) : null}
          </>
        )
      },
      sortValue: (b) => b.starts_at,
      wide: true,
    },
    {
      id: 'deferred',
      header: 'متأجل',
      cell: (b) => {
        const deferred = Number(b.ledger?.balance ?? 0)
        if (deferred <= 0) {
          return <span className="rpm-table__primary">—</span>
        }
        return (
          <>
            <span className="rpm-table__primary rpm-contract-deferred">{formatMoney(deferred)}</span>
            {b.balance_due_on ? (
              <span className="rpm-table__sub rpm-contract-deferred">{formatDate(b.balance_due_on)}</span>
            ) : (
              <span className="rpm-table__sub rpm-contract-deferred-missing">بلا تاريخ تحصيل</span>
            )}
          </>
        )
      },
      sortValue: (b) => Number(b.ledger?.balance ?? 0),
      mobile: 'fieldBelow',
    },
    {
      id: 'rate',
      header: 'اليومي',
      cell: (b) => formatMoney(b.frozen_daily_rate),
      sortValue: (b) => Number(b.frozen_daily_rate),
      mobile: 'fieldBelow',
    },
    {
      id: 'deposit',
      header: 'التأمين',
      cell: (b) => (
        <DepositBadge
          deposit={b.deposit}
          agreedAmount={b.frozen_agreed_deposit}
          currency={b.frozen_deposit_currency}
        />
      ),
      sortValue: (b) => b.deposit?.original_amount ?? b.frozen_agreed_deposit ?? 0,
      mobile: 'fieldBelow',
    },
    {
      id: 'status',
      header: 'الحالة',
      cell: (b) => <StatusPill status={b.status} label={statusLabel[b.status] || b.status} />,
      sortValue: (b) => b.status,
      mobile: 'badge',
    },
    {
      id: 'progress',
      header: 'التقدّم',
      cell: (b) => <RentalProgressBar progress={b.progress} compact />,
      sortValue: (b) => b.progress?.percent ?? 0,
      wide: true,
      mobile: 'fieldBelow',
    },
  ]

  if (!canView && canCreate) {
    return (
      <div className="rpm-stack">
        <PageHeader
          title="العقود والحجوزات"
          subtitle="صلاحية إضافة عقد بدون عرض القائمة"
          action={<Button onClick={() => openNewContract()}>عقد جديد</Button>}
          mobileFab
        />
        <Fab label="عقد جديد" onClick={() => openNewContract()} />
        <EmptyState
          title="إضافة عقد فقط"
          description="يمكنك إنشاء عقد جديد من هنا دون صلاحية عرض بيانات العقود."
          action={<Button onClick={() => openNewContract()}>عقد جديد</Button>}
        />
      </div>
    )
  }

  return (
    <div className="rpm-stack">
      <PageHeader
        title="العقود والحجوزات"
        subtitle="العقود والحجوزات حسب الحالة"
        action={(
          <div className="rpm-actions-row">
            {isIntegrator ? (
              <Button variant="danger" onClick={() => void life.softPurgeAll()}>مسح كل العقود ناعماً</Button>
            ) : null}
            {canCreate ? <Button onClick={() => openNewContract()}>عقد جديد</Button> : null}
          </div>
        )}
        mobileFab={canCreate}
      />
      {canCreate ? <Fab label="عقد جديد" onClick={() => openNewContract()} /> : null}

      <MetricCardGrid
        label="ملخص العقود"
        items={[
          { id: 'total', label: 'الإجمالي', value: summary.total, icon: <IconClipboard size={16} /> },
          { id: 'pending', label: 'قيد المراجعة', value: summary.pending, tone: 'warning', icon: <IconAlert size={16} /> },
          { id: 'active', label: 'تم التسليم', value: summary.active, tone: 'success', icon: <IconKey size={16} /> },
          { id: 'approved', label: 'بانتظار التسليم', value: summary.approved, tone: 'info', icon: <IconCheck size={16} /> },
        ]}
      />

      <FilterBar
        search={search}
        onSearchChange={(v) => { setSearch(v); setPage(1) }}
        chips={chips}
        activeChip={chip}
        onChipChange={(id) => { setChip(id); setPage(1) }}
        placeholder="بحث برقم العقد أو العميل أو اللوحة…"
      />

      <CollapsibleFilters
        label="فلاتر المدة والحالة"
        activeCount={[dateFrom, dateTo, statusFilter, sort].filter(Boolean).length}
        onClear={() => patchFilters({ from: null, to: null, status_filter: null, sort: null })}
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
      </CollapsibleFilters>

      {error && rows.length === 0 ? (
        <ErrorState title="تعذّر تحميل العقود" description={error} action={<Button onClick={() => void load(page)}>إعادة المحاولة</Button>} />
      ) : (
        <>
      {error ? (
        <ErrorState title="تعذّر تحديث العقود" description={error} action={<Button onClick={() => void load(page)}>إعادة المحاولة</Button>} />
      ) : null}
        <DataTable
          label="العقود"
          rows={rows}
          columns={columns}
          rowKey={(b) => b.id}
          rowLabel={(b) => `عقد ${b.number}`}
          loading={loading}
          onRowClick={(b) => openContract(b.id)}
          rowActions={(b) =>
            contractMenu(b, {
              view: () => openContract(b.id),
              approve: () => void life.approve(b.id),
              openAction: (kind) => void life.openAction(kind, b),
              print: (kind = 'contract') => openPrint(b.id, kind),
              shareInvoice: () => void shareInvoice(b),
              softDelete: () => void life.softDelete(b.id),
              can,
              isIntegrator,
            })
          }
          emptyTitle="لا توجد عقود مطابقة"
          emptyDescription="غيّر البحث أو الفلتر، أو أضف حجزاً جديداً."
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
      {printSheet}
    </div>
  )
}
