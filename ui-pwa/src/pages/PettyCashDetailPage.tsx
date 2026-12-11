import { useEffect, useMemo, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { api, type ApiError } from '@/shared/api/client'
import { useAuth } from '@/shared/auth/AuthContext'
import { todayCivilIso } from '@/shared/lib/dates'
import { formatMoney, formatDate, formatDateTime } from '@/shared/lib/format'
import { useQueryTab } from '@/shared/lib/useQueryTab'
import {
  PageHeader, Button, BackNavButton, Sheet, TextAreaField, MoneyField, DateField,
  useToast, SkeletonBlock, ErrorState, StatusPill, MetricCardGrid, FilterBar, DataTable,
  IconWallet, IconCash, IconReceipt,
  type DataColumn,
} from '@/shared/ui'
import { ExpenseSheet } from '@/shared/forms/ExpenseSheet'
import { WorkOrderSheet } from '@/shared/forms/WorkOrderSheet'
import './pages.css'
import './PettyCashDetailPage.css'

type Account = {
  id: number
  employee_id: number
  limit_amount: number
  balance: number
  is_active: boolean
  employee?: { id: number; name: string; job_title?: string | null }
}

type Summary = {
  employee_name?: string | null
  employee_role?: string | null
  limit_amount: number
  opening_balance?: number
  total_topup: number
  total_spent: number
  total_returned: number
  lifetime_topup?: number
  lifetime_spent?: number
  lifetime_returned?: number
  balance: number
  current_balance?: number
  last_cleared_on?: string | null
  is_active: boolean
  ledger_count: number
  movements_after_clearance?: number
  spent_after_clearance?: number
}

type LedgerRow = {
  id: string
  movement_id?: number | null
  occurred_on: string
  created_at?: string | null
  category: 'topup' | 'expense' | 'maintenance' | 'inventory' | 'settlement' | 'reversal' | 'opening' | string
  direction: 'in' | 'out'
  label: string
  source_label?: string | null
  performed_by_name?: string | null
  amount: number
  signed_amount: number
  balance_before?: number
  balance_after?: number
  running_balance: number
  notes?: string | null
  clearance_status?: 'open' | 'settled' | 'clearance' | string | null
  clearance_no?: number | null
  clearance_on?: string | null
  clearance_label?: string | null
  period_locked?: boolean
  expense?: {
    id: number
    title: string
    category?: string | null
    amount: number
    spent_on?: string | null
    vehicle_id?: number | null
    work_order_id?: number | null
  } | null
  work_order?: {
    id: number
    workshop?: string | null
    status?: string | null
    opened_on?: string | null
    vehicle_id?: number | null
  } | null
  vehicle?: {
    id: number
    brand?: string
    model?: string
    plate?: string
    label?: string
  } | null
  parts?: Array<{ id: number; description?: string | null; quantity?: number; amount?: number }>
}

const LedgerTabs = ['all', 'open', 'settled', 'topup', 'expense', 'maintenance', 'settlement'] as const

const categoryLabel: Record<string, string> = {
  topup: 'تغذية',
  expense: 'مصروف',
  maintenance: 'صيانة',
  inventory: 'مخزون',
  settlement: 'تسوية',
  clearance: 'تصفية',
  reversal: 'عكس تعديل',
  opening: 'افتتاحي',
}

export function PettyCashDetailPage() {
  const { id } = useParams()
  const toast = useToast()
  const { user, can } = useAuth()
  const canManagePetty = can('petty_cash.manage') || can('hr.custody')
  const canSelfTopup = can('petty_cash.self_topup')
  const [account, setAccount] = useState<Account | null>(null)
  const [summary, setSummary] = useState<Summary | null>(null)
  const [ledger, setLedger] = useState<LedgerRow[]>([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [search, setSearch] = useState('')
  const [dateFrom, setDateFrom] = useState('')
  const [dateTo, setDateTo] = useState('')
  const [chip, setChip] = useQueryTab({ allowed: LedgerTabs, defaultValue: 'all' })
  const [moveOpen, setMoveOpen] = useState(false)
  const [moveMode, setMoveMode] = useState<'topup' | 'return' | 'self_topup'>('topup')
  const [saving, setSaving] = useState(false)
  const [move, setMove] = useState({ amount: '', moved_on: todayCivilIso(), notes: '' })
  const [clearanceOpen, setClearanceOpen] = useState(false)
  const [clearance, setClearance] = useState<{ notes: string; mode: 'keep' | 'zero'; balance_after: string }>({
    notes: '',
    mode: 'keep',
    balance_after: '',
  })
  const [clearancePreview, setClearancePreview] = useState<{
    summary: Summary
    rows: LedgerRow[]
    orphanRows: LedgerRow[]
    total_topup: number
    total_spent: number
    total_returned: number
    opening_balance: number
    remaining: number
  } | null>(null)
  const [clearancePreviewLoading, setClearancePreviewLoading] = useState(false)
  const [clearanceNowLabel, setClearanceNowLabel] = useState(() => formatDateTime(new Date().toISOString()))
  const [expenseOpen, setExpenseOpen] = useState(false)
  const [woOpen, setWoOpen] = useState(false)

  const isOwnAccount = Boolean(
    account && user?.employee_id != null && Number(user.employee_id) === Number(account.employee_id),
  )

  const canSpendOnThisAccount = Boolean(account && (canManagePetty || isOwnAccount))
  const canTopupThisAccount = Boolean(account && (canManagePetty || (canSelfTopup && isOwnAccount)))

  async function load() {
    if (!id) return
    setLoading(true)
    setError('')
    try {
      const qs = new URLSearchParams()
      if (dateFrom) qs.set('from', dateFrom)
      if (dateTo) qs.set('to', dateTo)
      const query = qs.toString()
      const res = await api<{
        data: {
          account: Account
          summary: Summary
          ledger: LedgerRow[]
        }
      }>(`/petty-cash/${id}${query ? `?${query}` : ''}`)
      setAccount(res.data.account)
      setSummary(res.data.summary)
      setLedger(res.data.ledger || [])
    } catch (e) {
      setError((e as ApiError).message)
    } finally {
      setLoading(false)
    }
  }

  useEffect(() => { void load() }, [id, dateFrom, dateTo])

  useEffect(() => {
    if (!clearanceOpen) return
    const tick = () => setClearanceNowLabel(formatDateTime(new Date().toISOString()))
    tick()
    const timer = window.setInterval(tick, 30_000)
    return () => window.clearInterval(timer)
  }, [clearanceOpen])

  const chips = useMemo(() => {
    const counts = {
      all: ledger.length,
      open: ledger.filter((r) => (r.clearance_status || 'open') === 'open').length,
      settled: ledger.filter((r) => r.clearance_status === 'settled' || r.clearance_status === 'clearance').length,
      topup: ledger.filter((r) => r.category === 'topup').length,
      expense: ledger.filter((r) => r.category === 'expense' || r.category === 'inventory' || r.category === 'reversal').length,
      maintenance: ledger.filter((r) => r.category === 'maintenance').length,
      settlement: ledger.filter((r) => r.category === 'settlement' || r.category === 'clearance').length,
    }
    return [
      { id: 'all', label: `الكل (${counts.all})` },
      { id: 'open', label: `مفتوحة (${counts.open})` },
      { id: 'settled', label: `مُصفَّاة (${counts.settled})` },
      { id: 'topup', label: `تغذية (${counts.topup})` },
      { id: 'expense', label: `مصروفات (${counts.expense})` },
      { id: 'maintenance', label: `صيانة (${counts.maintenance})` },
      { id: 'settlement', label: `تسويات (${counts.settlement})` },
    ]
  }, [ledger])

  const filtered = useMemo(() => {
    const q = search.trim().toLowerCase()
    return ledger.filter((r) => {
      if (chip === 'open') {
        if ((r.clearance_status || 'open') !== 'open') return false
      } else if (chip === 'settled') {
        if (!['settled', 'clearance'].includes(String(r.clearance_status || ''))) return false
      } else if (chip === 'expense') {
        if (!['expense', 'inventory', 'reversal'].includes(r.category)) return false
      } else if (chip === 'settlement') {
        if (!['settlement', 'clearance'].includes(r.category)) return false
      } else if (chip !== 'all' && r.category !== chip) {
        return false
      }
      if (!q) return true
      const hay = `${r.label} ${r.source_label || ''} ${r.performed_by_name || ''} ${r.notes || ''} ${r.vehicle?.label || ''} ${r.vehicle?.plate || ''} ${r.expense?.title || ''} ${r.work_order?.workshop || ''} ${r.clearance_label || ''} ${r.clearance_no || ''}`.toLowerCase()
      return hay.includes(q)
    })
  }, [ledger, chip, search])

  const columns: DataColumn<LedgerRow>[] = [
    {
      id: 'date',
      header: 'التاريخ',
      cell: (r) => formatDate(r.occurred_on),
      sortValue: (r) => r.occurred_on,
      mobile: 'subtitle',
    },
    {
      id: 'kind',
      header: 'النوع',
      cell: (r) => (
        <span className={`pcd-badge pcd-badge--${r.category}`}>
          {categoryLabel[r.category] || r.category}
        </span>
      ),
      sortValue: (r) => r.category,
    },
    {
      id: 'clearance',
      header: 'التصفية',
      cell: (r) => {
        const status = r.clearance_status || 'open'
        const tone = status === 'settled' || status === 'clearance' ? 'settled' : 'open'
        return (
          <span className={`pcd-clearance-pill pcd-clearance-pill--${tone}`}>
            {r.clearance_label
              || (status === 'settled' && r.clearance_no
                ? `مُصفَّاة · تصفية #${r.clearance_no}`
                : status === 'clearance' && r.clearance_no
                  ? `تصفية #${r.clearance_no}`
                  : 'مفتوحة · لم تُصفَّ')}
            {r.clearance_on && status === 'settled' ? (
              <span className="pcd-clearance-pill__date">{formatDate(r.clearance_on)}</span>
            ) : null}
          </span>
        )
      },
      sortValue: (r) => r.clearance_no || (r.clearance_status === 'open' ? 0 : 1),
      mobile: 'badge',
    },
    {
      id: 'label',
      header: 'البيان والمصدر',
      cell: (r) => (
        <div className="pcd-ledger-main">
          <strong className="rpm-table__primary">{r.label}</strong>
          {r.source_label ? <span className="rpm-table__sub">المصدر: {r.source_label}</span> : null}
          {r.parts && r.parts.length > 0 ? (
            <span className="rpm-table__sub">
              قطع: {r.parts.map((p) => p.description || `بند #${p.id}`).join(' · ')}
            </span>
          ) : null}
          {r.notes ? <span className="rpm-table__sub">{r.notes}</span> : null}
        </div>
      ),
      sortValue: (r) => r.label,
      mobile: 'title',
    },
    {
      id: 'actor',
      header: 'من سجّل',
      cell: (r) => r.performed_by_name || '—',
      sortValue: (r) => r.performed_by_name || '',
    },
    {
      id: 'vehicle',
      header: 'العربية',
      cell: (r) => (
        r.vehicle ? (
          <Link className="pcd-link" to={`/vehicles/${r.vehicle.id}`}>
            {r.vehicle.label || `${r.vehicle.brand} ${r.vehicle.model} · ${r.vehicle.plate}`}
          </Link>
        ) : 'عام'
      ),
      sortValue: (r) => r.vehicle?.plate || '',
    },
    {
      id: 'amount',
      header: 'المبلغ',
      cell: (r) => (
        <strong className={r.direction === 'in' ? 'pcd-amt pcd-amt--in' : 'pcd-amt pcd-amt--out'}>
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
          {typeof r.balance_before === 'number'
            ? `${formatMoney(r.balance_before)} ← ${formatMoney(r.running_balance)}`
            : formatMoney(r.running_balance)}
        </span>
      ),
      sortValue: (r) => Number(r.running_balance),
    },
  ]

  async function saveMove() {
    if (!account) return
    const amount = Math.trunc(Number(String(move.amount).replace(/,/g, '').trim()))
    if (!Number.isFinite(amount) || amount < 1) {
      toast.error('أدخل مبلغاً صحيحاً أكبر من صفر.')
      return
    }
    setSaving(true)
    try {
      if (moveMode === 'self_topup') {
        await api('/petty-cash/self-topup', {
          method: 'POST',
          json: {
            amount,
            moved_on: move.moved_on || todayCivilIso(),
            notes: move.notes || undefined,
          },
        })
        toast.success('تمت إضافة المبلغ إلى عهدتك بنجاح.')
      } else {
        await api(`/petty-cash/${account.id}/move`, {
          method: 'POST',
          json: {
            type: moveMode,
            amount,
            moved_on: move.moved_on || todayCivilIso(),
            notes: move.notes || (moveMode === 'topup' ? 'تغذية عهدة' : 'سحب / استرداد من العهدة'),
          },
        })
        toast.success(moveMode === 'topup' ? 'تم تغذية العهدة.' : 'تم سحب المبلغ من العهدة.')
      }
      setMoveOpen(false)
      setMove({ amount: '', moved_on: todayCivilIso(), notes: '' })
      await load()
    } catch (e) {
      toast.error((e as ApiError).message)
    } finally {
      setSaving(false)
    }
  }

  function buildClearancePreview(summaryData: Summary, ledgerRows: LedgerRow[]) {
    const period: LedgerRow[] = []
    for (const row of ledgerRows) {
      if (row.category === 'clearance') break
      period.push(row)
    }

    // التصفية على الرصيد الفعلي فقط — حركات العهدة المسجّلة، بلا مصروفات يتيمة ولا رصيد افتتاحي محسوب للتوفيق
    const rows = period.filter((row) => row.movement_id != null)
    const orphanRows = period.filter((row) => (
      row.movement_id == null
      && row.category !== 'opening'
      && row.category !== 'clearance'
    ))

    let totalTopup = 0
    let totalSpent = 0
    let totalReturned = 0
    for (const row of rows) {
      const amount = Math.abs(Number(row.amount) || 0)
      if (row.category === 'topup' || row.category === 'reversal') {
        if (row.category === 'topup') totalTopup += amount
        else totalSpent = Math.max(0, totalSpent - amount)
      } else if (row.category === 'settlement') {
        totalReturned += amount
      } else {
        totalSpent += amount
      }
    }

    const remaining = Number(summaryData.current_balance ?? summaryData.balance ?? 0)
    const openingBalance = Math.max(0, remaining - totalTopup + totalSpent + totalReturned)

    return {
      summary: summaryData,
      rows,
      orphanRows,
      total_topup: totalTopup,
      total_spent: totalSpent,
      total_returned: totalReturned,
      opening_balance: openingBalance,
      remaining,
    }
  }

  async function openClearanceSheet() {
    if (!id) return
    setClearance({ notes: '', mode: 'keep', balance_after: '' })
    setClearanceNowLabel(formatDateTime(new Date().toISOString()))
    setClearanceOpen(true)
    setClearancePreview(null)
    setClearancePreviewLoading(true)
    try {
      // بلا فلتر تاريخ — معاينة فترة العدّ الحالية كاملة قبل التصفية
      const res = await api<{
        data: { summary: Summary; ledger: LedgerRow[] }
      }>(`/petty-cash/${id}`)
      const preview = buildClearancePreview(res.data.summary, res.data.ledger || [])
      setClearancePreview(preview)
      // افتراضي: إبقاء المتبقي معه — قابل للتعديل من الحقل
      setClearance({
        notes: '',
        mode: 'keep',
        balance_after: String(Math.max(0, Math.trunc(preview.remaining))),
      })
    } catch (e) {
      toast.error((e as ApiError).message)
    } finally {
      setClearancePreviewLoading(false)
    }
  }

  async function saveClearance() {
    if (!account) return
    const current = Number(
      clearancePreview?.remaining
        ?? clearancePreview?.summary.current_balance
        ?? clearancePreview?.summary.balance
        ?? summary?.current_balance
        ?? summary?.balance
        ?? 0,
    )
    if (current < 0) {
      toast.error('لا يمكن التصفية والرصيد سالب — سدّد العجز أولاً.')
      return
    }
    let balanceAfter = 0
    if (clearance.mode === 'zero') {
      balanceAfter = 0
    } else {
      const raw = String(clearance.balance_after ?? '').replace(/,/g, '').trim()
      const parsed = raw === '' ? Math.max(0, Math.trunc(current)) : Math.trunc(Number(raw))
      if (!Number.isFinite(parsed) || parsed < 0) {
        toast.error('أدخل رصيداً بعد التصفية صحيحاً (صفر أو أكثر).')
        return
      }
      balanceAfter = parsed
    }
    setSaving(true)
    try {
      // التاريخ/الوقت من السيرفر لحظة التأكيد — بلا اختيار يدوي
      const res = await api<{ message?: string }>(`/petty-cash/${account.id}/clearance`, {
        method: 'POST',
        json: {
          notes: clearance.notes || undefined,
          balance_after: balanceAfter,
        },
      })
      toast.success(res.message || 'تم تصفية العهدة.')
      setClearanceOpen(false)
      setClearancePreview(null)
      setClearance({ notes: '', mode: 'keep', balance_after: '' })
      await load()
    } catch (e) {
      toast.error((e as ApiError).message)
    } finally {
      setSaving(false)
    }
  }

  if (loading) return <div className="rpm-stack"><SkeletonBlock rows={8} /></div>
  if (error || !account || !summary) {
    return (
      <div className="rpm-stack">
        <ErrorState
          title="تعذّر تحميل العهدة"
          description={error || 'غير موجودة'}
          action={<BackNavButton to="/petty-cash" label="رجوع للعهدة" />}
        />
      </div>
    )
  }

  const employeeName = summary.employee_name || account.employee?.name || `موظف #${account.employee_id}`
  const employeeRole = summary.employee_role || account.employee?.job_title || '—'

  return (
    <div className="rpm-stack pcd">
      <PageHeader
        title={`عهدة · ${employeeName}`}
        subtitle={`${employeeRole} · كل الحركات الظاهرة هنا تبع هذا الموظف فقط`}
        action={<BackNavButton to="/petty-cash" label="رجوع للعهدة" />}
      />

      <div className="pcd-identity">
        <div className="pcd-identity__main">
          <div>
            <p className="pcd-identity__role">صاحب العهدة · {employeeRole}</p>
            <h2>{employeeName}</h2>
            <p className="pcd-identity__hint muted">
              التغذية والمنصرف والرصيد يخصّون {employeeName} وحده — مش مجمّع موظفين.
            </p>
          </div>
          <StatusPill
            status={account.is_active ? 'active' : 'cancelled'}
            label={account.is_active ? 'عهدة نشطة' : 'موقوفة'}
          />
        </div>
        {(canTopupThisAccount || canManagePetty || canSpendOnThisAccount) ? (
          <div className="pcd-actions" role="toolbar" aria-label="إجراءات العهدة">
            {canSpendOnThisAccount ? (
              <Button size="sm" variant="accent" onClick={() => setExpenseOpen(true)}>
                مصروف
              </Button>
            ) : null}
            {canSpendOnThisAccount ? (
              <Button size="sm" variant="secondary" onClick={() => setWoOpen(true)}>
                صيانة
              </Button>
            ) : null}
            {canTopupThisAccount ? (
              <Button
                size="sm"
                variant="secondary"
                onClick={() => {
                  setMoveMode(canManagePetty ? 'topup' : 'self_topup')
                  setMove({ amount: '', moved_on: todayCivilIso(), notes: '' })
                  setMoveOpen(true)
                }}
              >
                {canManagePetty ? 'تغذية' : 'إضافة'}
              </Button>
            ) : null}
            {canManagePetty ? (
              <Button
                size="sm"
                variant="secondary"
                onClick={() => {
                  setMoveMode('return')
                  setMove({ amount: String(summary.current_balance ?? summary.balance ?? 0), moved_on: todayCivilIso(), notes: 'سحب / استرداد من العهدة' })
                  setMoveOpen(true)
                }}
              >
                سحب
              </Button>
            ) : null}
            {canManagePetty ? (
              <Button
                size="sm"
                variant="secondary"
                onClick={() => void openClearanceSheet()}
              >
                تصفية
              </Button>
            ) : null}
          </div>
        ) : null}
      </div>

      <MetricCardGrid
        label={summary.last_cleared_on
          ? `ملخص الفترة الحالية · من بعد التصفية ${formatDate(summary.last_cleared_on)}`
          : 'ملخص العهدة'}
        items={[
          {
            id: 'topup',
            label: summary.last_cleared_on ? 'عهدة الفترة' : 'إجمالي العهدة',
            value: summary.total_topup,
            format: 'money',
            tone: 'success',
            icon: <IconCash size={16} />,
          },
          {
            id: 'spent',
            label: summary.last_cleared_on ? 'منصرف الفترة' : 'إجمالي المنصرف',
            value: summary.total_spent,
            format: 'money',
            tone: 'warning',
            icon: <IconReceipt size={16} />,
          },
          { id: 'balance', label: 'الرصيد المتبقي الحالي', value: summary.balance, format: 'money', tone: summary.balance > 0 ? 'success' : 'warning', icon: <IconWallet size={16} /> },
        ]}
      />

      <section className="rpm-panel pcd-ledger">
        <div className="rpm-panel__head">
          <h3>سجل حركات العهدة الكامل</h3>
          <span className="muted">{summary.ledger_count} حركة</span>
        </div>
        <div className="rpm-form-grid" style={{ marginBlockEnd: '0.75rem' }}>
          <DateField label="من تاريخ" value={dateFrom} onChange={(e) => setDateFrom(e.target.value)} />
          <DateField label="إلى تاريخ" value={dateTo} onChange={(e) => setDateTo(e.target.value)} />
        </div>
        <FilterBar
          search={search}
          onSearchChange={setSearch}
          chips={chips}
          activeChip={chip}
          onChipChange={setChip}
          placeholder="بحث بالبيان أو المصدر أو من سجّل أو اللوحة…"
        />
        <DataTable
          label="حركات العهدة"
          rows={filtered}
          columns={columns}
          rowKey={(r) => r.id}
          rowLabel={(r) => r.label}
          emptyTitle="لا حركات في هذا الفلتر"
          emptyDescription="سجّل تغذية أو مصروفاً أو أمر شغل من العهدة ليظهر هنا."
        />
      </section>

      <Sheet
        open={moveOpen}
        title={moveMode === 'return' ? 'سحب / استرداد من العهدة' : moveMode === 'self_topup' ? 'إضافة عهدة لنفسي' : 'تغذية العهدة'}
        onClose={() => setMoveOpen(false)}
        footer={
          <>
            <Button loading={saving} onClick={() => void saveMove()}>تأكيد</Button>
            <Button variant="secondary" onClick={() => setMoveOpen(false)}>إلغاء</Button>
          </>
        }
      >
        <div className="rpm-form-grid">
          <MoneyField
            label="المبلغ"
            required
            value={move.amount}
            onChange={(e) => setMove({ ...move, amount: e.target.value })}
            hint={moveMode === 'return'
              ? `الرصيد الحالي ${formatMoney(summary.current_balance ?? summary.balance)} — يمكن سحب جزء أو الكل`
              : 'يُضاف إلى رصيد العهدة ويُحسب من قاعدة البيانات مباشرة'}
          />
          <DateField
            label="تاريخ الحركة"
            required
            value={move.moved_on}
            onChange={(e) => setMove({ ...move, moved_on: e.target.value })}
          />
          {moveMode === 'return' && (summary.current_balance ?? summary.balance) > 0 ? (
            <Button
              type="button"
              variant="secondary"
              size="sm"
              onClick={() => setMove({ ...move, amount: String(summary.current_balance ?? summary.balance), notes: move.notes || 'سحب الرصيد بالكامل' })}
            >
              سحب الرصيد بالكامل ({formatMoney(summary.current_balance ?? summary.balance)})
            </Button>
          ) : null}
          <TextAreaField label="ملاحظات" value={move.notes} onChange={(e) => setMove({ ...move, notes: e.target.value })} />
        </div>
      </Sheet>

      <Sheet
        open={clearanceOpen}
        title={`تصفية عهدة · ${employeeName}`}
        onClose={() => { setClearanceOpen(false); setClearancePreview(null) }}
        footer={
          <>
            <Button
              loading={saving}
              disabled={(() => {
                const rem = Number(clearancePreview?.remaining ?? summary.current_balance ?? summary.balance ?? 0)
                if (clearancePreviewLoading || rem < 0) return true
                if (clearance.mode !== 'keep') return false
                const raw = String(clearance.balance_after ?? '').replace(/,/g, '').trim()
                if (raw === '') return false
                const n = Math.trunc(Number(raw))
                return !Number.isFinite(n) || n < 0
              })()}
              onClick={() => void saveClearance()}
            >
              تأكيد التصفية
            </Button>
            <Button variant="secondary" onClick={() => { setClearanceOpen(false); setClearancePreview(null) }}>إلغاء</Button>
          </>
        }
      >
        <div className="pcd-clearance">
          {Number(clearancePreview?.remaining ?? summary.current_balance ?? summary.balance ?? 0) < 0 ? (
            <p className="pcd-clearance__plan" role="alert" style={{ color: 'var(--danger-ink, #991b1b)' }}>
              الرصيد سالب حالياً — سُدِّ العجز (بتغذية أو تعديل) قبل التصفية. زر التأكيد معطّل لهذا السبب.
            </p>
          ) : null}

          {(() => {
            const remainingNow = Number(clearancePreview?.remaining ?? summary.current_balance ?? summary.balance ?? 0)
            const mode = clearance.mode
            const raw = String(clearance.balance_after ?? '').replace(/,/g, '').trim()
            const parsedKeep = raw === '' ? Math.max(0, Math.trunc(remainingNow)) : Math.trunc(Number(raw))
            const desiredOk = mode === 'zero' || (Number.isFinite(parsedKeep) && parsedKeep >= 0)
            const desired = mode === 'zero' ? 0 : (desiredOk ? parsedKeep : 0)
            const returned = desiredOk ? Math.max(0, remainingNow - desired) : 0
            const carried = desiredOk ? Math.min(Math.max(0, remainingNow), desired) : 0
            const extra = desiredOk ? Math.max(0, desired - Math.max(0, remainingNow)) : 0
            return (
              <>
                <p className="pcd-clearance__when muted">
                  وقت التصفية يُسجَّل تلقائياً عند التأكيد
                  {clearanceNowLabel ? ` · الآن ${clearanceNowLabel}` : ''}
                </p>
                <div className="pcd-clearance__choice" role="radiogroup" aria-label="الرصيد بعد التصفية">
                  <button
                    type="button"
                    role="radio"
                    aria-checked={mode === 'keep'}
                    className={`pcd-clearance__choice-btn${mode === 'keep' ? ' is-active' : ''}`}
                    disabled={clearancePreviewLoading}
                    onClick={() => setClearance({
                      ...clearance,
                      mode: 'keep',
                      balance_after: clearance.balance_after || String(Math.max(0, Math.trunc(remainingNow))),
                    })}
                  >
                    <strong>إبقاء المتبقي</strong>
                    <span>عدّل المبلغ اللي هيفضل معاه</span>
                    {mode === 'keep' ? <em>الافتراضي</em> : null}
                  </button>
                  <button
                    type="button"
                    role="radio"
                    aria-checked={mode === 'zero'}
                    className={`pcd-clearance__choice-btn${mode === 'zero' ? ' is-active' : ''}`}
                    disabled={clearancePreviewLoading}
                    onClick={() => setClearance({ ...clearance, mode: 'zero' })}
                  >
                    <strong>تصفية ورصيده صفر</strong>
                    <span>استلام {formatMoney(Math.max(0, remainingNow))} للصندوق</span>
                  </button>
                </div>
                {mode === 'keep' ? (
                  <MoneyField
                    label="الرصيد معه بعد التصفية"
                    required
                    value={clearance.balance_after}
                    onChange={(e) => setClearance({ ...clearance, mode: 'keep', balance_after: e.target.value })}
                    hint={`المتبقي الحالي ${formatMoney(Math.max(0, remainingNow))} — عدّل الرقم لو هتستلم جزء للصندوق أو هتديله زيادة.`}
                  />
                ) : null}
                {desiredOk ? (
                  <p className="pcd-clearance__plan muted">
                    بعد التأكيد:
                    {carried > 0 ? ` يبقى معه ${formatMoney(carried)}` : ' لا يبقى معه شيء'}
                    {extra > 0 ? ` · تغذية إضافية ${formatMoney(extra)}` : ''}
                    {returned > 0 ? ` · يُستلم للصندوق ${formatMoney(returned)}` : ''}
                    {` · الرصيد النهائي ${formatMoney(desired)}`}
                  </p>
                ) : (
                  <p className="pcd-clearance__plan" role="alert" style={{ color: 'var(--danger-ink, #991b1b)' }}>
                    أدخل مبلغاً صحيحاً (صفر أو أكثر) ليُعتمد عند التأكيد.
                  </p>
                )}
              </>
            )
          })()}

          <div className="pcd-clearance__list-head">
            <h4>حركات العهدة في الفترة</h4>
            <span className="muted">
              {clearancePreviewLoading
                ? 'جاري التحميل…'
                : `${clearancePreview?.rows.length ?? 0} حركة تؤثر على الرصيد`}
            </span>
          </div>

          {clearancePreviewLoading ? (
            <SkeletonBlock rows={4} />
          ) : (clearancePreview?.rows.length ?? 0) === 0 ? (
            <p className="muted" style={{ margin: 0 }}>لا حركات عهدة في الفترة الحالية — التصفية ستبدأ عدّاً جديداً من الصفر.</p>
          ) : (
            <ul className="pcd-clearance__list" aria-label="ملخص معاملات التصفية">
              {(clearancePreview?.rows ?? []).map((row) => (
                <li key={row.id} className="pcd-clearance__row">
                  <div className="pcd-clearance__row-main">
                    <span className={`pcd-badge pcd-badge--${row.category}`}>
                      {categoryLabel[row.category] || row.category}
                    </span>
                    <div>
                      <strong>{row.label}</strong>
                      <span className="pcd-clearance__row-meta">
                        {formatDate(row.occurred_on)}
                        {row.vehicle?.plate || row.vehicle?.label
                          ? ` · ${row.vehicle.label || row.vehicle.plate}`
                          : ' · عام'}
                        {row.performed_by_name ? ` · ${row.performed_by_name}` : ''}
                      </span>
                    </div>
                  </div>
                  <strong className={`tabular-nums ${row.direction === 'in' ? 'pcd-amt--in' : 'pcd-amt--out'}`}>
                    {row.direction === 'in' ? '+' : '−'}{formatMoney(row.amount)}
                  </strong>
                </li>
              ))}
            </ul>
          )}

          {(clearancePreview?.orphanRows.length ?? 0) > 0 ? (
            <div className="pcd-clearance__orphans" role="note">
              <strong>تنبيه محاسبي:</strong>
              <span>
                {' '}هناك {clearancePreview?.orphanRows.length} مصروف/بند مربوط بالموظف بدون حركة خصم عهدة —
                لا يدخل في المتبقي عند التصفية.
                {' '}
                {(clearancePreview?.orphanRows ?? []).map((row) => `${row.label} (${formatMoney(row.amount)})`).join(' · ')}
              </span>
            </div>
          ) : null}

          <TextAreaField
            label="ملاحظات"
            value={clearance.notes}
            onChange={(e) => setClearance({ ...clearance, notes: e.target.value })}
          />
        </div>
      </Sheet>

      <ExpenseSheet
        open={expenseOpen}
        custodyEmployee={{ id: account.employee_id, name: employeeName }}
        onClose={() => setExpenseOpen(false)}
        onSaved={() => void load()}
      />
      <WorkOrderSheet
        open={woOpen}
        custodyEmployee={{ id: account.employee_id, name: employeeName }}
        onClose={() => setWoOpen(false)}
        onSaved={() => void load()}
      />
    </div>
  )
}
