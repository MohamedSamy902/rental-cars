import { useEffect, useMemo, useState } from 'react'
import { useLocation, useNavigate } from 'react-router-dom'
import { detailNavState } from '@/shared/lib/detailNav'
import { pinScrollForNavigation, readScrollY, routeScrollKey } from '@/shared/lib/scrollMemory'
import { api, type ApiError } from '@/shared/api/client'
import { formatMoney } from '@/shared/lib/format'
import { DEFAULT_NATIONALITY } from '@/shared/lib/nationalities'
import { NationalityField } from '@/shared/forms/NationalityField'
import { useQueryTab } from '@/shared/lib/useQueryTab'
import { useSharedAttentionSignals } from '@/shared/lib/useAttentionSignals'
import { useAuth } from '@/shared/auth/AuthContext'
import {
  PageHeader, FilterBar, Button, Sheet, Fab, DataTable, TextField, TextAreaField, SwitchField,
  StatusPill, useToast, EmptyState, IconEye, MediaUpload, PhoneActions, type DataColumn,
} from '@/shared/ui'
import './pages.css'

type Balance = {
  accrued_total: number
  earned_total?: number
  paid_total: number
  overdue?: number
  remaining: number
  month: string
  month_accrued: number
  month_paid: number
  vehicles_monthly_total: number
}

type Owner = {
  id: number
  full_name: string
  phone?: string | null
  phone_alt?: string | null
  nationality?: string | null
  national_id?: string | null
  id_front_path?: string | null
  id_back_path?: string | null
  notes?: string | null
  is_active: boolean
  vehicles_count?: number
  balance?: Balance | null
}

const emptyForm = {
  full_name: '', phone: '', phone_alt: '', nationality: DEFAULT_NATIONALITY, national_id: '',
  id_front_path: '', id_back_path: '', notes: '', is_active: true,
}

const OwnersPageTabs = ['all', 'overdue'] as const
const LIST_PER_PAGE = 50

type PageMeta = { current_page: number; last_page: number; total: number }

function ownerOverdue(o: Owner): number {
  return Number(o.balance?.overdue ?? o.balance?.remaining ?? 0)
}

export function OwnersPage() {
  const toast = useToast()
  const navigate = useNavigate()
  const location = useLocation()
  const { can, isIntegrator } = useAuth()
  const canView = can('owners.view')
  const canCreate = can('owners.create')
  const canDelete = can('owners.delete') || isIntegrator
  const openOwner = (id: number, suffix = '') => {
    pinScrollForNavigation(routeScrollKey(location.pathname, location.search), readScrollY())
    navigate(`/owners/${id}${suffix}`, { state: detailNavState(location.pathname, location.search) })
  }
  const [rows, setRows] = useState<Owner[]>([])
  const [page, setPage] = useState(1)
  const [meta, setMeta] = useState<PageMeta>({ current_page: 1, last_page: 1, total: 0 })
  const [search, setSearch] = useState('')
  const [loading, setLoading] = useState(true)
  const [open, setOpen] = useState(false)
  const [saving, setSaving] = useState(false)
  const [form, setForm] = useState(emptyForm)
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({})
  const [chip, setChip] = useQueryTab({ allowed: OwnersPageTabs, defaultValue: 'all' })
  const { counts: attention } = useSharedAttentionSignals()

  async function onDeleteOwner(o: Owner) {
    const overdue = ownerOverdue(o)
    const vehiclesCount = o.vehicles_count ?? 0
    const ok = window.confirm(
      vehiclesCount > 0 || overdue > 0
        ? `حذف المالك «${o.full_name}»؟\nلازم تتقفل المستحقات وتتحذف العربيات أولاً.`
        : `حذف المالك «${o.full_name}»؟`,
    )
    if (!ok) return
    try {
      const res = await api<{ message?: string }>(`/owners/${o.id}`, { method: 'DELETE' })
      toast.success(res.message || 'تم حذف المالك.')
      await load(page)
    } catch (e) {
      toast.error((e as ApiError).message || 'تعذّر حذف المالك.')
    }
  }

  const chips = useMemo(
    () => [
      { id: 'all', label: 'الكل' },
      {
        id: 'overdue',
        label: 'متأخر',
        attention: attention.owners_unpaid > 0 ? ('warning' as const) : null,
        attentionLabel: `${attention.owners_unpaid} مالك له فلوس متأخرة`,
      },
    ],
    [attention.owners_unpaid],
  )

  const visible = useMemo(
    () => (chip === 'overdue' ? rows.filter((o) => ownerOverdue(o) > 0) : rows),
    [rows, chip],
  )

  async function load(nextPage = page) {
    setLoading(true)
    try {
      const qs = new URLSearchParams()
      qs.set('page', String(nextPage))
      qs.set('per_page', String(LIST_PER_PAGE))
      if (search.trim()) qs.set('search', search.trim())
      const res = await api<{ data: Owner[]; meta?: PageMeta }>(`/owners?${qs}`)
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
    const t = window.setTimeout(() => void load(page), 250)
    return () => window.clearTimeout(t)
  }, [canView, search, page])

  function mapApiErrors(e: unknown) {
    const apiErr = e as ApiError
    const next: Record<string, string> = {}
    if (apiErr.errors) {
      for (const [k, v] of Object.entries(apiErr.errors)) next[k] = v[0]
    }
    setFieldErrors(next)
    toast.error(apiErr.message)
  }

  async function onSave() {
    setFieldErrors({})
    const local: Record<string, string> = {}
    if (!form.full_name.trim()) local.full_name = 'اسم المالك مطلوب'
    if (!form.phone.trim()) local.phone = 'رقم الموبايل مطلوب'
    if (!form.nationality.trim()) local.nationality = 'الجنسية مطلوبة'
    if (!form.national_id.trim()) local.national_id = 'الرقم القومي / رقم الهوية مطلوب'
    if (!form.id_front_path.trim()) local.id_front_path = 'صورة البطاقة (وش) مطلوبة'
    if (!form.id_back_path.trim()) local.id_back_path = 'صورة البطاقة (ضهر) مطلوبة'
    if (Object.keys(local).length) {
      setFieldErrors(local)
      toast.error('أكمل بيانات المالك المطلوبة')
      return
    }
    setSaving(true)
    try {
      await api('/owners', { method: 'POST', json: form })
      toast.success('تم تسجيل المالك.')
      setOpen(false)
      setForm(emptyForm)
      if (canView) await load()
    } catch (e) {
      mapApiErrors(e)
    } finally {
      setSaving(false)
    }
  }

  const formFields = (
    <div className="rpm-form-grid">
      <TextField label="اسم المالك" required error={fieldErrors.full_name} value={form.full_name} onChange={(e) => setForm({ ...form, full_name: e.target.value })} />
      <TextField label="الهاتف" required error={fieldErrors.phone} value={form.phone} onChange={(e) => setForm({ ...form, phone: e.target.value })} />
      <TextField label="هاتف بديل" value={form.phone_alt} onChange={(e) => setForm({ ...form, phone_alt: e.target.value })} />
      <NationalityField
        error={fieldErrors.nationality}
        value={form.nationality}
        onChange={(nationality) => setForm({ ...form, nationality })}
      />
      <TextField label="الرقم القومي / رقم الهوية" required error={fieldErrors.national_id} value={form.national_id} onChange={(e) => setForm({ ...form, national_id: e.target.value })} />
      <MediaUpload
        label="بطاقة الهوية — الوجه (وش)"
        required
        error={fieldErrors.id_front_path}
        value={form.id_front_path || null}
        collection="owner_ids"
        purpose="national_id"
        accept="both"
        onChange={(path) => setForm({ ...form, id_front_path: path || '' })}
      />
      <MediaUpload
        label="بطاقة الهوية — الظهر (ضهر)"
        required
        error={fieldErrors.id_back_path}
        value={form.id_back_path || null}
        collection="owner_ids"
        purpose="national_id"
        accept="both"
        onChange={(path) => setForm({ ...form, id_back_path: path || '' })}
      />
      <TextAreaField label="ملاحظات" value={form.notes} onChange={(e) => setForm({ ...form, notes: e.target.value })} />
      <SwitchField label="نشط" checked={form.is_active} onChange={(v) => setForm({ ...form, is_active: v })} />
    </div>
  )

  const ownerColumns: DataColumn<Owner>[] = [
    {
      id: 'name',
      header: 'المالك',
      cell: (o) => <strong className="rpm-table__primary">{o.full_name}</strong>,
      sortValue: (o) => o.full_name,
      mobile: 'title',
    },
    {
      id: 'phone',
      header: 'الهاتف',
      cell: (o) => <PhoneActions phone={o.phone} name={o.full_name} compact />,
      sortValue: (o) => o.phone,
      mobile: 'subtitle',
    },
    { id: 'vehicles', header: 'العربيات', cell: (o) => o.vehicles_count ?? 0, sortValue: (o) => o.vehicles_count ?? 0 },
    {
      id: 'monthly',
      header: 'المبلغ الشهري',
      cell: (o) => formatMoney(o.balance?.vehicles_monthly_total || 0),
      sortValue: (o) => Number(o.balance?.vehicles_monthly_total || 0),
    },
    {
      id: 'overdue',
      header: 'متأخر',
      cell: (o) => {
        const v = ownerOverdue(o)
        return v > 0 ? <strong className="tabular-nums" style={{ color: 'var(--danger, #dc2626)' }}>{formatMoney(v)}</strong> : formatMoney(0)
      },
      sortValue: (o) => ownerOverdue(o),
    },
    {
      id: 'status',
      header: 'الحالة',
      cell: (o) => <StatusPill status={o.is_active ? 'active' : 'cancelled'} tone={o.is_active ? 'success' : 'muted'} label={o.is_active ? 'نشط' : 'موقوف'} />,
      sortValue: (o) => (o.is_active ? 1 : 0),
      mobile: 'badge',
    },
  ]

  if (!canView && canCreate) {
    return (
      <div className="rpm-stack">
        <PageHeader
          title="ملاك العربيات"
          subtitle="صلاحية إضافة مالك بدون عرض القائمة"
          action={<Button onClick={() => { setForm(emptyForm); setFieldErrors({}); setOpen(true) }}>إضافة مالك</Button>}
          mobileFab
        />
        <Fab label="إضافة مالك" onClick={() => { setForm(emptyForm); setFieldErrors({}); setOpen(true) }} />
        <EmptyState
          title="إضافة مالك فقط"
          description="يمكنك تسجيل مالك جديد من هنا دون صلاحية عرض بيانات الملاك."
          action={<Button onClick={() => { setForm(emptyForm); setFieldErrors({}); setOpen(true) }}>إضافة مالك</Button>}
        />
        <Sheet open={open} title="إضافة مالك" onClose={() => setOpen(false)} footer={<><Button loading={saving} onClick={() => void onSave()}>حفظ</Button><Button variant="secondary" onClick={() => setOpen(false)}>إلغاء</Button></>}>
          {formFields}
        </Sheet>
      </div>
    )
  }

  return (
    <div className="rpm-stack">
      <PageHeader
        title="ملاك العربيات"
        subtitle="مستحقات عقد الإدارة فقط · بلا عقود تأجير ولا حسابات · المتأخر = شهور مكتملة − صرف"
        action={canCreate ? <Button onClick={() => { setForm(emptyForm); setFieldErrors({}); setOpen(true) }}>إضافة مالك</Button> : null}
        mobileFab={canCreate}
      />
      {canCreate ? <Fab label="إضافة مالك" onClick={() => { setForm(emptyForm); setFieldErrors({}); setOpen(true) }} /> : null}
      <FilterBar
        search={search}
        onSearchChange={(v) => { setSearch(v); setPage(1) }}
        placeholder="بحث بالاسم أو الهاتف…"
        chips={chips}
        activeChip={chip}
        onChipChange={(id) => { setChip(id); setPage(1) }}
      />
      <DataTable
        label="الملاك"
        rows={visible}
        columns={ownerColumns}
        rowKey={(o) => o.id}
        rowLabel={(o) => o.full_name}
        loading={loading}
        onRowClick={(o) => openOwner(o.id)}
          rowActions={(o) => [
          { id: 'view', label: 'عرض الملف', icon: <IconEye size={16} />, onSelect: () => openOwner(o.id) },
          { id: 'edit', label: 'تعديل', onSelect: () => openOwner(o.id, '?edit=1') },
          ...(canDelete
            ? [{ id: 'delete', label: 'حذف', tone: 'danger' as const, onSelect: () => void onDeleteOwner(o) }]
            : []),
        ]}
        emptyTitle="لا ملاك بعد"
        emptyDescription="أضف مالكاً ثم اربطه من شاشة العربيات مع المبلغ الشهري"
        serverPagination={chip === 'all' ? {
          page: meta.current_page,
          lastPage: meta.last_page,
          total: meta.total,
          perPage: LIST_PER_PAGE,
          onPageChange: setPage,
        } : undefined}
      />

      <Sheet open={open} title="إضافة مالك" onClose={() => setOpen(false)} footer={<><Button loading={saving} onClick={() => void onSave()}>حفظ</Button><Button variant="secondary" onClick={() => setOpen(false)}>إلغاء</Button></>}>
        {formFields}
      </Sheet>
    </div>
  )
}
