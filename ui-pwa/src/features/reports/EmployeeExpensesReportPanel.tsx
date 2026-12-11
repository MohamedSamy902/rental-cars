import { useCallback, useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { api, type ApiError } from '@/shared/api/client'
import { useAuth } from '@/shared/auth/AuthContext'
import { formatDate, formatDateTime, formatMoney, formatNumber } from '@/shared/lib/format'
import { printHtmlDocument } from '@/utils/printHtml'
import {
  Button, SelectField, DateField, FilterBar, MetricCardGrid, DataTable, EmptyState,
  SkeletonBlock, ErrorState, StatusPill,
  IconWallet, IconCash, IconReceipt,
  type DataColumn,
} from '@/shared/ui'

type EmployeeOverviewRow = {
  employee_id: number
  employee_name: string
  job_title?: string | null
  status: string
  petty_cash_account_id?: number | null
  has_petty_cash: boolean
  opening_balance: number
  total_topup: number
  total_spent: number
  total_returned: number
  remaining_balance: number
  current_balance: number
  direct_expenses_total: number
  operations_count: number
}

type DetailRecord = {
  id: string
  movement_id?: number | null
  occurred_on: string
  created_at?: string | null
  type: string
  source_type?: string | null
  source_label?: string | null
  category: string
  direction: 'in' | 'out'
  label: string
  amount: number
  signed_amount: number
  balance_before: number
  balance_after: number
  running_balance: number
  performed_by_id?: number | null
  performed_by_name?: string | null
  notes?: string | null
  clearance_status?: string | null
  clearance_no?: number | null
  clearance_on?: string | null
  clearance_label?: string | null
  vehicle?: { id: number; plate?: string; label?: string } | null
}

type AuditRow = {
  id: number
  action: string
  summary: string
  user_name?: string | null
  before?: Record<string, unknown> | null
  after?: Record<string, unknown> | null
  created_at?: string | null
}

type LedgerPeriod = {
  id: string
  status: 'open' | 'locked' | string
  locked: boolean
  cleared_on?: string | null
  started_on?: string | null
  label: string
  total_topup: number
  total_spent: number
  total_returned: number
  items_count: number
  spend_count: number
  spend_total: number
  items: DetailRecord[]
}

type SelectedEmployeeReport = {
  employee: {
    id: number
    name: string
    job_title?: string | null
    status: string
    petty_cash_account_id?: number | null
    is_active: boolean
  }
  period: { from: string | null; to: string | null }
  summary: {
    opening_balance: number
    total_topup: number
    total_spent: number
    total_returned: number
    remaining_balance: number
    current_balance: number
    direct_expenses_total: number
    records_count: number
  }
  records: DetailRecord[]
  periods?: LedgerPeriod[]
  audit_logs: AuditRow[]
}

type ReportPayload = {
  period: { from: string | null; to: string | null }
  totals: {
    employees_count: number
    total_topup: number
    total_spent: number
    total_returned: number
    total_remaining: number
    total_current_balance: number
  }
  employees: EmployeeOverviewRow[]
  selected: SelectedEmployeeReport | null
}

const DATE_CHIPS = [
  { id: 'all', label: 'كل التواريخ' },
  { id: 'today', label: 'اليوم' },
  { id: 'week', label: 'آخر ٧ أيام' },
  { id: 'month', label: 'هذا الشهر' },
]

const categoryLabel: Record<string, string> = {
  topup: 'تغذية',
  expense: 'مصروف',
  maintenance: 'صيانة',
  inventory: 'مخزون',
  settlement: 'رد / تسوية',
  reversal: 'عكس تعديل',
  opening: 'افتتاحي',
}

function toYmd(d: Date): string {
  const y = d.getFullYear()
  const m = String(d.getMonth() + 1).padStart(2, '0')
  const day = String(d.getDate()).padStart(2, '0')
  return `${y}-${m}-${day}`
}

function rangeForChip(chip: string): { from: string; to: string } {
  const today = new Date()
  const to = toYmd(today)
  if (chip === 'today') return { from: to, to }
  if (chip === 'week') {
    const from = new Date(today)
    from.setDate(from.getDate() - 6)
    return { from: toYmd(from), to }
  }
  if (chip === 'month') {
    const from = new Date(today.getFullYear(), today.getMonth(), 1)
    return { from: toYmd(from), to }
  }
  return { from: '', to: '' }
}

function esc(s: string) {
  return s.replace(/[&<>"']/g, (ch) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch] || ch))
}

function printEmployeeReport(sel: SelectedEmployeeReport) {
  const rows = sel.records.map((r) => `<tr>
    <td>${esc(formatDate(r.occurred_on))}</td>
    <td>${esc(categoryLabel[r.category] || r.category)}</td>
    <td>${esc(r.label)}${r.source_label ? `<br><small>${esc(r.source_label)}</small>` : ''}${r.notes ? `<br><small>${esc(r.notes)}</small>` : ''}</td>
    <td>${esc(r.vehicle?.label || 'عام')}</td>
    <td>${esc(r.performed_by_name || '—')}</td>
    <td>${r.direction === 'in' ? '+' : '−'}${formatMoney(r.amount)}</td>
    <td>${formatMoney(r.balance_before)} ← ${formatMoney(r.balance_after)}</td>
  </tr>`).join('')

  const periodText = sel.period.from || sel.period.to
    ? `الفترة: ${sel.period.from ? formatDate(sel.period.from) : 'البداية'} ← ${sel.period.to ? formatDate(sel.period.to) : 'اليوم'}`
    : 'كل التواريخ'

  printHtmlDocument(`<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><title>تقرير عهدة ومصروفات · ${esc(sel.employee.name)}</title>
  <style>
    body{font-family:Tahoma,Arial,sans-serif;padding:24px;color:#0f172a}
    h1{margin:0 0 4px;font-size:21px}
    .muted{color:#64748b;font-size:13px}
    .kpis{display:grid;grid-template-columns:repeat(5,1fr);gap:10px;margin:14px 0}
    .kpi{border:1px solid #e2e8f0;border-radius:10px;padding:10px}
    .kpi span{display:block;color:#64748b;font-size:12px}
    .kpi strong{font-size:15px}
    table{width:100%;border-collapse:collapse;margin-top:14px;font-size:13px}
    td,th{border:1px solid #cbd5e1;padding:7px;text-align:start;vertical-align:top}
    th{background:#f8fafc}
  </style></head><body>
  <h1>تقرير عهدة ومصروفات الموظف · ${esc(sel.employee.name)}</h1>
  <p class="muted">${esc(sel.employee.job_title || '')} · ${esc(periodText)}</p>
  <div class="kpis">
    <div class="kpi"><span>الرصيد السابق</span><strong>${formatMoney(sel.summary.opening_balance)}</strong></div>
    <div class="kpi"><span>إجمالي الإضافات</span><strong>${formatMoney(sel.summary.total_topup)}</strong></div>
    <div class="kpi"><span>إجمالي المصروفات</span><strong>${formatMoney(sel.summary.total_spent)}</strong></div>
    <div class="kpi"><span>المرتجع / التسويات</span><strong>${formatMoney(sel.summary.total_returned)}</strong></div>
    <div class="kpi"><span>الباقي معه</span><strong>${formatMoney(sel.summary.remaining_balance)}</strong></div>
  </div>
  <table>
    <thead><tr><th>التاريخ</th><th>النوع</th><th>البيان والمصدر</th><th>العربية</th><th>من سجّل</th><th>المبلغ</th><th>الرصيد قبل ← بعد</th></tr></thead>
    <tbody>${rows || '<tr><td colspan="7">لا حركات في الفترة المحددة.</td></tr>'}</tbody>
  </table>
  </body></html>`)
}

export function EmployeeExpensesReportPanel() {
  const { isIntegrator, user } = useAuth()
  const canBrowseEmployees = isIntegrator
  const [data, setData] = useState<ReportPayload | null>(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [employeeId, setEmployeeId] = useState('')
  const [dateFrom, setDateFrom] = useState('')
  const [dateTo, setDateTo] = useState('')
  const [dateChip, setDateChip] = useState('all')
  const [search, setSearch] = useState('')
  const [periodTab, setPeriodTab] = useState<'current' | 'prior'>('current')

  useEffect(() => {
    if (canBrowseEmployees) return
    // موظف عادي: التقرير على عهدته فقط بلا دليل زملاء
    const own = user?.employee_id ? String(user.employee_id) : ''
    setEmployeeId(own)
  }, [canBrowseEmployees, user?.employee_id])

  useEffect(() => {
    setPeriodTab('current')
  }, [employeeId])

  const load = useCallback(async () => {
    setLoading(true)
    setError('')
    try {
      const qs = new URLSearchParams()
      if (employeeId) qs.set('employee_id', employeeId)
      if (dateFrom) qs.set('from', dateFrom)
      if (dateTo) qs.set('to', dateTo)
      const q = qs.toString()
      const res = await api<{ data: ReportPayload }>(`/reports/employee-expenses${q ? `?${q}` : ''}`)
      setData(res.data)
    } catch (e) {
      setError((e as ApiError).message)
    } finally {
      setLoading(false)
    }
  }, [employeeId, dateFrom, dateTo])

  useEffect(() => { void load() }, [load])

  const employeeOptions = useMemo(
    () => [
      { value: '', label: 'كل الموظفين (عرض كل موظف لوحده)' },
      ...(data?.employees || []).map((emp) => ({
        value: String(emp.employee_id),
        label: `${emp.employee_name}${emp.job_title ? ` · ${emp.job_title}` : ''} — باقي ${formatMoney(emp.remaining_balance)}`,
      })),
    ],
    [data?.employees],
  )

  const periods = data?.selected?.periods || []
  const currentPeriod = periods.find((p) => p.status === 'open') || periods[0] || null
  const priorPeriods = periods.filter((p) => p.status === 'locked')

  const filteredRecords = useMemo(() => {
    const records = data?.selected?.records || []
    const q = search.trim().toLowerCase()
    if (!q) return records
    return records.filter((r) => {
      const hay = [
        r.label,
        r.source_label,
        r.performed_by_name,
        r.notes,
        r.vehicle?.plate,
        r.vehicle?.label,
        String(r.amount),
      ].filter(Boolean).join(' ').toLowerCase()
      return hay.includes(q)
    })
  }, [data?.selected?.records, search])

  function filterPeriodItems(items: DetailRecord[]) {
    const q = search.trim().toLowerCase()
    if (!q) return items
    return items.filter((r) => {
      const hay = [
        r.label,
        r.source_label,
        r.performed_by_name,
        r.notes,
        r.vehicle?.plate,
        r.vehicle?.label,
        String(r.amount),
      ].filter(Boolean).join(' ').toLowerCase()
      return hay.includes(q)
    })
  }

  const recordColumns: DataColumn<DetailRecord>[] = useMemo(() => [
    {
      id: 'date',
      header: 'التاريخ',
      cell: (r) => {
        const timeOnly = r.created_at
          ? new Intl.DateTimeFormat('ar-EG', { hour: '2-digit', minute: '2-digit', numberingSystem: 'latn' }).format(new Date(r.created_at))
          : null
        return (
          <div>
            <span className="tabular-nums">{formatDate(r.occurred_on)}</span>
            {timeOnly ? <span className="rpm-table__sub tabular-nums">{timeOnly}</span> : null}
          </div>
        )
      },
      sortValue: (r) => r.occurred_on,
      mobile: 'subtitle',
    },
    {
      id: 'kind',
      header: 'النوع',
      cell: (r) => (
        <span className="rp-chip">{categoryLabel[r.category] || r.category}</span>
      ),
      sortValue: (r) => r.category,
    },
    {
      id: 'clearance',
      header: 'التصفية',
      cell: (r) => (
        <span className={`rp-chip ${r.clearance_status === 'open' ? 'rp-chip--ok' : ''}`}>
          {r.clearance_label
            || (r.clearance_status === 'settled' && r.clearance_no
              ? `مُصفَّاة · تصفية #${r.clearance_no}`
              : r.clearance_status === 'clearance' && r.clearance_no
                ? `تصفية #${r.clearance_no}`
                : 'مفتوحة · لم تُصفَّ')}
        </span>
      ),
      sortValue: (r) => r.clearance_no || 0,
      mobile: 'badge',
    },
    {
      id: 'label',
      header: 'البيان والمصدر',
      cell: (r) => (
        <div>
          <strong className="rpm-table__primary">{r.label}</strong>
          {r.source_label ? <span className="rpm-table__sub">المصدر: {r.source_label}</span> : null}
          {r.notes ? <span className="rpm-table__sub">{r.notes}</span> : null}
        </div>
      ),
      sortValue: (r) => r.label,
      mobile: 'title',
    },
    {
      id: 'vehicle',
      header: 'العربية / النطاق',
      cell: (r) => (
        r.vehicle ? (
          <Link className="rp-contract-link" to={`/vehicles/${r.vehicle.id}`}>
            {r.vehicle.plate || r.vehicle.label}
          </Link>
        ) : 'عام'
      ),
      sortValue: (r) => r.vehicle?.plate || '',
    },
    {
      id: 'actor',
      header: 'من سجّل',
      cell: (r) => r.performed_by_name || '—',
      sortValue: (r) => r.performed_by_name || '',
    },
    {
      id: 'amount',
      header: 'المبلغ',
      cell: (r) => (
        <strong className={r.direction === 'in' ? 'rp-amt-in tabular-nums' : 'rp-amt-out tabular-nums'}>
          {r.direction === 'in' ? '+' : '−'}{formatMoney(r.amount)}
        </strong>
      ),
      sortValue: (r) => Number(r.signed_amount),
    },
    {
      id: 'balance',
      header: 'الرصيد (قبل ← بعد)',
      cell: (r) => (
        <span className="tabular-nums">
          {formatMoney(r.balance_before)} ← <strong>{formatMoney(r.balance_after)}</strong>
        </span>
      ),
      sortValue: (r) => Number(r.balance_after),
    },
  ], [])

  function onDateChip(id: string) {
    setDateChip(id)
    const range = rangeForChip(id)
    setDateFrom(range.from)
    setDateTo(range.to)
  }

  function clearFilters() {
    setEmployeeId('')
    setDateFrom('')
    setDateTo('')
    setDateChip('all')
    setSearch('')
  }

  const selected = data?.selected || null

  return (
    <div className="rp-section">
      <section className="rpm-panel" aria-label="فلاتر تقرير مصروفات وعُهد الموظفين">
        <div className="rpm-panel__head">
          <h3>تقرير مصروفات وعُهد الموظفين</h3>
          {selected ? (
            <div className="rp-customer-toolbar__actions">
              <Button size="sm" variant="secondary" onClick={() => printEmployeeReport(selected)}>
                طباعة التقرير
              </Button>
              {canBrowseEmployees ? (
                <Button size="sm" variant="ghost" onClick={() => setEmployeeId('')}>
                  كل الموظفين
                </Button>
              ) : null}
            </div>
          ) : null}
        </div>
        <div className="rp-section__body" style={{ marginBlockStart: '0.75rem' }}>
          <div className="rpm-form-grid">
            {canBrowseEmployees ? (
              <SelectField
                label="الموظف"
                searchable
                searchPlaceholder="ابحث باسم الموظف (مثلاً هيثم)…"
                value={employeeId}
                onChange={(e) => { setEmployeeId(e.target.value); setSearch('') }}
                options={employeeOptions}
              />
            ) : null}
            <DateField
              label="من تاريخ"
              value={dateFrom}
              onChange={(e) => { setDateFrom(e.target.value); setDateChip('all') }}
            />
            <DateField
              label="إلى تاريخ"
              value={dateTo}
              onChange={(e) => { setDateTo(e.target.value); setDateChip('all') }}
            />
          </div>

          <FilterBar
            hideSearch
            search=""
            onSearchChange={() => undefined}
            chips={DATE_CHIPS}
            activeChip={dateChip}
            onChipChange={onDateChip}
          />

          {(employeeId || dateFrom || dateTo) ? (
            <div style={{ display: 'flex', justifyContent: 'flex-end' }}>
              <Button size="sm" variant="ghost" onClick={clearFilters}>مسح الفلاتر</Button>
            </div>
          ) : null}
        </div>
      </section>

      {loading ? <SkeletonBlock rows={6} /> : null}
      {!loading && error ? <ErrorState title="تعذّر تحميل تقرير الموظفين" description={error} /> : null}

      {!loading && !error && data && !selected ? (
        <>
          <MetricCardGrid
            label="إجمالي عُهد ومصروفات الموظفين (محسوب من قاعدة البيانات)"
            mobile="wrap"
            items={[
              { id: 'topup', label: 'إجمالي العهدة', value: data.totals.total_topup, format: 'money', tone: 'success', icon: <IconCash size={16} /> },
              { id: 'spent', label: 'إجمالي المنصرف', value: data.totals.total_spent, format: 'money', tone: 'warning', icon: <IconReceipt size={16} /> },
              { id: 'rem', label: 'الباقي مع الموظفين', value: data.totals.total_remaining, format: 'money', tone: 'success', icon: <IconWallet size={16} /> },
            ]}
          />

          {data.employees.length === 0 ? (
            <EmptyState title="لا توجد عُهد أو مصروفات لموظفين في هذه الفترة" />
          ) : (
            <div className="rp-emp-grid" role="list" aria-label="قائمة الموظفين">
              {data.employees.map((emp) => (
                <article
                  key={emp.employee_id}
                  className="rp-emp-card"
                  role="listitem"
                  onClick={() => setEmployeeId(String(emp.employee_id))}
                >
                  <header className="rp-emp-card__head">
                    <div>
                      <strong>{emp.employee_name}</strong>
                      <span>{emp.job_title || 'موظف'}</span>
                    </div>
                  </header>

                  <dl className="rp-emp-card__stats">
                    <div>
                      <dt>إجمالي العهدة</dt>
                      <dd className="tabular-nums rp-amt-in">{formatMoney(emp.total_topup)}</dd>
                    </div>
                    <div>
                      <dt>المنصرف</dt>
                      <dd className="tabular-nums rp-amt-out">{formatMoney(emp.total_spent)}</dd>
                    </div>
                    <div className="is-balance">
                      <dt>الباقي معه</dt>
                      <dd className="tabular-nums"><strong>{formatMoney(emp.remaining_balance)}</strong></dd>
                    </div>
                  </dl>

                  <footer className="rp-emp-card__foot">
                    <Button
                      size="sm"
                      variant="secondary"
                      onClick={(e) => {
                        e.stopPropagation()
                        setEmployeeId(String(emp.employee_id))
                      }}
                    >
                      عرض تفاصيل {emp.employee_name}
                    </Button>
                  </footer>
                </article>
              ))}
            </div>
          )}
        </>
      ) : null}

      {!loading && !error && selected ? (
        <>
          <section className="rpm-panel">
            <div className="rpm-panel__head">
              <div>
                <h3>{selected.employee.name}</h3>
                <p className="muted" style={{ margin: 0 }}>
                  {selected.employee.job_title || 'موظف'} · {formatNumber(selected.summary.records_count)} حركة مطابقة
                </p>
              </div>
              <div className="rp-customer-toolbar__actions">
                <StatusPill
                  status={selected.employee.is_active ? 'active' : 'completed'}
                  label={selected.employee.is_active ? 'عهدة نشطة' : 'بلا عهدة نشطة'}
                />
                {selected.employee.petty_cash_account_id ? (
                  <Link className="rpm-link-btn" to={`/petty-cash/${selected.employee.petty_cash_account_id}`}>
                    صفحة العهدة ←
                  </Link>
                ) : null}
              </div>
            </div>
          </section>

          <MetricCardGrid
            label={`ملخص ${selected.employee.name}`}
            mobile="wrap"
            items={[
              { id: 'topup', label: 'إجمالي العهدة', value: selected.summary.total_topup, format: 'money', tone: 'success', icon: <IconCash size={16} /> },
              { id: 'spent', label: 'إجمالي المنصرف', value: selected.summary.total_spent, format: 'money', tone: 'warning', icon: <IconReceipt size={16} /> },
              { id: 'rem', label: 'الباقي معه', value: selected.summary.remaining_balance, format: 'money', tone: selected.summary.remaining_balance >= 0 ? 'success' : 'danger', icon: <IconWallet size={16} /> },
            ]}
          />

          <div className="rp-formula-bar tabular-nums" aria-label="معادلة التحقق من الرصيد">
            <span className="rp-formula-bar__label">معادلة الرصيد من قاعدة البيانات:</span>
            <div className="rp-formula-bar__terms">
              <span>السابق <strong>{formatMoney(selected.summary.opening_balance)}</strong></span>
              <span aria-hidden>+</span>
              <span>الإضافات <strong>{formatMoney(selected.summary.total_topup)}</strong></span>
              <span aria-hidden>−</span>
              <span>المصروفات <strong>{formatMoney(selected.summary.total_spent)}</strong></span>
              <span aria-hidden>−</span>
              <span>المرتجع <strong>{formatMoney(selected.summary.total_returned)}</strong></span>
              <span aria-hidden>=</span>
              <span className="rp-formula-bar__result">الباقي <strong>{formatMoney(selected.summary.remaining_balance)}</strong></span>
            </div>
          </div>

          <section className="rpm-panel">
            <div className="rpm-panel__head">
              <h3>مراجعة المصاريف حسب فترات التصفية</h3>
              <span className="rp-chip tabular-nums">{formatNumber(filteredRecords.length)} سجل</span>
            </div>
            <div className="rp-section__body" style={{ marginBlockStart: '0.75rem' }}>
              <FilterBar
                search={search}
                onSearchChange={setSearch}
                placeholder="ابحث بالمبلغ (مثلاً 10) أو البيان أو المصدر أو من سجّل…"
                chips={[
                  { id: 'current', label: `بعد آخر تصفية${currentPeriod ? ` (${formatNumber(currentPeriod.items_count)})` : ''}` },
                  { id: 'prior', label: `قبل التصفية${priorPeriods.length ? ` (${formatNumber(priorPeriods.length)})` : ''}` },
                ]}
                activeChip={periodTab}
                onChipChange={(id) => setPeriodTab(id === 'prior' ? 'prior' : 'current')}
              />

              {periodTab === 'current' ? (
                <div className="rp-period-block">
                  <div className="rp-period-sep" role="separator">
                    <div>
                      <strong>{currentPeriod?.label || 'بعد آخر تصفية'}</strong>
                      {currentPeriod?.started_on ? (
                        <p className="muted" style={{ margin: 0 }}>من {formatDate(currentPeriod.started_on)}</p>
                      ) : null}
                    </div>
                    <div className="rp-period-sep__meta tabular-nums">
                      <span>{formatNumber(currentPeriod?.spend_count ?? 0)} بند</span>
                      <span>مجموع البنود {formatMoney(currentPeriod?.spend_total ?? 0)}</span>
                      <span>حركات {formatNumber(currentPeriod?.items_count ?? 0)}</span>
                    </div>
                  </div>
                  <DataTable
                    label={`مصاريف بعد آخر تصفية · ${selected.employee.name}`}
                    rows={filterPeriodItems(currentPeriod?.items || [])}
                    columns={recordColumns}
                    rowKey={(r) => r.id}
                    rowLabel={(r) => r.label}
                    emptyTitle="لا مصاريف بعد آخر تصفية"
                    emptyDescription="أي مصروف جديد يظهر هنا في الفترة المفتوحة."
                  />
                </div>
              ) : priorPeriods.length === 0 ? (
                <EmptyState title="لا توجد فترات قبل التصفية" description="أول تصفية ستقفل الفترة الحالية وتظهر هنا." />
              ) : (
                <div className="rp-period-block">
                  {priorPeriods.map((period) => (
                    <details key={period.id} className="rp-period-block" open={priorPeriods.length === 1}>
                      <summary className="rp-period-sep is-locked">
                        <div>
                          <strong>
                            {period.cleared_on
                              ? `قبل تصفية ${formatDate(period.cleared_on)}`
                              : (period.label || 'قبل التصفية')}
                          </strong>
                          {period.started_on ? (
                            <p className="muted" style={{ margin: 0 }}>من {formatDate(period.started_on)}</p>
                          ) : null}
                        </div>
                        <div className="rp-period-sep__meta tabular-nums">
                          <span>{formatNumber(period.spend_count)} بند</span>
                          <span>مجموع {formatMoney(period.spend_total)}</span>
                          <span>حركات {formatNumber(period.items_count)}</span>
                        </div>
                      </summary>
                      <DataTable
                        label={period.label}
                        rows={filterPeriodItems(period.items || [])}
                        columns={recordColumns}
                        rowKey={(r) => r.id}
                        rowLabel={(r) => r.label}
                        emptyTitle="لا بنود في هذه الفترة"
                        emptyDescription=""
                      />
                    </details>
                  ))}
                </div>
              )}
            </div>
          </section>

          {selected.audit_logs.length > 0 ? (
            <section className="rpm-panel">
              <div className="rpm-panel__head">
                <h3>سجل المراجعة (Audit Log) لعمليات {selected.employee.name}</h3>
                <span className="rp-chip tabular-nums">{formatNumber(selected.audit_logs.length)} سجل</span>
              </div>
              <div className="rpm-card-list" style={{ marginBlockStart: '0.75rem' }}>
                {selected.audit_logs.slice(0, 25).map((log) => (
                  <article key={log.id} className="rpm-card">
                    <div className="rpm-card__row">
                      <strong>{log.summary}</strong>
                      <span className="muted tabular-nums">{log.created_at ? formatDateTime(log.created_at) : ''}</span>
                    </div>
                    <p className="muted" style={{ margin: 0 }}>
                      بواسطة: {log.user_name || '—'}
                      {log.before && typeof log.before.balance === 'number' && log.after && typeof log.after.balance === 'number'
                        ? ` · الرصيد: ${formatMoney(Number(log.before.balance))} ← ${formatMoney(Number(log.after.balance))}`
                        : ''}
                    </p>
                  </article>
                ))}
              </div>
            </section>
          ) : null}
        </>
      ) : null}
    </div>
  )
}
