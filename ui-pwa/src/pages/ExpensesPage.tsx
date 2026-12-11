import { useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { api, type ApiError } from '@/shared/api/client'
import { useAuth } from '@/shared/auth/AuthContext'
import { formatDate, formatMoney } from '@/shared/lib/format'
import { useQueryTab } from '@/shared/lib/useQueryTab'
import {
  PageHeader, Button, Fab, FilterBar, MetricCardGrid, useToast, DataTable, Badge, EmptyState,
  SelectField, DateField,
  IconReceipt, IconWallet, IconCash, IconEdit, type DataColumn,
} from '@/shared/ui'
import { ExpenseSheet, type ExpenseEditInitial } from '@/shared/forms/ExpenseSheet'
import './pages.css'
import './ExpensesPage.css'

type Expense = ExpenseEditInitial & {
  category: string
  payment_method: string
  from_petty_cash: boolean
  recorded_by_name?: string | null
  employee_name?: string | null
  scope?: 'vehicle' | 'general' | string | null
  period_locked?: boolean
  clearance_status?: string | null
  clearance_no?: number | null
  clearance_on?: string | null
  clearance_label?: string | null
}

type ExpenseSummary = {
  total_topup: number
  total_spent: number
  balance: number
  count: number
  list_spent?: number
  employee_id?: number | null
  employee_name?: string | null
  is_aggregated?: boolean
}

type EmployeeOption = { id: number; name: string; job_title?: string | null }

const methodLabel: Record<string, string> = { cash: 'نقدي', transfer: 'تحويل', card: 'بطاقة', petty_cash: 'عهدة' }
const ExpensesPageTabs = ['all', 'vehicle', 'general'] as const

const columns: DataColumn<Expense>[] = [
  {
    id: 'title',
    header: 'البند',
    cell: (r) => (
      <>
        <strong className="rpm-table__primary">{r.title}</strong>
        {r.notes ? <span className="rpm-table__sub">{r.notes}</span> : null}
      </>
    ),
    sortValue: (r) => r.title,
    mobile: 'title',
  },
  { id: 'date', header: 'التاريخ', cell: (r) => formatDate(r.spent_on), sortValue: (r) => r.spent_on, mobile: 'subtitle' },
  {
    id: 'owner',
    header: 'تبع مين',
    cell: (r) => (
      <div className="exp-owner">
        <strong>{r.employee_name || '—'}</strong>
        <span className="exp-owner__meta">
          {r.from_petty_cash ? 'من عهدته' : (methodLabel[r.payment_method] || r.payment_method)}
          {' · '}
          {r.vehicle_id
            ? (r.vehicle ? `${r.vehicle.plate || r.vehicle.brand || 'عربية'}` : 'عربية')
            : 'مصروف عام'}
        </span>
      </div>
    ),
    sortValue: (r) => r.employee_name || '',
  },
  {
    id: 'clearance',
    header: 'التصفية',
    cell: (r) => {
      if (!r.from_petty_cash) {
        return <span className="exp-clearance-pill exp-clearance-pill--other">مش من عهدة</span>
      }
      const settled = r.clearance_status === 'settled' || r.period_locked
      return (
        <span className={`exp-clearance-pill ${settled ? 'exp-clearance-pill--settled' : 'exp-clearance-pill--open'}`}>
          {r.clearance_label
            || (settled && r.clearance_no
              ? `مُصفَّاة · تصفية #${r.clearance_no}`
              : settled
                ? 'مُصفَّاة'
                : 'مفتوحة · لم تُصفَّ')}
          {settled && r.clearance_on ? (
            <span className="exp-clearance-pill__date">{formatDate(r.clearance_on)}</span>
          ) : null}
        </span>
      )
    },
    sortValue: (r) => r.clearance_no || (r.period_locked ? 1 : 0),
    mobile: 'badge',
  },
  {
    id: 'scope',
    header: 'النطاق',
    cell: (r) => (
      <Badge tone={r.vehicle_id ? 'brand' : 'muted'} dot={false}>
        {r.vehicle_id
          ? (r.vehicle ? `${r.vehicle.plate || r.vehicle.brand || 'عربية'}` : 'عربية')
          : 'عام'}
      </Badge>
    ),
    sortValue: (r) => (r.vehicle_id ? 1 : 0),
  },
  { id: 'category', header: 'التصنيف', cell: (r) => <Badge tone="muted" dot={false}>{r.category}</Badge>, sortValue: (r) => r.category },
  {
    id: 'who',
    header: 'من سجّل',
    cell: (r) => r.recorded_by_name || '—',
    sortValue: (r) => r.recorded_by_name || '',
  },
  { id: 'amount', header: 'المبلغ', cell: (r) => <strong>{formatMoney(r.amount)}</strong>, sortValue: (r) => Number(r.amount) },
]

export function ExpensesPage() {
  const toast = useToast()
  const { can, isIntegrator } = useAuth()
  const canView = can('expenses.view') || can('hr.expenses')
  const canCreate = can('expenses.create') || can('hr.expenses')
  const canReport = can('reports.view') || can('accounting.view') || can('expenses.view') || can('petty_cash.view')
  /** فلتر/دليل كل الموظفين للسوبر أدمن فقط */
  const canBrowseEmployees = isIntegrator
  const [rows, setRows] = useState<Expense[]>([])
  const [summary, setSummary] = useState<ExpenseSummary>({
    total_topup: 0,
    total_spent: 0,
    balance: 0,
    count: 0,
  })
  const [employees, setEmployees] = useState<EmployeeOption[]>([])
  const [employeeId, setEmployeeId] = useState('')
  const [dateFrom, setDateFrom] = useState('')
  const [dateTo, setDateTo] = useState('')
  const [loading, setLoading] = useState(true)
  const [open, setOpen] = useState(false)
  const [editing, setEditing] = useState<ExpenseEditInitial | null>(null)
  const [search, setSearch] = useState('')
  const [debouncedSearch, setDebouncedSearch] = useState('')
  const [page, setPage] = useState(1)
  const [meta, setMeta] = useState({ current_page: 1, last_page: 1, total: 0 })
  const [chip, setChip] = useQueryTab({ allowed: ExpensesPageTabs, defaultValue: 'all' })

  const chips = useMemo(
    () => [
      { id: 'all', label: 'الكل' },
      { id: 'vehicle', label: 'عربيات' },
      { id: 'general', label: 'عام' },
    ],
    [],
  )

  const selectedEmployee = useMemo(
    () => employees.find((e) => String(e.id) === employeeId) || null,
    [employees, employeeId],
  )

  const custodyOwnerLabel = useMemo(() => {
    if (summary.employee_name) return summary.employee_name
    if (selectedEmployee) return selectedEmployee.name
    if (summary.is_aggregated === false && employeeId) return `موظف #${employeeId}`
    return null
  }, [summary.employee_name, summary.is_aggregated, selectedEmployee, employeeId])

  const metricLabel = custodyOwnerLabel
    ? `ملخص عهدة · ${custodyOwnerLabel}`
    : 'ملخص كل العُهد (مجمّع)'

  const listContextParts = useMemo(() => {
    const parts: string[] = []
    if (custodyOwnerLabel) parts.push(`موظف العهدة: ${custodyOwnerLabel}`)
    else if (canBrowseEmployees) parts.push('كل الموظفين')
    if (chip === 'vehicle') parts.push('نطاق: عربيات')
    if (chip === 'general') parts.push('نطاق: عام')
    if (dateFrom || dateTo) {
      parts.push(`الفترة: ${dateFrom ? formatDate(dateFrom) : 'البداية'} ← ${dateTo ? formatDate(dateTo) : 'اليوم'}`)
    }
    if (search.trim()) parts.push(`بحث: «${search.trim()}»`)
    return parts
  }, [custodyOwnerLabel, canBrowseEmployees, chip, dateFrom, dateTo, search])

  useEffect(() => {
    const t = window.setTimeout(() => {
      setDebouncedSearch(search.trim())
      setPage(1)
    }, 250)
    return () => window.clearTimeout(t)
  }, [search])

  useEffect(() => {
    if (!canView || !canBrowseEmployees) {
      setEmployees([])
      setEmployeeId('')
      return
    }
    void api<{ data: EmployeeOption[] }>('/employees/lookup')
      .then((r) => setEmployees(r.data || []))
      .catch(() => setEmployees([]))
  }, [canView, canBrowseEmployees])

  async function load(nextPage = page) {
    setLoading(true)
    try {
      const qs = new URLSearchParams()
      qs.set('page', String(nextPage))
      qs.set('per_page', '50')
      if (chip === 'general' || chip === 'vehicle') qs.set('scope', chip)
      if (employeeId) qs.set('employee_id', employeeId)
      if (dateFrom) qs.set('from', dateFrom)
      if (dateTo) qs.set('to', dateTo)
      if (debouncedSearch) qs.set('search', debouncedSearch)

      const res = await api<{
        data: Expense[]
        summary?: ExpenseSummary
        meta?: { current_page: number; last_page: number; total: number }
      }>(`/expenses?${qs}`)
      setRows(res.data)
      if (res.summary) setSummary(res.summary)
      setMeta({
        current_page: res.meta?.current_page ?? nextPage,
        last_page: res.meta?.last_page ?? 1,
        total: res.meta?.total ?? res.data.length,
      })
      setPage(res.meta?.current_page ?? nextPage)
    } catch (e) {
      toast.error((e as ApiError).message)
    } finally {
      setLoading(false)
    }
  }

  useEffect(() => {
    if (!canView) {
      setLoading(false)
      setRows([])
      return
    }
    void load(page)
  }, [canView, chip, page, employeeId, dateFrom, dateTo, debouncedSearch])

  function openCreate() {
    setEditing(null)
    setOpen(true)
  }

  function openEdit(row: Expense) {
    setEditing(row)
    setOpen(true)
  }

  const hasFilters = Boolean(employeeId || dateFrom || dateTo || search.trim() || chip !== 'all')

  if (!canView && canCreate) {
    return (
      <div className="rpm-stack">
        <PageHeader title="المصروفات" subtitle="صلاحية إضافة مصروف بدون عرض القائمة" action={<Button onClick={openCreate}>مصروف جديد</Button>} mobileFab />
        <Fab label="مصروف جديد" onClick={openCreate} />
        <EmptyState
          title="إضافة مصروف فقط"
          description="يمكنك تسجيل مصروف جديد من هنا دون صلاحية عرض قائمة المصروفات."
          action={<Button onClick={openCreate}>مصروف جديد</Button>}
        />
        <ExpenseSheet
          open={open}
          onClose={() => setOpen(false)}
          initial={editing}
          onSaved={() => setOpen(false)}
        />
      </div>
    )
  }

  return (
    <div className="rpm-stack">
      <PageHeader
        title="المصروفات"
        subtitle="كل صف يوضح تبع مين (موظف العهدة) · النطاق · ومن سجّل — ملخص العهدة فوق القائمة منفصل عن مجموع صفوف الفلتر"
        action={
          <>
            {canReport ? (
              <Link className="rpm-link-btn" to="/reports?tab=employee_expenses">
                تقرير مصروفات الموظفين
              </Link>
            ) : null}
            {canCreate ? <Button onClick={openCreate}>مصروف جديد</Button> : null}
          </>
        }
        mobileFab={canCreate}
      />
      {canCreate ? <Fab label="مصروف جديد" onClick={openCreate} /> : null}

      <div className="exp-metrics-block">
        <div className="exp-metrics-block__head">
          <h3>{metricLabel}</h3>
          <span className="muted">
            {custodyOwnerLabel
              ? 'كروت عهدة هذا الموظف فقط — مش مجموع القائمة تحت'
              : 'مجموع كل العُهد الظاهرة — اختر موظفاً لتفريق الحسابات'}
          </span>
        </div>
        <MetricCardGrid
          label={metricLabel}
          items={[
            { id: 'topup', label: 'إجمالي العهدة', value: summary.total_topup, format: 'money', tone: 'success', icon: <IconCash size={16} /> },
            { id: 'spent', label: 'إجمالي المنصرف من العهدة', value: summary.total_spent, format: 'money', tone: 'warning', icon: <IconReceipt size={16} /> },
            { id: 'balance', label: 'الرصيد المتبقي الحالي', value: summary.balance, format: 'money', tone: summary.balance > 0 ? 'success' : 'warning', icon: <IconWallet size={16} /> },
          ]}
        />
      </div>

      <section className="rpm-panel" aria-label="فلاتر المصروفات">
        <div className="rpm-form-grid">
          {canBrowseEmployees ? (
            <SelectField
              label="موظف العهدة"
              searchable
              searchPlaceholder="ابحث باسم الموظف…"
              value={employeeId}
              onChange={(e) => { setEmployeeId(e.target.value); setPage(1) }}
              options={[
                { value: '', label: 'كل الموظفين' },
                ...employees.map((emp) => ({
                  value: String(emp.id),
                  label: emp.job_title ? `${emp.name} · ${emp.job_title}` : emp.name,
                })),
              ]}
            />
          ) : null}
          <DateField
            label="من تاريخ"
            value={dateFrom}
            onChange={(e) => { setDateFrom(e.target.value); setPage(1) }}
          />
          <DateField
            label="إلى تاريخ"
            value={dateTo}
            onChange={(e) => { setDateTo(e.target.value); setPage(1) }}
          />
        </div>
        {hasFilters ? (
          <div style={{ display: 'flex', justifyContent: 'flex-end', marginBlockStart: '0.5rem' }}>
            <Button
              size="sm"
              variant="ghost"
              onClick={() => {
                setEmployeeId('')
                setDateFrom('')
                setDateTo('')
                setSearch('')
                setChip('all')
                setPage(1)
              }}
            >
              مسح الفلاتر
            </Button>
          </div>
        ) : null}
      </section>

      <div className="exp-context" role="status">
        <div className="exp-context__main">
          <strong>عرض القائمة:</strong>
          <span>{listContextParts.join(' · ') || 'كل المصروفات الظاهرة لك'}</span>
        </div>
        <div className="exp-context__totals">
          <span>{summary.count} مصروف</span>
          <span className="tabular-nums">مجموع القائمة {formatMoney(summary.list_spent ?? 0)}</span>
        </div>
        {custodyOwnerLabel && typeof summary.list_spent === 'number' && summary.list_spent !== summary.total_spent ? (
          <p className="exp-context__note muted">
            مجموع القائمة ({formatMoney(summary.list_spent)}) يختلف عن منصرف العهدة ({formatMoney(summary.total_spent)})
            لأن كروت العهدة تعتمد حركات الخصم المسجّلة على الرصيد، والقائمة تعرض كل مصروف مربوط بالموظف حسب الفلتر.
          </p>
        ) : null}
      </div>

      <FilterBar
        search={search}
        onSearchChange={setSearch}
        placeholder="بحث بالبند أو الموظف أو من سجّل أو اللوحة…"
        chips={chips}
        activeChip={chip}
        onChipChange={(id) => { setChip(id); setPage(1) }}
      />

      <DataTable
        label="المصروفات"
        rows={rows}
        columns={columns}
        rowKey={(r) => r.id}
        loading={loading}
        defaultSort={{ id: 'date', dir: 'desc' }}
        rowActions={(r) => [
          { id: 'edit', label: 'تعديل', icon: <IconEdit size={16} />, onSelect: () => openEdit(r) },
        ]}
        emptyTitle="لا مصروفات مطابقة"
        emptyDescription="سجّل مصروفاً عاماً أو على عربية من زر «مصروف جديد» ليظهر هنا."
        serverPagination={{
          page: meta.current_page,
          lastPage: meta.last_page,
          total: meta.total,
          perPage: 50,
          onPageChange: setPage,
        }}
      />
      <ExpenseSheet
        open={open}
        initial={editing}
        onClose={() => { setOpen(false); setEditing(null) }}
        onSaved={() => void load()}
      />
    </div>
  )
}
