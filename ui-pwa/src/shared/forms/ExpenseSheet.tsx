import { useEffect, useState } from 'react'
import { api, type ApiError } from '@/shared/api/client'
import { useAuth } from '@/shared/auth/AuthContext'
import { civilDateOnly, todayCivilIso } from '@/shared/lib/dates'
import { formatDate } from '@/shared/lib/format'
import {
  Button, Sheet, TextField, MoneyField, SelectField, TextAreaField, DateField, SwitchField, useToast,
} from '@/shared/ui'
import { vehicleSelectOption } from '@/shared/lib/vehicleSelect'

export type ExpenseEditInitial = {
  id: number
  title: string
  category?: string | null
  amount: number
  spent_on: string
  payment_method?: string | null
  notes?: string | null
  vehicle_id?: number | null
  work_order_id?: number | null
  employee_id?: number | null
  employee_name?: string | null
  from_petty_cash?: boolean
  scope?: 'vehicle' | 'general' | string | null
  recorded_by_name?: string | null
  vehicle?: { id: number; brand?: string; model?: string; plate?: string } | null
}

type Props = {
  open: boolean
  onClose: () => void
  onSaved?: () => void
  /** Lock create flow to a custody employee (petty-cash detail quick action) */
  custodyEmployee?: { id: number; name?: string }
  /** When set, sheet works in edit mode */
  initial?: ExpenseEditInitial | null
}

type VehicleOption = {
  id: number
  brand: string
  model: string
  plate: string
  primary_photo_url?: string | null
}
type WorkOrderOption = { id: number; workshop?: string | null; status: string; opened_on?: string | null }
type EmployeeOption = { id: number; name: string }

const today = () => todayCivilIso()
const emptyForm = () => ({
  title: '',
  category: 'تشغيل',
  scope: 'general' as 'general' | 'vehicle',
  amount: '',
  spent_on: today(),
  payment_method: 'cash',
  notes: '',
  vehicle_id: '',
  work_order_id: '',
  employee_id: '',
  from_petty_cash: false,
})

function spentOnValue(raw: string | undefined): string {
  if (!raw) return today()
  return civilDateOnly(raw) || today()
}

export function ExpenseSheet({ open, onClose, onSaved, custodyEmployee, initial }: Props) {
  const toast = useToast()
  const { user, can } = useAuth()
  const canManagePetty = can('petty_cash.manage')
  const ownEmployeeId = user?.employee_id ?? null
  const editing = Boolean(initial?.id)
  const [saving, setSaving] = useState(false)
  const [askPettyCashSource, setAskPettyCashSource] = useState<boolean>(
    user?.operational_flags?.expense_ask_petty_cash_source ?? true,
  )
  const [form, setForm] = useState(emptyForm)
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [vehicles, setVehicles] = useState<VehicleOption[]>([])
  const [workOrders, setWorkOrders] = useState<WorkOrderOption[]>([])
  const [employees, setEmployees] = useState<EmployeeOption[]>([])
  const [vehicleSearching, setVehicleSearching] = useState(false)

  async function searchVehicles(q: string) {
    setVehicleSearching(true)
    try {
      const params = new URLSearchParams({ per_page: '30' })
      if (q) params.set('search', q)
      const r = await api<{ data: VehicleOption[] }>(`/vehicles?${params}`)
      setVehicles(r.data)
    } finally {
      setVehicleSearching(false)
    }
  }

  useEffect(() => {
    if (!open) return

    const defaultAsk = user?.operational_flags?.expense_ask_petty_cash_source ?? true
    setAskPettyCashSource(defaultAsk)

    const resolveEmployeeId = (existingEmp?: number | null) => {
      if (canManagePetty) {
        if (existingEmp) return String(existingEmp)
        if (custodyEmployee?.id) return String(custodyEmployee.id)
        return ownEmployeeId ? String(ownEmployeeId) : ''
      }
      return ownEmployeeId ? String(ownEmployeeId) : ''
    }

    if (initial) {
      const hasVehicle = Boolean(initial.vehicle_id)
      const fromPetty = defaultAsk ? Boolean(initial.from_petty_cash) : true
      setForm({
        title: initial.title || '',
        category: initial.category || 'تشغيل',
        scope: hasVehicle || initial.scope === 'vehicle' ? 'vehicle' : 'general',
        amount: String(initial.amount ?? ''),
        spent_on: spentOnValue(initial.spent_on),
        payment_method: fromPetty ? 'cash' : (initial.payment_method || 'cash'),
        notes: initial.notes || '',
        vehicle_id: initial.vehicle_id ? String(initial.vehicle_id) : '',
        work_order_id: initial.work_order_id ? String(initial.work_order_id) : '',
        employee_id: fromPetty ? resolveEmployeeId(initial.employee_id) : (initial.employee_id ? String(initial.employee_id) : ''),
        from_petty_cash: fromPetty,
      })
    } else {
      const preferCustody = !defaultAsk || Boolean(custodyEmployee?.id)
      setForm({
        ...emptyForm(),
        scope: 'general',
        vehicle_id: '',
        from_petty_cash: preferCustody,
        employee_id: resolveEmployeeId(custodyEmployee?.id ?? null),
      })
    }

    setErrors({})

    // Fetch live operational setting so toggling in Settings takes effect immediately.
    void api<{ data?: { operational?: { expense_ask_petty_cash_source?: boolean } } }>('/settings/tenant')
      .then((res) => {
        const liveAsk = res.data?.operational?.expense_ask_petty_cash_source
        if (typeof liveAsk === 'boolean') {
          setAskPettyCashSource(liveAsk)
          if (!liveAsk) {
            setForm((prev) => ({
              ...prev,
              from_petty_cash: true,
              employee_id: prev.employee_id || resolveEmployeeId(initial?.employee_id ?? custodyEmployee?.id ?? null),
            }))
          }
        }
      })
      .catch(() => { /* fallback to AuthContext operational_flags */ })

    void api<{ data: VehicleOption[] }>('/vehicles?per_page=30')
      .then((r) => setVehicles(r.data))
      .catch(() => setVehicles([]))
    if (canManagePetty) {
      void api<{ data: EmployeeOption[] }>('/employees/lookup')
        .then((r) => setEmployees(r.data || []))
        .catch(() => setEmployees([]))
    } else {
      setEmployees([])
    }
  }, [open, custodyEmployee?.id, initial, canManagePetty, ownEmployeeId, user?.operational_flags?.expense_ask_petty_cash_source])

  useEffect(() => {
    if (!open || form.category !== 'صيانة' || form.scope !== 'vehicle' || !form.vehicle_id) {
      setWorkOrders([])
      return
    }
    void api<{ data: WorkOrderOption[] }>(`/work-orders?vehicle_id=${form.vehicle_id}&per_page=50`)
      .then((r) => setWorkOrders(r.data || []))
      .catch(() => setWorkOrders([]))
  }, [open, form.category, form.scope, form.vehicle_id])

  const effectiveFromPetty = !askPettyCashSource ? true : form.from_petty_cash

  async function save() {
    setErrors({})

    const parsedAmount = Math.trunc(Number(String(form.amount).replace(/,/g, '').trim()))
    if (!Number.isFinite(parsedAmount) || parsedAmount < 1) {
      setErrors({ amount: 'أدخل مبلغاً صحيحاً أكبر من صفر.' })
      return
    }
    if (form.scope === 'vehicle' && !form.vehicle_id) {
      setErrors({ vehicle_id: 'اختر العربية.' })
      return
    }

    setSaving(true)
    try {
      const linkedVehicle = form.scope === 'vehicle' && form.vehicle_id ? Number(form.vehicle_id) : null
      const resolvedEmpId = effectiveFromPetty
        ? (canManagePetty ? (form.employee_id ? Number(form.employee_id) : (ownEmployeeId || undefined)) : (ownEmployeeId || undefined))
        : undefined

      const payload = {
        title: form.title,
        scope: form.scope,
        category: form.category,
        amount: parsedAmount,
        spent_on: form.spent_on,
        payment_method: effectiveFromPetty ? 'petty_cash' : form.payment_method,
        notes: form.notes || undefined,
        vehicle_id: linkedVehicle,
        work_order_id: form.scope === 'vehicle' && form.category === 'صيانة' && form.work_order_id
          ? Number(form.work_order_id)
          : undefined,
        from_petty_cash: effectiveFromPetty,
        employee_id: resolvedEmpId,
      }
      if (editing && initial) {
        await api(`/expenses/${initial.id}`, { method: 'PUT', json: payload })
        toast.success('تم تحديث المصروف.')
      } else {
        await api('/expenses', { method: 'POST', json: payload })
        toast.success('تم تسجيل المصروف.')
      }
      onClose()
      onSaved?.()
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

  return (
    <Sheet
      open={open}
      title={editing ? 'تعديل المصروف' : 'تسجيل مصروف'}
      onClose={onClose}
      footer={
        <>
          <Button loading={saving} onClick={() => void save()}>
            {editing ? 'حفظ التعديلات' : 'حفظ المصروف'}
          </Button>
          <Button variant="secondary" onClick={onClose}>إلغاء</Button>
        </>
      }
    >
      <div className="rpm-form-grid">
        <TextField label="العنوان" required value={form.title} error={errors.title} onChange={(e) => setForm({ ...form, title: e.target.value })} />
        <MoneyField label="المبلغ" required value={form.amount} error={errors.amount} onChange={(e) => setForm({ ...form, amount: e.target.value })} />
        <SelectField
          label="نوع المصروف (عام / فرعي)"
          required
          value={form.scope}
          error={errors.scope}
          onChange={(e) => {
            const scope = e.target.value as 'general' | 'vehicle'
            setForm({
              ...form,
              scope,
              vehicle_id: scope === 'general' ? '' : form.vehicle_id,
              work_order_id: '',
              category: scope === 'general' && form.category === 'صيانة' ? 'تشغيل' : form.category,
            })
          }}
          options={[
            { value: 'general', label: 'عام' },
            { value: 'vehicle', label: 'عربيات (فرعي)' },
          ]}
          hint="اختر «عام» للمصروفات العامة أو «عربيات» لاختيار عربية محددة من القائمة"
        />
        {form.scope === 'vehicle' ? (
          <SelectField
            label="العربية"
            required
            value={form.vehicle_id}
            error={errors.vehicle_id}
            options={[
              { value: '', label: 'اختر عربية…' },
              ...vehicles.map((v) => vehicleSelectOption(v)),
            ]}
            onRemoteSearch={searchVehicles}
            remoteSearching={vehicleSearching}
            searchPlaceholder="ابحث باللوحة أو الموديل…"
            onChange={(e) => setForm({ ...form, vehicle_id: e.target.value, work_order_id: '' })}
          />
        ) : null}
        <SelectField
          label="التصنيف"
          value={form.category}
          onChange={(e) => setForm({ ...form, category: e.target.value, work_order_id: '' })}
          options={[
            { value: 'تشغيل', label: 'تشغيل' },
            ...(form.scope === 'vehicle' ? [{ value: 'صيانة', label: 'صيانة' }] : []),
            { value: 'فرع', label: 'فرع / موقع' },
            { value: 'أخرى', label: 'أخرى' },
          ]}
        />
        <DateField label="تاريخ الصرف" required value={form.spent_on} error={errors.spent_on} onChange={(e) => setForm({ ...form, spent_on: e.target.value })} />
        {form.scope === 'vehicle' && form.category === 'صيانة' ? (
          <SelectField
            label="أمر الصيانة المرتبط"
            value={form.work_order_id}
            error={errors.work_order_id}
            hint="يربط المصروف بسجل صيانة العربية محاسبياً"
            options={[
              { value: '', label: '— بدون أمر صيانة —' },
              ...workOrders.map((w) => ({
                value: String(w.id),
                label: `#${w.id} · ${w.status}${w.opened_on ? ` · ${formatDate(w.opened_on)}` : ''}${w.workshop ? ` · ${w.workshop}` : ''}`,
              })),
            ]}
            onChange={(e) => setForm({ ...form, work_order_id: e.target.value })}
          />
        ) : null}

        {askPettyCashSource ? (
          <SwitchField
            label="الصرف من عهدة موظف"
            checked={form.from_petty_cash}
            onChange={(from_petty_cash) => {
              if (from_petty_cash && !canManagePetty && !ownEmployeeId) {
                toast.error('حسابك غير مرتبط بموظف — إدارة العهدة فقط تخصم عهدة الغير.')
                return
              }
              setForm({
                ...form,
                from_petty_cash,
                employee_id: from_petty_cash
                  ? (canManagePetty
                    ? (form.employee_id || (custodyEmployee?.id ? String(custodyEmployee.id) : (ownEmployeeId ? String(ownEmployeeId) : '')))
                    : String(ownEmployeeId))
                  : form.employee_id,
              })
            }}
          />
        ) : null}

        {effectiveFromPetty ? (
          canManagePetty ? (
            <SelectField
              label="موظف العهدة (من دفع)"
              required
              value={form.employee_id}
              error={errors.employee_id}
              hint={askPettyCashSource
                ? 'الإدارة فقط تختار عهدة موظف آخر'
                : 'يُسجَّل كل مصروف تلقائياً على عهدة الموظف المختار (سؤال مصدر الصرف مغلق من الإعدادات)'}
              options={[
                { value: '', label: 'اختر الموظف…' },
                ...employees.map((e) => ({ value: String(e.id), label: e.name })),
              ]}
              onChange={(e) => setForm({ ...form, employee_id: e.target.value })}
            />
          ) : (
            <TextField
              label="موظف العهدة (من دفع)"
              value={custodyEmployee?.name || user?.display_name || user?.name || (ownEmployeeId ? `موظف #${ownEmployeeId}` : 'غير مرتبط بموظف')}
              disabled
              onChange={() => undefined}
              hint={askPettyCashSource
                ? 'يُخصم من عهدتك فقط — لا يمكن اختيار موظف آخر'
                : 'يُسجَّل تلقائياً على عهدتك (سؤال مصدر الصرف مغلق من الإعدادات)'}
              error={errors.employee_id}
            />
          )
        ) : (
          <SelectField
            label="طريقة الدفع"
            value={form.payment_method}
            onChange={(e) => setForm({ ...form, payment_method: e.target.value })}
            options={[{ value: 'cash', label: 'نقدي' }, { value: 'transfer', label: 'تحويل' }, { value: 'card', label: 'بطاقة' }]}
          />
        )}
        {editing && initial?.recorded_by_name ? (
          <TextField label="سجّله" value={initial.recorded_by_name} disabled onChange={() => undefined} />
        ) : null}
        <TextAreaField label="ملاحظات" value={form.notes} onChange={(e) => setForm({ ...form, notes: e.target.value })} />
      </div>
    </Sheet>
  )
}
