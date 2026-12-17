import { useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import { api, type ApiError } from '@/shared/api/client'
import { formatDate, formatDateTime, formatMoney, formatNumber } from '@/shared/lib/format'
import {
  Button, BackNavButton, MetricCardGrid, SkeletonBlock, ErrorState,
  IconCash, IconReceipt, IconWallet, IconTrend, IconBriefcase, IconAlert,
} from '@/shared/ui'
import './pages.css'
import './MonthLedgerPage.css'

type Row = {
  id: number
  date?: string | null
  amount: number
  title?: string
  category?: string
  method?: string | null
  vehicle?: string | null
  contract?: string | null
  customer?: string | null
  receipt?: string | null
  reason?: string | null
  narration?: string | null
  kind?: string | null
  for_month?: string | null
  employee?: string | null
  plate?: string | null
  status?: string
  notes?: string | null
  reference?: string | null
  link_type?: string
}

type Ledger = {
  year: number
  month: number
  label: string
  is_future?: boolean
  customers_outstanding?: number
  lock: { locked: boolean; locked_at?: string | null; locked_by?: string | null; reopen_reason?: string | null }
  summary: {
    rent_revenue: number
    fees_revenue: number
    expenses: number
    payroll_paid: number
    owners_paid?: number
    salary_advances?: number
    net_operating: number
    payments_in: number
    net_collected?: number
    uncollected?: number
    month_gap?: number
    customers_outstanding?: number
    client_payouts: number
    deposit_applied?: number
    credit_applied?: number
    violations_tracked: number
    completed_contracts: number
  }
  rents: Row[]
  fees: Row[]
  expenses: Row[]
  payments_in: Row[]
  client_payouts: Row[]
  payroll: Row[]
  salary_advances?: Row[]
  owner_payouts?: Row[]
  violations: Row[]
  audit: { id: number; action: string; at?: string | null; user?: string | null; reason?: string | null }[]
}

function csvEscape(value: unknown) {
  return `"${String(value ?? '').replace(/"/g, '""')}"`
}

function downloadCsv(filename: string, header: string[], rows: unknown[][]) {
  const body = [header, ...rows].map((r) => r.map(csvEscape).join(',')).join('\n')
  const blob = new Blob([`\uFEFF${body}`], { type: 'text/csv;charset=utf-8' })
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = filename
  a.click()
  URL.revokeObjectURL(url)
}

function when(value?: string | null) {
  if (!value) return '—'
  return value.length > 10 ? formatDateTime(value) : formatDate(value)
}

function MoneyRows({ rows, empty, render }: { rows: Row[]; empty: string; render: (r: Row) => { title: string; sub: string } }) {
  if (rows.length === 0) {
    return (
      <div className="rpm-dense-list">
        <div className="rpm-dense-row">
          <div>
            <strong>{empty}</strong>
            <p className="muted">لا حركات مسجّلة — القيمة الحالية صفر</p>
          </div>
          <strong className="tabular-nums">{formatMoney(0)}</strong>
        </div>
      </div>
    )
  }
  return (
    <div className="rpm-dense-list">
      {rows.map((r) => {
        const cell = render(r)
        return (
          <div key={r.id} className="rpm-dense-row">
            <div>
              <strong>{cell.title}</strong>
              <p className="muted">{cell.sub}</p>
            </div>
            <strong className="tabular-nums">{formatMoney(r.amount)}</strong>
          </div>
        )
      })}
    </div>
  )
}

export function MonthLedgerPage() {
  const { monthId } = useParams()
  const [data, setData] = useState<Ledger | null>(null)
  const [error, setError] = useState('')

  const match = /^(\d{4})-(\d{2})$/.exec(monthId || '')
  const year = match ? Number(match[1]) : 0
  const month = match ? Number(match[2]) : 0

  async function load() {
    if (!year || !month) {
      setError('معرّف الشهر غير صالح.')
      return
    }
    setError('')
    try {
      const res = await api<{ data: Ledger }>(`/accounting/months/${year}/${month}`)
      setData(res.data)
    } catch (e) {
      setError((e as ApiError).message)
    }
  }

  useEffect(() => { void load() }, [year, month])

  function exportCsv() {
    if (!data) return
    const rows: unknown[][] = []
    const push = (kind: string, r: Row, extra = '') => {
      rows.push([kind, when(r.date), r.contract || '', r.customer || r.employee || r.vehicle || r.plate || extra, r.amount, r.method || r.receipt || r.reason || r.notes || ''])
    }
    data.rents.forEach((r) => push('إيجار', r))
    data.fees.forEach((r) => push(r.kind || 'رسوم', r))
    data.expenses.forEach((r) => push(`مصروف/${r.category || ''}`, r, r.title || ''))
    data.payroll.forEach((r) => push('راتب', r))
    ;(data.salary_advances || []).forEach((r) => push('سلفة', r, r.employee || ''))
    ;(data.owner_payouts || []).forEach((r) => push('صرف مالك', r, r.customer || ''))
    ;(data.client_payouts || []).forEach((r) => push('رد لعميل', r, r.customer || ''))
    data.violations.forEach((r) => push('مخالفة (متابعة)', r))
    downloadCsv(`rpm-${data.year}-${String(data.month).padStart(2, '0')}.csv`, ['النوع', 'التاريخ', 'العقد', 'الطرف', 'المبلغ', 'مرجع'], rows)
  }

  if (!match) return <ErrorState title="شهر غير صالح" description="استخدم الرابط من قائمة الشهور." />
  if (error && !data) return <ErrorState title="تعذّر تحميل دفتر الشهر" description={error} action={<Button onClick={() => void load()}>إعادة المحاولة</Button>} />
  if (!data) return <SkeletonBlock rows={10} />

  const s = data.summary

  return (
    <div className="ml">
      <header className="ml-hero">
        <div className="ml-hero__top">
          <BackNavButton to="/accounts" label="رجوع للحسابات" />
          <div className="ml-hero__actions">
            <Button size="sm" variant="secondary" onClick={exportCsv}>تصدير CSV</Button>
          </div>
        </div>
        <div className="ml-identity">
          <h1>{data.label}</h1>
          <p>{formatNumber(s.completed_contracts)} عقود مكتملة · الرواتب وصرف الملاك حسب شهر التصفية · فرق الشهر ليس المتبقي الحالي على العملاء</p>
        </div>
      </header>

      <MetricCardGrid
        label="ملخص الشهر"
        items={[
          { id: 'rent', label: 'إيرادات الإيجار', value: s.rent_revenue, format: 'money', tone: 'success', icon: <IconCash size={16} /> },
          { id: 'fees', label: 'رسوم أخرى', value: s.fees_revenue, format: 'money', icon: <IconTrend size={16} /> },
          { id: 'due', label: 'مستحق (إيرادات)', value: s.rent_revenue + s.fees_revenue, format: 'money', tone: 'success', icon: <IconTrend size={16} /> },
          { id: 'collected', label: 'استلمته فعلاً', value: s.payments_in, format: 'money', tone: 'success', icon: <IconCash size={16} /> },
          ...(s.client_payouts > 0
            ? [{ id: 'payouts', label: 'مردودات عملاء', value: s.client_payouts, format: 'money' as const, tone: 'warning' as const, icon: <IconWallet size={16} /> }]
            : []),
          { id: 'gap', label: data.is_future ? 'فرق الشهر (لم يبدأ)' : 'فرق الشهر', value: data.is_future ? 0 : (s.month_gap ?? s.uncollected ?? Math.max(0, s.rent_revenue + s.fees_revenue - (s.net_collected ?? (s.payments_in - s.client_payouts)))), format: 'money', tone: 'warning', icon: <IconAlert size={16} /> },
          { id: 'owed-now', label: 'متبقي على العملاء الآن', value: s.customers_outstanding ?? data.customers_outstanding ?? 0, format: 'money', tone: 'warning', icon: <IconWallet size={16} /> },
          { id: 'exp', label: 'المصروفات', value: s.expenses, format: 'money', tone: 'warning', icon: <IconReceipt size={16} /> },
          { id: 'owners', label: 'صرف ملاك', value: s.owners_paid ?? 0, format: 'money', tone: 'warning', icon: <IconReceipt size={16} /> },
          { id: 'pay', label: 'رواتب مصروفة', value: s.payroll_paid, format: 'money', icon: <IconBriefcase size={16} /> },
          ...((s.salary_advances ?? 0) > 0
            ? [{ id: 'adv', label: 'سلف رواتب', value: s.salary_advances ?? 0, format: 'money' as const, tone: 'warning' as const, icon: <IconBriefcase size={16} /> }]
            : []),
          { id: 'net', label: 'صافي نقدي (ليس ربحاً محاسبياً)', value: s.net_operating, format: 'money', tone: s.net_operating >= 0 ? 'success' : 'danger', icon: <IconWallet size={16} /> },
          { id: 'viol', label: 'مخالفات متابعة', value: s.violations_tracked ?? 0, format: 'money', tone: 'warning', icon: <IconAlert size={16} /> },
        ]}
      />

      <section className="rpm-panel">
        <div className="rpm-panel__head">
          <h3>إيرادات الإيجار</h3>
          <p className="muted" style={{ margin: 0 }}>كل عقد مرة واحدة بصافي حصته في الشهر، بعد أي تعديل عند الاستلام أو تصحيح قيد.</p>
        </div>
        <MoneyRows rows={data.rents} empty="لا إيرادات إيجار لهذا الشهر" render={(r) => ({
          title: r.contract ? `${r.contract} · ${r.customer || ''}` : (r.narration || 'قيد إيجار'),
          sub: `${when(r.date)} · ${r.vehicle || ''} · صافي الشهر`.trim(),
        })} />
      </section>

      <section className="rpm-panel">
        <div className="rpm-panel__head">
          <h3>رسوم أخرى</h3>
          <p className="muted" style={{ margin: 0 }}>كيلومترات زيادة · أضرار · تأمين تشغيل · تسليم واستلام</p>
        </div>
        <MoneyRows rows={data.fees} empty="لا رسوم إضافية هذا الشهر" render={(r) => ({
          title: `${r.kind || 'رسم'} · ${r.contract || ''}`,
          sub: `${when(r.date)} · ${r.customer || ''}`,
        })} />
      </section>

      <section className="rpm-panel">
        <div className="rpm-panel__head"><h3>المصروفات</h3></div>
        <MoneyRows rows={data.expenses} empty="لا مصروفات" render={(r) => ({
          title: r.title || 'مصروف',
          sub: `${when(r.date)} · ${r.category || ''} · ${r.vehicle || r.method || ''}`,
        })} />
      </section>

      <section className="rpm-panel">
        <div className="rpm-panel__head"><h3>صرف الرواتب</h3></div>
        <MoneyRows rows={data.payroll} empty="لا صرف رواتب" render={(r) => ({
          title: r.employee || 'موظف',
          sub: `${r.notes || (r.kind === 'settlement' ? 'تصفية' : when(r.date))} · ${r.method || ''}`,
        })} />
      </section>

      {(data.salary_advances || []).length > 0 ? (
        <section className="rpm-panel">
          <div className="rpm-panel__head"><h3>سلف رواتب</h3></div>
          <MoneyRows rows={data.salary_advances || []} empty="لا سلف" render={(r) => ({
            title: r.employee || 'موظف',
            sub: `${when(r.date)} · ${r.method || ''}${r.notes ? ` · ${r.notes}` : ''}`,
          })} />
        </section>
      ) : null}

      <section className="rpm-panel">
        <div className="rpm-panel__head"><h3>صرف ملاك العربيات</h3></div>
        <MoneyRows rows={data.owner_payouts || []} empty="لا صرف لملاك هذا الشهر" render={(r) => ({
          title: r.customer || 'مالك',
          sub: `${r.notes || when(r.date)} · ${r.vehicle || r.method || ''}`,
        })} />
      </section>

      {(data.client_payouts || []).length > 0 ? (
        <section className="rpm-panel">
          <div className="rpm-panel__head"><h3>مردودات عملاء (فائض / استرداد)</h3></div>
          <MoneyRows rows={data.client_payouts} empty="لا مردودات عملاء هذا الشهر" render={(r) => ({
            title: `${r.contract || 'رصيد عميل'} · ${r.customer || ''}`.trim(),
            sub: `${when(r.date)} · ${r.method || ''}${r.notes ? ` · ${r.notes}` : ''}`,
          })} />
        </section>
      ) : null}

      <section className="rpm-panel">
        <div className="rpm-panel__head"><h3>مخالفات للمتابعة</h3></div>
        <MoneyRows rows={data.violations} empty="مخالفات للمتابعة" render={(r) => ({
          title: `${r.plate || ''} · ${r.customer || 'بدون عميل'}`,
          sub: `${when(r.date)} · ${r.status || 'متابعة'}`,
        })} />
      </section>

      <section className="rpm-panel">
        <div className="rpm-panel__head"><h3>إقفال الشهر</h3></div>
        <p className="muted" style={{ marginBlockEnd: 0 }}>
          خيار إقفال الشهر المحاسبي ملغى — تصفية الرواتب وملاك العربيات تُسجَّل على الشهر السابق من بداية الشهر الجديد.
        </p>
      </section>
    </div>
  )
}
