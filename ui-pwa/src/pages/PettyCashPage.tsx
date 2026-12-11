import { useEffect, useState } from 'react'
import { useLocation, useNavigate } from 'react-router-dom'
import { detailNavState } from '@/shared/lib/detailNav'
import { pinScrollForNavigation, readScrollY, routeScrollKey } from '@/shared/lib/scrollMemory'
import { api, type ApiError } from '@/shared/api/client'
import { useAuth } from '@/shared/auth/AuthContext'
import { todayCivilIso } from '@/shared/lib/dates'
import { formatMoney } from '@/shared/lib/format'
import {
  PageHeader, Button, Sheet, Fab, MoneyField, SelectField, TextAreaField, DateField,
  useToast, DataTable, IconWallet, IconEye, IconCash, type DataColumn,
} from '@/shared/ui'
import './pages.css'

type Account = {
  id: number
  employee_id: number
  limit_amount: number
  balance: number
  total_topup?: number
  total_spent?: number
  total_returned?: number
  is_active: boolean
  employee?: { id: number; name: string; job_title?: string }
}

type Employee = { id: number; name: string; job_title?: string }

const columns: DataColumn<Account>[] = [
  {
    id: 'employee',
    header: 'الموظف',
    cell: (a) => <strong className="rpm-table__primary">{a.employee?.name || `موظف #${a.employee_id}`}</strong>,
    sortValue: (a) => a.employee?.name,
    mobile: 'title',
  },
  { id: 'job', header: 'الوظيفة', cell: (a) => a.employee?.job_title || '—', sortValue: (a) => a.employee?.job_title, mobile: 'subtitle' },
  { id: 'topup', header: 'الإضافات', cell: (a) => <span className="tabular-nums">{formatMoney(a.total_topup ?? 0)}</span>, sortValue: (a) => Number(a.total_topup ?? 0) },
  { id: 'spent', header: 'المنصرف', cell: (a) => <span className="tabular-nums">{formatMoney(a.total_spent ?? 0)}</span>, sortValue: (a) => Number(a.total_spent ?? 0) },
  { id: 'balance', header: 'الرصيد الحالي', cell: (a) => <strong className="tabular-nums">{formatMoney(a.balance)}</strong>, sortValue: (a) => Number(a.balance), mobile: 'badge' },
]

export function PettyCashPage() {
  const toast = useToast()
  const { user, can, isIntegrator } = useAuth()
  const canView = can('petty_cash.view') || can('petty_cash.manage') || can('petty_cash.self_topup') || can('hr.custody')
  const canManage = can('petty_cash.manage') || can('hr.custody')
  /** فتح عهدة لموظف من الدليل = سوبر أدمن فقط */
  const canOpenForEmployee = isIntegrator && canManage
  const canSelfTopup = can('petty_cash.self_topup') && Boolean(user?.employee_id)
  const navigate = useNavigate()
  const location = useLocation()
  const openAccount = (id: number) => {
    pinScrollForNavigation(routeScrollKey(location.pathname, location.search), readScrollY())
    navigate(`/petty-cash/${id}`, { state: detailNavState(location.pathname, location.search) })
  }
  const [rows, setRows] = useState<Account[]>([])
  const [page, setPage] = useState(1)
  const [meta, setMeta] = useState({ current_page: 1, last_page: 1, total: 0 })
  const [employees, setEmployees] = useState<Employee[]>([])
  const [loading, setLoading] = useState(true)
  const [open, setOpen] = useState(false)
  const [selfOpen, setSelfOpen] = useState(false)
  const [moveOpen, setMoveOpen] = useState<Account | null>(null)
  const [saving, setSaving] = useState(false)
  const [form, setForm] = useState({ employee_id: '', balance: '', moved_on: todayCivilIso(), notes: '' })
  const [selfForm, setSelfForm] = useState({ amount: '', moved_on: todayCivilIso(), notes: '' })
  const [move, setMove] = useState({ type: 'topup', amount: '', moved_on: todayCivilIso(), notes: '' })

  async function load(nextPage = page) {
    setLoading(true)
    try {
      const res = await api<{ data: Account[]; meta?: { current_page: number; last_page: number; total: number } }>(`/petty-cash?page=${nextPage}&per_page=50`)
      setRows(res.data)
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
  }, [canView, page])

  async function openCreate() {
    if (!canOpenForEmployee) {
      toast.error('اختيار موظف من الدليل للسوبر أدمن فقط.')
      return
    }
    setForm({ employee_id: '', balance: '', moved_on: todayCivilIso(), notes: '' })
    setOpen(true)
    try {
      const res = await api<{ data: Employee[] }>('/employees/lookup')
      setEmployees(res.data)
    } catch {
      setEmployees([])
    }
  }

  function openSelfTopup() {
    setSelfForm({ amount: '', moved_on: todayCivilIso(), notes: '' })
    setSelfOpen(true)
  }

  async function saveAccount() {
    const amount = form.balance ? Math.trunc(Number(String(form.balance).replace(/,/g, '').trim())) : 0
    if (!form.employee_id) {
      toast.error('اختر الموظف.')
      return
    }
    if (!Number.isFinite(amount) || amount < 0) {
      toast.error('أدخل مبلغاً صحيحاً.')
      return
    }
    setSaving(true)
    try {
      await api('/petty-cash', {
        method: 'POST',
        json: {
          employee_id: Number(form.employee_id),
          limit_amount: 0,
          balance: amount,
          topup_amount: amount > 0 ? amount : undefined,
          moved_on: form.moved_on || undefined,
          notes: form.notes || undefined,
        },
      })
      toast.success(amount > 0 ? 'تم فتح/تغذية العهدة.' : 'تم حفظ العهدة.')
      setOpen(false)
      if (canView) await load()
    } catch (e) {
      toast.error((e as ApiError).message)
    } finally {
      setSaving(false)
    }
  }

  async function saveSelfTopup() {
    const amount = Math.trunc(Number(String(selfForm.amount).replace(/,/g, '').trim()))
    if (!Number.isFinite(amount) || amount < 1) {
      toast.error('أدخل مبلغاً صحيحاً أكبر من صفر.')
      return
    }
    setSaving(true)
    try {
      await api('/petty-cash/self-topup', {
        method: 'POST',
        json: {
          amount,
          moved_on: selfForm.moved_on || todayCivilIso(),
          notes: selfForm.notes || undefined,
        },
      })
      toast.success('تمت إضافة المبلغ إلى عهدتك بنجاح.')
      setSelfOpen(false)
      setSelfForm({ amount: '', moved_on: todayCivilIso(), notes: '' })
      await load()
    } catch (e) {
      toast.error((e as ApiError).message)
    } finally {
      setSaving(false)
    }
  }

  async function saveMove() {
    if (!moveOpen) return
    const amount = Math.trunc(Number(String(move.amount).replace(/,/g, '').trim()))
    if (!Number.isFinite(amount) || amount < 1) {
      toast.error('أدخل مبلغاً صحيحاً أكبر من صفر.')
      return
    }
    setSaving(true)
    try {
      await api(`/petty-cash/${moveOpen.id}/move`, {
        method: 'POST',
        json: {
          type: move.type,
          amount,
          moved_on: move.moved_on || todayCivilIso(),
          notes: move.notes || (move.type === 'topup' ? 'تغذية عهدة' : 'سحب / استرداد من العهدة'),
        },
      })
      toast.success('تم تسجيل حركة العهدة.')
      setMoveOpen(null)
      setMove({ type: 'topup', amount: '', moved_on: todayCivilIso(), notes: '' })
      await load()
    } catch (e) {
      toast.error((e as ApiError).message)
    } finally {
      setSaving(false)
    }
  }

  const primaryAction = canOpenForEmployee ? (
    <>
      {canSelfTopup ? <Button variant="secondary" onClick={openSelfTopup}>إضافة عهدة لنفسي</Button> : null}
      <Button onClick={() => void openCreate()}>عهدة جديدة</Button>
    </>
  ) : canSelfTopup ? (
    <Button onClick={openSelfTopup}>إضافة عهدة</Button>
  ) : canManage ? (
    <span className="muted" style={{ fontSize: '0.9rem' }}>عرض عهدتك فقط — فتح عهدة لموظف آخر للسوبر أدمن.</span>
  ) : null

  return (
    <div className="rpm-stack">
      <PageHeader
        title="العهدة النقدية"
        subtitle="كل صف = عهدة موظف واحد · الرصيد من قاعدة البيانات = السابق + الإضافات − المصروفات"
        action={primaryAction}
        mobileFab={canOpenForEmployee || canSelfTopup}
      />
      {canOpenForEmployee ? (
        <Fab label="عهدة جديدة" onClick={() => void openCreate()} />
      ) : canSelfTopup ? (
        <Fab label="إضافة عهدة" onClick={openSelfTopup} />
      ) : null}

      <DataTable
        label="العهد"
        rows={rows}
        columns={columns}
        rowKey={(a) => a.id}
        rowLabel={(a) => `عهدة ${a.employee?.name ?? ''}`}
        loading={loading}
        onRowClick={(a) => openAccount(a.id)}
        rowActions={(a) => [
          { id: 'view', label: 'عرض التفاصيل', icon: <IconEye size={16} />, onSelect: () => openAccount(a.id) },
          ...(canManage ? [
            {
              id: 'topup',
              label: 'تغذية عهدة',
              icon: <IconCash size={16} />,
              onSelect: () => { setMove({ type: 'topup', amount: '', moved_on: todayCivilIso(), notes: '' }); setMoveOpen(a) },
            },
            {
              id: 'return',
              label: 'سحب / استرداد من العهدة',
              icon: <IconWallet size={16} />,
              onSelect: () => { setMove({ type: 'return', amount: String(a.balance || ''), moved_on: todayCivilIso(), notes: '' }); setMoveOpen(a) },
            },
          ] : []),
          ...(!canManage && canSelfTopup && Number(a.employee_id) === Number(user?.employee_id) ? [
            {
              id: 'self_topup',
              label: 'إضافة عهدة',
              icon: <IconCash size={16} />,
              onSelect: openSelfTopup,
            },
          ] : []),
        ]}
        emptyTitle="لا توجد عهد مسجّلة"
        emptyDescription={canSelfTopup
          ? 'اضغط «إضافة عهدة» لتسجيل مبلغ استلمته على عهدتك باسمك وتاريخ اليوم.'
          : 'سجّل عهدة لموظف لتتبع التسليم والاستخدام والاسترداد.'}
        serverPagination={{
          page: meta.current_page,
          lastPage: meta.last_page,
          total: meta.total,
          perPage: 50,
          onPageChange: setPage,
        }}
      />

      <Sheet
        open={open}
        title="تسجيل عهدة"
        onClose={() => setOpen(false)}
        footer={<><Button loading={saving} onClick={() => void saveAccount()}>حفظ</Button><Button variant="secondary" onClick={() => setOpen(false)}>إلغاء</Button></>}
      >
        <div className="rpm-form-grid">
          <SelectField
            label="الموظف"
            required
            value={form.employee_id}
            onChange={(e) => setForm({ ...form, employee_id: e.target.value })}
            options={[{ value: '', label: 'اختر الموظف…' }, ...employees.map((e) => ({ value: String(e.id), label: `${e.name}${e.job_title ? ` · ${e.job_title}` : ''}` }))]}
          />
          <MoneyField
            label="مبلغ التغذية"
            value={form.balance}
            hint="يُضاف إلى رصيد الموظف من قاعدة البيانات — اتركه فارغاً لفتح عهدة برصيد صفر"
            onChange={(e) => setForm({ ...form, balance: e.target.value })}
          />
          <DateField
            label="تاريخ التغذية"
            value={form.moved_on}
            onChange={(e) => setForm({ ...form, moved_on: e.target.value })}
          />
          <TextAreaField label="ملاحظات" value={form.notes} onChange={(e) => setForm({ ...form, notes: e.target.value })} />
        </div>
      </Sheet>

      <Sheet
        open={selfOpen}
        title="إضافة عهدة لنفسي"
        onClose={() => setSelfOpen(false)}
        footer={<><Button loading={saving} onClick={() => void saveSelfTopup()}>إضافة للعهدة</Button><Button variant="secondary" onClick={() => setSelfOpen(false)}>إلغاء</Button></>}
      >
        <div className="rpm-form-grid">
          <MoneyField
            label="المبلغ المستلم"
            required
            value={selfForm.amount}
            hint={`تُسجَّل العملية باسمك (${user?.display_name || user?.name || ''}) وتُضاف تلقائياً على رصيد عهدتك`}
            onChange={(e) => setSelfForm({ ...selfForm, amount: e.target.value })}
          />
          <DateField
            label="تاريخ الاستلام"
            required
            value={selfForm.moved_on}
            onChange={(e) => setSelfForm({ ...selfForm, moved_on: e.target.value })}
          />
          <TextAreaField
            label="ملاحظات (مصدر المبلغ)"
            value={selfForm.notes}
            onChange={(e) => setSelfForm({ ...selfForm, notes: e.target.value })}
          />
        </div>
      </Sheet>

      <Sheet
        open={!!moveOpen}
        title={moveOpen ? `حركة عهدة · ${moveOpen.employee?.name || ''}` : ''}
        onClose={() => setMoveOpen(null)}
        footer={<><Button loading={saving} onClick={() => void saveMove()}>تأكيد</Button><Button variant="secondary" onClick={() => setMoveOpen(null)}>إلغاء</Button></>}
      >
        <div className="rpm-form-grid">
          <SelectField
            label="نوع الحركة"
            required
            value={move.type}
            onChange={(e) => setMove({ ...move, type: e.target.value })}
            options={[
              { value: 'topup', label: 'تغذية عهدة (إضافة للرصيد)' },
              { value: 'return', label: 'سحب / استرداد من العهدة' },
            ]}
          />
          <MoneyField
            label="المبلغ"
            required
            value={move.amount}
            hint={move.type === 'return' && moveOpen ? `الرصيد الحالي ${formatMoney(moveOpen.balance)} — يمكن سحب جزء أو الكل` : 'يُضاف إلى الرصيد من قاعدة البيانات'}
            onChange={(e) => setMove({ ...move, amount: e.target.value })}
          />
          <DateField
            label="تاريخ الحركة"
            required
            value={move.moved_on}
            onChange={(e) => setMove({ ...move, moved_on: e.target.value })}
          />
          {move.type === 'return' && moveOpen && moveOpen.balance > 0 ? (
            <Button
              type="button"
              variant="secondary"
              size="sm"
              onClick={() => setMove({ ...move, amount: String(moveOpen.balance) })}
            >
              سحب الرصيد بالكامل ({formatMoney(moveOpen.balance)})
            </Button>
          ) : null}
          <TextAreaField label="ملاحظات" value={move.notes} onChange={(e) => setMove({ ...move, notes: e.target.value })} />
        </div>
      </Sheet>
    </div>
  )
}
