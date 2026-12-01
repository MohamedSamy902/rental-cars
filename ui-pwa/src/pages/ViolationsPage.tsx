import { useEffect, useMemo, useState } from 'react'
import { api, type ApiError } from '@/shared/api/client'
import { useAuth } from '@/shared/auth/AuthContext'
import { civilDateOnly, todayCivilIso } from '@/shared/lib/dates'
import { formatDate, formatMoney, toApiDateTime } from '@/shared/lib/format'
import { useQueryTab } from '@/shared/lib/useQueryTab'
import { openWhatsAppText } from '@/shared/lib/whatsappShare'
import {
  PageHeader, FilterBar, Button, Sheet, Fab, SelectField, MoneyField, DateField, StatusPill, useToast, DataTable, EmptyState, IconCheck, IconEdit,
  MultiImageUpload, type MultiImageItem, type DataColumn,
} from '@/shared/ui'
import './pages.css'

type Violation = {
  id: number
  amount: number
  occurred_at: string
  status: string
  photo_path?: string | null
  photo_paths?: string[] | null
  vehicle_id?: number
  contract_id?: number | null
  customer_id?: number | null
  created_by?: number | null
  created_by_name?: string | null
  creator?: { id: number; name: string } | null
  vehicle?: { id?: number; brand: string; model: string; plate: string }
  customer?: { id?: number; full_name: string; phone?: string | null }
  contract?: { id: number; code?: string; number?: string } | null
}

type ContractOption = {
  id: number
  number?: string
  code?: string
  status: string
  starts_at: string
  planned_ends_at: string
  customer?: { id: number; full_name: string }
  vehicle?: { id: number; brand: string; model: string; plate: string }
  vehicle_id?: number
}

function todayDateOnly(): string {
  return todayCivilIso()
}

function contractOption(c: ContractOption): { value: string; label: string; description?: string } {
  const raw = (c.number || c.code || '').trim()
  const no = raw || `CNT-${String(c.id).padStart(5, '0')}`
  const customer = c.customer?.full_name || 'عميل'
  const day = formatDate(c.starts_at)
  const car = c.vehicle
    ? `${c.vehicle.brand} ${c.vehicle.model} · ${c.vehicle.plate}`.trim()
    : ''
  return {
    value: String(c.id),
    label: `${no} · ${customer}`,
    description: car ? `${day} · ${car}` : day,
  }
}

function isDemoContract(c: ContractOption): boolean {
  const raw = (c.number || c.code || '').trim().toUpperCase()
  return raw.startsWith('DEMO-')
}

const statusLabel: Record<string, string> = {
  new: 'جديدة', assigned: 'مسندة', confirmed: 'تم السداد', paid: 'مدفوعة للجهة',
}

function mediaIdFromPath(path: string): number {
  const m = path.match(/\/media\/(\d+)(?:\/file)?/)
  if (m) return Number(m[1])
  if (/^\d+$/.test(path.trim())) return Number(path.trim())
  return 0
}

function itemsFromPaths(paths: string[]): MultiImageItem[] {
  return paths
    .map((p) => p.trim())
    .filter(Boolean)
    .map((path, index) => {
      const id = mediaIdFromPath(path) || index + 1
      return { id, path: path.includes('/media/') ? path : `/media/${id}/file` }
    })
}

const emptyForm = () => ({
  contract_id: '',
  occurred_at: todayDateOnly(),
  amount: '',
  photos: [] as MultiImageItem[],
  status: 'new',
})

const ViolationsPageTabs = ['all', 'open', 'done'] as const

export function ViolationsPage() {
  const toast = useToast()
  const { can } = useAuth()
  const canView = can('violations.view')
  const canCreate = can('violations.create')
  const [rows, setRows] = useState<Violation[]>([])
  const [contracts, setContracts] = useState<ContractOption[]>([])
  const [loading, setLoading] = useState(true)
  const [open, setOpen] = useState(false)
  const [editing, setEditing] = useState<Violation | null>(null)
  const [search, setSearch] = useState('')
  const [chip, setChip] = useQueryTab({ allowed: ViolationsPageTabs, defaultValue: 'all' })
  const [form, setForm] = useState(emptyForm)
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({})
  const [saving, setSaving] = useState(false)

  const openCount = useMemo(
    () => rows.filter((r) => !['paid', 'confirmed'].includes(r.status)).length,
    [rows],
  )
  const chips = useMemo(
    () => [
      { id: 'all', label: 'الكل' },
      {
        id: 'open',
        label: 'مفتوحة',
        attention: openCount > 0 ? ('warning' as const) : null,
        attentionLabel: `${openCount} مخالفة مفتوحة`,
      },
      { id: 'done', label: 'مغلقة' },
    ],
    [openCount],
  )
  const filtered = useMemo(() => {
    const q = search.trim()
    return rows.filter((r) => {
      if (chip === 'open' && ['paid', 'confirmed'].includes(r.status)) return false
      if (chip === 'done' && !['paid', 'confirmed'].includes(r.status)) return false
      if (!q) return true
      const hay = `${r.vehicle?.plate ?? ''} ${r.vehicle?.brand ?? ''} ${r.customer?.full_name ?? ''} ${r.contract?.number ?? ''} ${r.contract?.code ?? ''} ${r.created_by_name ?? ''} ${r.creator?.name ?? ''}`
      return hay.includes(q)
    })
  }, [rows, chip, search])

  const columns: DataColumn<Violation>[] = [
    {
      id: 'vehicle',
      header: 'العربية',
      cell: (r) => (
        <>
          <strong className="rpm-table__primary">{r.vehicle?.brand} {r.vehicle?.model}</strong>
          <span className="rpm-table__sub">{r.vehicle?.plate}</span>
        </>
      ),
      sortValue: (r) => `${r.vehicle?.brand ?? ''} ${r.vehicle?.model ?? ''}`,
      mobile: 'title',
    },
    {
      id: 'contract',
      header: 'الحجز',
      cell: (r) => r.contract?.number || r.contract?.code || '—',
      sortValue: (r) => r.contract?.number || r.contract?.code,
    },
    { id: 'customer', header: 'العميل', cell: (r) => r.customer?.full_name || 'بلا ربط بعد', sortValue: (r) => r.customer?.full_name, mobile: 'subtitle' },
    { id: 'date', header: 'تاريخ المخالفة', cell: (r) => formatDate(r.occurred_at), sortValue: (r) => r.occurred_at },
    { id: 'amount', header: 'المبلغ', cell: (r) => formatMoney(r.amount), sortValue: (r) => Number(r.amount) },
    {
      id: 'uploader',
      header: 'رفعها',
      cell: (r) => r.created_by_name || r.creator?.name || '—',
      sortValue: (r) => r.created_by_name || r.creator?.name,
    },
    {
      id: 'status',
      header: 'الحالة',
      cell: (r) => <StatusPill status={r.status === 'confirmed' ? 'completed' : 'pending'} label={statusLabel[r.status] || r.status} />,
      sortValue: (r) => r.status,
      mobile: 'badge',
    },
  ]

  async function load() {
    setLoading(true)
    try {
      const res = await api<{ data: Violation[] }>('/violations')
      setRows(res.data)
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
    void load()
  }, [canView])

  async function ensureLookups() {
    const statuses = ['active', 'approved', 'completed']
    const batches = await Promise.all(
      statuses.map((status) =>
        api<{ data: ContractOption[] }>(`/contracts?view=options&per_page=100&status=${status}`)
          .catch(() => api<{ data: ContractOption[] }>(`/bookings?view=options&per_page=100&status=${status}`))
          .catch(() => ({ data: [] as ContractOption[] })),
      ),
    )
    const byId = new Map<number, ContractOption>()
    for (const batch of batches) {
      for (const row of batch.data) {
        if (isDemoContract(row) || row.status === 'cancelled') continue
        byId.set(row.id, row)
      }
    }
    setContracts([...byId.values()].sort((a, b) => b.id - a.id))
  }

  function photosFromRow(row: Violation): MultiImageItem[] {
    const list = (row.photo_paths && row.photo_paths.length > 0)
      ? row.photo_paths
      : (row.photo_path ? [row.photo_path] : [])
    return itemsFromPaths(list).slice(0, 12)
  }

  async function openCreate() {
    setEditing(null)
    setForm(emptyForm())
    setFieldErrors({})
    setOpen(true)
    await ensureLookups()
  }

  async function openEdit(row: Violation) {
    setEditing(row)
    setForm({
      contract_id: row.contract_id || row.contract?.id ? String(row.contract_id || row.contract?.id) : '',
      occurred_at: civilDateOnly(row.occurred_at || '') || todayDateOnly(),
      amount: String(row.amount ?? ''),
      photos: photosFromRow(row),
      status: row.status || 'new',
    })
    setFieldErrors({})
    setOpen(true)
    await ensureLookups()
  }

  async function onSave() {
    setFieldErrors({})
    setSaving(true)
    try {
      const selected = contracts.find((c) => String(c.id) === form.contract_id)
      const vehicleId = selected?.vehicle?.id ?? selected?.vehicle_id
      const photo_paths = form.photos.map((p) => p.path.trim()).filter(Boolean)
      const payload = {
        contract_id: form.contract_id ? Number(form.contract_id) : null,
        vehicle_id: vehicleId ? Number(vehicleId) : undefined,
        occurred_at: toApiDateTime(form.occurred_at) || form.occurred_at,
        amount: Number(form.amount),
        photo_path: photo_paths[0] || undefined,
        photo_paths,
        ...(editing ? { status: form.status } : {}),
      }
      if (editing) {
        await api(`/violations/${editing.id}`, { method: 'PUT', json: payload })
        toast.success('تم تحديث المخالفة.')
      } else {
        await api('/violations', { method: 'POST', json: payload })
        toast.success('تم تسجيل المخالفة للمتابعة.')
      }
      setOpen(false)
      setEditing(null)
      if (canView) await load()
    } catch (e) {
      const apiErr = e as ApiError
      const next: Record<string, string> = {}
      if (apiErr.errors) {
        for (const [k, v] of Object.entries(apiErr.errors)) next[k] = v[0]
      }
      setFieldErrors(next)
      toast.error(apiErr.message)
    } finally {
      setSaving(false)
    }
  }

  async function confirm(id: number) {
    try {
      await api(`/violations/${id}/confirm`, { method: 'POST', json: { collection_note: 'تم التأكيد' } })
      toast.success('تم تأكيد السداد دون قيد.')
      await load()
    } catch (e) {
      toast.error((e as ApiError).message)
    }
  }

  async function shareViolationsWhatsApp(items: Violation[], mode: 'one' | 'customer') {
    if (items.length === 0) {
      toast.error('لا توجد مخالفات للمشاركة.')
      return
    }
    const withPhone = items.find((r) => r.customer?.phone?.trim())
      || rows.find((r) => customerKey(r) === customerKey(items[0]) && r.customer?.phone?.trim())
    const customer = withPhone?.customer
      || items.find((r) => r.customer?.full_name)?.customer
    const phone = customer?.phone || ''
    if (!phone.trim()) {
      toast.error('لا يوجد رقم واتساب للعميل على هذه المخالفة.')
      return
    }
    try {
      const res = await api<{
        data: { message_text: string; customer_phone?: string | null; share_url: string }
      }>('/violations/share', {
        method: 'POST',
        json: { violation_ids: items.map((r) => r.id) },
      })
      openWhatsAppText(res.data.message_text, phone || res.data.customer_phone)
      toast.success(
        mode === 'customer'
          ? `تم فتح واتساب بـ ${items.length} مخالفة مع رابط بيان يفتح بدون تسجيل دخول.`
          : 'تم فتح واتساب بالمخالفة مع رابط بيان يفتح بدون تسجيل دخول.',
      )
    } catch (e) {
      toast.error((e as ApiError).message)
    }
  }

  function customerKey(r: Violation): string {
    if (r.customer_id) return `id:${r.customer_id}`
    if (r.customer?.id) return `id:${r.customer.id}`
    if (r.customer?.phone) return `phone:${r.customer.phone}`
    return `name:${r.customer?.full_name || r.id}`
  }

  const selectedContract = contracts.find((c) => String(c.id) === form.contract_id)

  const createSheet = (
    <Sheet
      open={open}
      title={editing ? 'تعديل المخالفة' : 'مخالفة جديدة'}
      onClose={() => { setOpen(false); setEditing(null) }}
      footer={
        <>
          <Button loading={saving} onClick={() => void onSave()}>{editing ? 'حفظ التعديلات' : 'حفظ'}</Button>
          <Button variant="secondary" onClick={() => { setOpen(false); setEditing(null) }}>إلغاء</Button>
        </>
      }
    >
      <div className="rpm-form-grid">
        <SelectField
          label="الحجز"
          required
          error={fieldErrors.contract_id}
          hint="تُربط المخالفة بالحجز والعميل والعربية تلقائياً"
          options={[
            { value: '', label: 'اختر الحجز…' },
            ...contracts.map((c) => contractOption(c)),
          ]}
          value={form.contract_id}
          onChange={(e) => setForm({ ...form, contract_id: e.target.value })}
        />
        {selectedContract ? (
          <p className="muted" style={{ margin: 0 }}>
            {selectedContract.customer?.full_name || 'عميل'}
            {selectedContract.vehicle
              ? ` · ${selectedContract.vehicle.brand} ${selectedContract.vehicle.model} · ${selectedContract.vehicle.plate}`
              : ''}
          </p>
        ) : null}
        <DateField
          label="تاريخ المخالفة"
          required
          error={fieldErrors.occurred_at}
          value={form.occurred_at}
          onChange={(e) => setForm({ ...form, occurred_at: e.target.value })}
        />
        <MoneyField
          label="المبلغ"
          required
          error={fieldErrors.amount}
          value={form.amount}
          onChange={(e) => setForm({ ...form, amount: e.target.value })}
          hint="للمتابعة فقط — يظهر كمبلغ مطلوب عند استلام العربية"
        />
        <MultiImageUpload
          label="صور المخالفة"
          accept="both"
          collection="violations"
          purpose="ticket"
          max={12}
          showPrimaryBadge={false}
          error={fieldErrors.photo_path || fieldErrors.photo_paths || fieldErrors['photo_paths.0']}
          value={form.photos}
          onChange={(photos) => setForm((prev) => ({ ...prev, photos }))}
          hint="اضغط «اختيار عدة من المعرض» وحدّد أكثر من صورة دفعة واحدة (حتى 12) — مش استبدال صورة بصورة · HEIC مدعوم"
        />
        {editing ? (
          <SelectField
            label="الحالة"
            value={form.status}
            error={fieldErrors.status}
            options={[
              { value: 'new', label: statusLabel.new },
              { value: 'assigned', label: statusLabel.assigned },
              { value: 'confirmed', label: statusLabel.confirmed },
              { value: 'paid', label: statusLabel.paid },
            ]}
            onChange={(e) => setForm({ ...form, status: e.target.value })}
            hint="تم السداد = العميل سدّد للشركة · مدفوعة للجهة = سُدّدت للمخالفات/المرور"
          />
        ) : null}
        {editing?.created_by_name || editing?.creator?.name ? (
          <p className="muted" style={{ margin: 0 }}>رفعها: {editing.created_by_name || editing.creator?.name}</p>
        ) : null}
      </div>
    </Sheet>
  )

  if (!canView && canCreate) {
    return (
      <div className="rpm-stack">
        <PageHeader
          title="المخالفات"
          subtitle="صلاحية تسجيل مخالفة بدون عرض القائمة"
          action={<Button onClick={() => void openCreate()}>تسجيل مخالفة</Button>}
          mobileFab
        />
        <Fab label="تسجيل مخالفة" onClick={() => void openCreate()} />
        <EmptyState
          title="تسجيل مخالفة فقط"
          description="يمكنك تسجيل مخالفة جديدة من هنا دون صلاحية عرض قائمة المخالفات. لربط الحجز يلزم صلاحية عرض العقود."
          action={<Button onClick={() => void openCreate()}>تسجيل مخالفة</Button>}
        />
        {createSheet}
      </div>
    )
  }

  return (
    <div className="rpm-stack">
      <PageHeader
        title="المخالفات"
        subtitle="متابعة تشغيلية على الحجز والعقود"
        action={canCreate ? <Button onClick={() => void openCreate()}>تسجيل مخالفة</Button> : null}
        mobileFab={canCreate}
      />
      {canCreate ? <Fab label="تسجيل مخالفة" onClick={() => void openCreate()} /> : null}
      <FilterBar
        search={search}
        onSearchChange={setSearch}
        chips={chips}
        activeChip={chip}
        onChipChange={setChip}
        placeholder="بحث باللوحة أو العميل أو رقم الحجز أو من رفعها…"
      />
      <DataTable
        label="المخالفات"
        rows={filtered}
        columns={columns}
        rowKey={(r) => r.id}
        rowLabel={(r) => `مخالفة · ${r.vehicle?.plate ?? ''}`}
        loading={loading}
        defaultSort={{ id: 'date', dir: 'desc' }}
        rowActions={(r) => {
          const siblings = rows.filter((x) => customerKey(x) === customerKey(r))
          const hasPhone = Boolean(siblings.find((x) => x.customer?.phone)?.customer?.phone || r.customer?.phone)
          return [
            { id: 'edit', label: 'تعديل', icon: <IconEdit size={16} />, onSelect: () => void openEdit(r) },
            ...(hasPhone
              ? [
                  {
                    id: 'wa-one',
                    label: 'واتساب للعميل',
                    icon: <IconCheck size={16} />,
                    onSelect: () => void shareViolationsWhatsApp([r], 'one'),
                  },
                  ...(siblings.length > 1
                    ? [{
                        id: 'wa-all',
                        label: `واتساب كل مخالفات العميل (${siblings.length})`,
                        icon: <IconCheck size={16} />,
                        onSelect: () => void shareViolationsWhatsApp(siblings, 'customer'),
                      }]
                    : []),
                ]
              : []),
            ...(r.status !== 'confirmed'
              ? [{ id: 'confirm', label: 'تأكيد السداد', icon: <IconCheck size={16} />, onSelect: () => void confirm(r.id) }]
              : []),
          ]
        }}
        emptyTitle="لا توجد مخالفات"
        emptyDescription="المخالفات المسجّلة على الحجوزات تظهر هنا."
      />
      {createSheet}
    </div>
  )
}
