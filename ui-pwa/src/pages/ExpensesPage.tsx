import { useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { api, type ApiError } from '@/shared/api/client'
import { useAuth } from '@/shared/auth/AuthContext'
import { formatDate, formatMoney } from '@/shared/lib/format'
import { useQueryTab } from '@/shared/lib/useQueryTab'
import {
  PageHeader, Button, Fab, FilterBar, MetricCardGrid, useToast, DataTable, Badge, EmptyState,
  SelectField, DateField,
  IconReceipt, IconCalendar, IconWallet, IconChart, IconEdit, type DataColumn,
} from '@/shared/ui'
import { ExpenseSheet, type ExpenseEditInitial } from '@/shared/forms/ExpenseSheet'
import './pages.css'

type Expense = ExpenseEditInitial & {
  category: string
  payment_method: string
  from_petty_cash: boolean
  recorded_by_name?: string | null
  employee_name?: string | null
  scope?: 'vehicle' | 'general' | string | null
}

type ExpenseSummary = {
  total: number
  petty_total: number
  non_petty_total: number
  count: number
  month_total: number
  month_count: number
  top_category?: string | null
  top_category_total?: number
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
    id: 'employee',
    header: 'صاحب العهدة / الموظف',
    cell: (r) => r.employee_name || '—',
    sortValue: (r) => r.employee_name || '',
  },
  {
    id: 'who',
    header: 'من سجّل',
    cell: (r) => r.recorded_by_name || '—',
    sortValue: (r) => r.recorded_by_name || '',
  },
  {
    id: 'method',
    header: 'الدفع',
    cell: (r) => (r.from_petty_cash ? 'من العهدة' : methodLabel[r.payment_method] || r.payment_method),
    sortValue: (r) => r.payment_method,
  },
  { id: 'amount', header: 'المبلغ', cell: (r) => <strong>{formatMoney(r.amount)}</strong>, sortValue: (r) => Number(r.amount), mobile: 'badge' },
]

export function ExpensesPage() {
  const toast = useToast()
  const { can } = useAuth()
  const canView = can('expenses.view') || can('hr.expenses')
  const canCreate = can('expenses.create') || can('hr.expenses')
  const canReport = can('reports.view') || can('accounting.view') || can('expenses.view') || can('petty_cash.view')
  const [rows, setRows] = useState<Expense[]>([])
  const [summary, setSummary] = useState<ExpenseSummary>({
    total: 0,
    petty_total: 0,
    non_petty_total: 0,
    count: 0,
    month_total: 0,
    month_count: 0,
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

  useEffect(() => {
    const t = window.setTimeout(() => {
      setDebouncedSearch(search.trim())
      setPage(1)
    }, 250)
    return () => window.clearTimeout(t)
  }, [search])

  useEffect(() => {
    if (!canView) return
    void api<{ data: EmployeeOption[] }>('/employees/lookup')
      .then((r) => setEmployees(r.data || []))
      .catch(() => setEmployees([]))
  }, [canView])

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
        subtitle="عام · عربيات · مع تتبّع العهدة ومن سجّل ومتى"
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

      <MetricCardGrid
        label="ملخص المصروفات"
        items={[
          { id: 'month', label: 'مصروفات هذا الشهر', value: summary.month_total, format: 'money', tone: 'warning', icon: <IconCalendar size={16} />, hint: `${summary.month_count} حركة` },
          { id: 'total', label: 'إجمالي السجلات المطابقة', value: summary.total, format: 'money', icon: <IconReceipt size={16} />, hint: `${summary.count} بند` },
          { id: 'petty', label: 'من العهدة', value: summary.petty_total, format: 'money', tone: 'info', icon: <IconWallet size={16} /> },
          {
            id: 'top',
            label: 'أعلى تصنيف',
            value: summary.top_category || '—',
            icon: <IconChart size={16} />,
            hint: summary.top_category_total ? formatMoney(summary.top_category_total) : undefined,
          },
        ]}
      />

      <section className="rpm-panel" aria-label="فلاتر المصروفات">
        <div className="rpm-form-grid">
          <SelectField
            label="الموظف"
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
