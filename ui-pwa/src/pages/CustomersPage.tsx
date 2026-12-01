import { useEffect, useMemo, useState } from 'react'
import { useLocation, useNavigate } from 'react-router-dom'
import { detailNavState } from '@/shared/lib/detailNav'
import { pinScrollForNavigation, readScrollY, routeScrollKey } from '@/shared/lib/scrollMemory'
import { api, type ApiError } from '@/shared/api/client'
import { formatDate, formatMonthYear } from '@/shared/lib/format'
import { DEFAULT_NATIONALITY } from '@/shared/lib/nationalities'
import { NationalityField } from '@/shared/forms/NationalityField'
import { useQueryTab } from '@/shared/lib/useQueryTab'
import { useLatestRequest } from '@/shared/lib/useLatestRequest'
import { useSharedAttentionSignals } from '@/shared/lib/useAttentionSignals'
import { useAuth } from '@/shared/auth/AuthContext'
import {
  PageHeader, FilterBar, Button, StatusPill, Sheet, Fab, DetailList, DataTable, TextField, TextAreaField,
  MediaUpload, useToast, SkeletonBlock, EmptyState, ErrorState, IconEye, IconEdit, IconClipboard, PhoneActions,
  type DataColumn, type MenuItem,
} from '@/shared/ui'
import './pages.css'

type PageMeta = { current_page: number; last_page: number; total: number }
const LIST_PER_PAGE = 50

type Customer = {
  id: number
  full_name: string
  phone: string
  phone_alt?: string | null
  email?: string | null
  license_number: string
  license_issued_from?: string | null
  license_expires_on: string
  birth_date?: string
  nationality?: string | null
  national_id?: string | null
  national_id_issued_from?: string | null
  national_id_issued_on?: string | null
  address?: string | null
  national_id_image_path?: string | null
  national_id_back_path?: string | null
  license_image_path?: string | null
  license_back_path?: string | null
  status: string
  notes?: string | null
  blacklist_reason?: string | null
}

const emptyForm = {
  full_name: '', phone: '', phone_alt: '', birth_date: '1990-01-01', license_number: '', license_issued_from: '',
  license_expires_on: '2030-01-01',
  nationality: DEFAULT_NATIONALITY, national_id: '', national_id_issued_from: '', national_id_issued_on: '',
  address: '', notes: '',
  national_id_image_path: '', national_id_back_path: '', license_image_path: '', license_back_path: '',
}

const CustomersPageTabs = ['all', 'active', 'blacklist'] as const

export function CustomersPage() {
  const toast = useToast()
  const { can } = useAuth()
  const canView = can('customers.view')
  const canCreate = can('customers.create')
  const navigate = useNavigate()
  const location = useLocation()
  const openCustomer = (id: number) => {
    pinScrollForNavigation(routeScrollKey(location.pathname, location.search), readScrollY())
    navigate(`/customers/${id}`, { state: detailNavState(location.pathname, location.search) })
  }
  const [rows, setRows] = useState<Customer[]>([])
  const [page, setPage] = useState(1)
  const [meta, setMeta] = useState<PageMeta>({ current_page: 1, last_page: 1, total: 0 })
  const [search, setSearch] = useState('')
  const [chip, setChip] = useQueryTab({ allowed: CustomersPageTabs, defaultValue: 'all' })
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const beginRequest = useLatestRequest()
  const [open, setOpen] = useState(false)
  const [saving, setSaving] = useState(false)
  const [detail, setDetail] = useState<Customer | null>(null)
  const [detailLoading] = useState(false)
  const [editing, setEditing] = useState(false)
  const [form, setForm] = useState(emptyForm)
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({})
  const [blacklistReason, setBlacklistReason] = useState('')
  const { counts: attention } = useSharedAttentionSignals()

  const chips = useMemo(
    () => [
      { id: 'all', label: 'الكل' },
      { id: 'active', label: 'نشط' },
      {
        id: 'blacklist',
        label: 'قائمة سوداء',
        attention: attention.blacklisted_customers > 0 ? ('warning' as const) : null,
        attentionLabel: `${attention.blacklisted_customers} عميل في القائمة السوداء`,
      },
    ],
    [attention.blacklisted_customers],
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
      if (chip === 'blacklist') qs.set('status', 'blacklist')
      if (chip === 'active') qs.set('status', 'active')
      const res = await api<{ data: Customer[]; meta?: PageMeta }>(`/customers?${qs}`)
      if (!isCurrent()) return
      setRows(res.data)
      setMeta({
        current_page: res.meta?.current_page ?? nextPage,
        last_page: res.meta?.last_page ?? 1,
        total: res.meta?.total ?? res.data.length,
      })
      setPage(res.meta?.current_page ?? nextPage)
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
  }, [canView, search, chip, page])

  async function openDetail(id: number) {
    openCustomer(id)
  }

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
    setSaving(true)
    setFieldErrors({})
    try {
      await api('/customers', { method: 'POST', json: form })
      toast.success('تم تسجيل العميل.')
      setOpen(false)
      setForm(emptyForm)
      if (canView) await load()
    } catch (e) {
      mapApiErrors(e)
    } finally {
      setSaving(false)
    }
  }

  async function onUpdate() {
    if (!detail) return
    setSaving(true)
    setFieldErrors({})
    try {
      const res = await api<{ data: Customer; message: string }>(`/customers/${detail.id}`, {
        method: 'PUT',
        json: form,
      })
      toast.success(res.message || 'تم التحديث.')
      setDetail(res.data)
      setEditing(false)
      await load()
    } catch (e) {
      mapApiErrors(e)
    } finally {
      setSaving(false)
    }
  }

  async function setBlacklist(on: boolean) {
    if (!detail) return
    setSaving(true)
    try {
      const res = await api<{ data: Customer; message: string }>(`/customers/${detail.id}`, {
        method: 'PUT',
        json: {
          status: on ? 'blacklist' : 'active',
          blacklist_reason: on ? (blacklistReason || 'إدراج يدوي') : null,
        },
      })
      toast.success(on ? 'أُدرج في القائمة السوداء.' : 'أُزيل من القائمة السوداء.')
      setDetail(res.data)
      await load()
    } catch (e) {
      toast.error((e as ApiError).message)
    } finally {
      setSaving(false)
    }
  }

  async function openEdit(id: number) {
    openCustomer(id)
  }

  const statusPill = (c: Customer) => (
    <StatusPill
      status={c.status === 'blacklist' ? 'cancelled' : 'active'}
      tone={c.status === 'blacklist' ? 'danger' : 'success'}
      label={c.status === 'blacklist' ? 'قائمة سوداء' : 'نشط'}
    />
  )

  const columns: DataColumn<Customer>[] = [
    {
      id: 'name',
      header: 'العميل',
      cell: (c) => <strong className="rpm-table__primary">{c.full_name}</strong>,
      sortValue: (c) => c.full_name,
      mobile: 'title',
    },
    {
      id: 'phone',
      header: 'الهاتف',
      cell: (c) => <PhoneActions phone={c.phone} name={c.full_name} compact />,
      sortValue: (c) => c.phone,
      mobile: 'subtitle',
    },
    { id: 'license', header: 'رقم الرخصة', cell: (c) => c.license_number, sortValue: (c) => c.license_number },
    { id: 'expires', header: 'انتهاء الرخصة', cell: (c) => formatDate(c.license_expires_on), sortValue: (c) => c.license_expires_on },
    { id: 'status', header: 'الحالة', cell: statusPill, sortValue: (c) => c.status, mobile: 'badge' },
  ]

  function customerMenu(c: Customer): MenuItem[] {
    return [
      { id: 'view', label: 'عرض التفاصيل', icon: <IconEye size={16} />, onSelect: () => void openDetail(c.id) },
      { id: 'edit', label: 'تعديل البيانات', icon: <IconEdit size={16} />, onSelect: () => void openEdit(c.id) },
      {
        id: 'copy',
        label: 'نسخ رقم الهاتف',
        icon: <IconClipboard size={16} />,
        onSelect: () => {
          void navigator.clipboard?.writeText(c.phone).then(
            () => toast.success('تم نسخ الرقم.'),
            () => toast.error('تعذّر النسخ.'),
          )
        },
      },
    ]
  }

  const formFields = (
    <div className="rpm-form-grid">
      <TextField label="الاسم الكامل" required error={fieldErrors.full_name} value={form.full_name} onChange={(e) => setForm({ ...form, full_name: e.target.value })} />
      <TextField label="الهاتف" required error={fieldErrors.phone} value={form.phone} onChange={(e) => setForm({ ...form, phone: e.target.value })} />
      <NationalityField
        error={fieldErrors.nationality}
        value={form.nationality}
        onChange={(nationality) => setForm({ ...form, nationality })}
      />
      <TextField label="الرقم القومي / رقم الهوية" error={fieldErrors.national_id} value={form.national_id} onChange={(e) => setForm({ ...form, national_id: e.target.value })} />
      <TextField label="صادرة من (البطاقة)" error={fieldErrors.national_id_issued_from} value={form.national_id_issued_from} onChange={(e) => setForm({ ...form, national_id_issued_from: e.target.value })} />
      <TextField label="تاريخ صدور البطاقة" error={fieldErrors.national_id_issued_on} type="month" value={form.national_id_issued_on} onChange={(e) => setForm({ ...form, national_id_issued_on: e.target.value })} />
      <TextField label="تاريخ الميلاد" required error={fieldErrors.birth_date} type="date" value={form.birth_date} onChange={(e) => setForm({ ...form, birth_date: e.target.value })} />
      <TextField label="محل الإقامة" error={fieldErrors.address} value={form.address} onChange={(e) => setForm({ ...form, address: e.target.value })} />
      <TextField label="رقم الرخصة" required error={fieldErrors.license_number} value={form.license_number} onChange={(e) => setForm({ ...form, license_number: e.target.value })} />
      <TextField label="صادرة من (الرخصة)" error={fieldErrors.license_issued_from} value={form.license_issued_from} onChange={(e) => setForm({ ...form, license_issued_from: e.target.value })} />
      <TextField label="انتهاء الرخصة" required error={fieldErrors.license_expires_on} type="date" value={form.license_expires_on} onChange={(e) => setForm({ ...form, license_expires_on: e.target.value })} />
      <TextAreaField label="ملاحظات" value={form.notes} onChange={(e) => setForm({ ...form, notes: e.target.value })} />
      <TextField label="هاتف بديل" value={form.phone_alt} onChange={(e) => setForm({ ...form, phone_alt: e.target.value })} />
      <MediaUpload
        label="صورة البطاقة — وش"
        value={form.national_id_image_path || null}
        collection="customers_id"
        purpose="national_id"
        accept="image"
        error={fieldErrors.national_id_image_path}
        onChange={(path) => setForm({ ...form, national_id_image_path: path || '' })}
      />
      <MediaUpload
        label="صورة البطاقة — ضهر"
        value={form.national_id_back_path || null}
        collection="customers_id"
        purpose="national_id_back"
        accept="image"
        error={fieldErrors.national_id_back_path}
        onChange={(path) => setForm({ ...form, national_id_back_path: path || '' })}
      />
      <MediaUpload
        label="صورة الرخصة — وش"
        value={form.license_image_path || null}
        collection="customers_id"
        purpose="license"
        accept="image"
        error={fieldErrors.license_image_path}
        onChange={(path) => setForm({ ...form, license_image_path: path || '' })}
      />
      <MediaUpload
        label="صورة الرخصة — ضهر"
        value={form.license_back_path || null}
        collection="customers_id"
        purpose="license_back"
        accept="image"
        error={fieldErrors.license_back_path}
        onChange={(path) => setForm({ ...form, license_back_path: path || '' })}
      />
    </div>
  )

  if (!canView && canCreate) {
    return (
      <div className="rpm-stack">
        <PageHeader
          title="العملاء"
          subtitle="صلاحية إضافة عميل بدون عرض القائمة"
          action={<Button onClick={() => { setForm(emptyForm); setFieldErrors({}); setOpen(true) }}>إضافة عميل</Button>}
          mobileFab
        />
        <Fab label="إضافة عميل" onClick={() => { setForm(emptyForm); setFieldErrors({}); setOpen(true) }} />
        <EmptyState
          title="إضافة عميل فقط"
          description="يمكنك تسجيل عميل جديد من هنا دون صلاحية عرض بيانات العملاء."
          action={<Button onClick={() => { setForm(emptyForm); setFieldErrors({}); setOpen(true) }}>إضافة عميل</Button>}
        />
        <Sheet open={open} title="إضافة عميل" onClose={() => setOpen(false)} footer={<><Button loading={saving} onClick={onSave}>حفظ</Button><Button variant="secondary" onClick={() => setOpen(false)}>إلغاء</Button></>}>
          {formFields}
        </Sheet>
      </div>
    )
  }

  return (
    <div className="rpm-stack">
      <PageHeader
        title="العملاء"
        subtitle="عملاء الإيجار · قائمة سوداء بصلاحية"
        action={canCreate ? <Button onClick={() => setOpen(true)}>إضافة عميل</Button> : null}
        mobileFab={canCreate}
      />
      {canCreate ? <Fab label="إضافة عميل" onClick={() => setOpen(true)} /> : null}
      <FilterBar
        search={search}
        onSearchChange={(v) => { setSearch(v); setPage(1) }}
        chips={chips}
        activeChip={chip}
        onChipChange={(id) => { setChip(id); setPage(1) }}
        placeholder="بحث بالاسم أو الهاتف…"
      />
      {error && rows.length === 0 ? (
        <ErrorState title="تعذّر تحميل العملاء" description={error} action={<Button onClick={() => void load(page)}>إعادة المحاولة</Button>} />
      ) : (
        <>
      {error ? (
        <ErrorState title="تعذّر تحديث العملاء" description={error} action={<Button onClick={() => void load(page)}>إعادة المحاولة</Button>} />
      ) : null}
      <DataTable
        label="العملاء"
        rows={rows}
        columns={columns}
        rowKey={(c) => c.id}
        rowLabel={(c) => c.full_name}
        loading={loading}
        onRowClick={(c) => void openDetail(c.id)}
        rowActions={customerMenu}
        emptyTitle="لا يوجد عملاء"
        emptyDescription="أضف أول عميل أو غيّر كلمة البحث."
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
      <Sheet open={open} title="إضافة عميل" onClose={() => setOpen(false)} footer={<><Button loading={saving} onClick={onSave}>حفظ</Button><Button variant="secondary" onClick={() => setOpen(false)}>إلغاء</Button></>}>
        {formFields}
      </Sheet>

      <Sheet
        open={false}
        title={detail?.full_name || 'تفاصيل العميل'}
        onClose={() => setDetail(null)}
        closeLabel="إغلاق"
        footer={
          detail ? (
            <>
              {editing ? (
                <Button loading={saving} onClick={() => void onUpdate()}>حفظ التعديل</Button>
              ) : (
                <Button variant="secondary" onClick={() => setEditing(true)}>تعديل</Button>
              )}
              {detail.status === 'blacklist' ? (
                <Button variant="secondary" loading={saving} onClick={() => void setBlacklist(false)}>إزالة من السوداء</Button>
              ) : (
                <Button variant="danger" loading={saving} onClick={() => void setBlacklist(true)}>قائمة سوداء</Button>
              )}
            </>
          ) : null
        }
      >
        {detailLoading && !detail ? <SkeletonBlock rows={5} /> : null}
        {detail && editing ? formFields : null}
        {detail && !editing ? (
          <>
            <DetailList
              rows={[
                { label: 'الحالة', value: statusPill(detail) },
                { label: 'الهاتف', value: <PhoneActions phone={detail.phone} name={detail.full_name} /> },
                { label: 'هاتف بديل', value: detail.phone_alt ? <PhoneActions phone={detail.phone_alt} name={detail.full_name} /> : '—' },
                { label: 'البريد', value: detail.email || '—' },
                { label: 'الجنسية', value: detail.nationality || '—' },
                { label: 'الرقم القومي / رقم الهوية', value: detail.national_id || '—' },
                { label: 'صادرة من (البطاقة)', value: detail.national_id_issued_from || '—' },
                { label: 'تاريخ صدور البطاقة', value: formatMonthYear(detail.national_id_issued_on) },
                { label: 'محل الإقامة', value: detail.address || '—', wide: true },
                { label: 'تاريخ الميلاد', value: formatDate(detail.birth_date) },
                { label: 'رقم الرخصة', value: detail.license_number },
                { label: 'صادرة من (الرخصة)', value: detail.license_issued_from || '—' },
                { label: 'انتهاء الرخصة', value: formatDate(detail.license_expires_on) },
                { label: 'صورة البطاقة', value: detail.national_id_image_path ? 'مرفوعة' : '—' },
                { label: 'صورة الرخصة', value: detail.license_image_path ? 'مرفوعة' : '—' },
                { label: 'سبب القائمة السوداء', value: detail.blacklist_reason || '—', wide: true },
                { label: 'ملاحظات', value: detail.notes || '—', wide: true },
              ]}
            />
            {(detail.national_id_image_path || detail.license_image_path) ? (
              <div className="rpm-form-grid" style={{ marginTop: '0.75rem' }}>
                {detail.national_id_image_path ? (
                  <MediaUpload
                    label="صورة البطاقة"
                    value={detail.national_id_image_path}
                    collection="customers_id"
                    purpose="national_id"
                    disabled
                    onChange={() => undefined}
                    hint="للمعاينة فقط — عدّل من وضع التعديل"
                  />
                ) : null}
                {detail.license_image_path ? (
                  <MediaUpload
                    label="صورة الرخصة"
                    value={detail.license_image_path}
                    collection="customers_id"
                    purpose="license"
                    disabled
                    onChange={() => undefined}
                    hint="للمعاينة فقط — عدّل من وضع التعديل"
                  />
                ) : null}
              </div>
            ) : null}
            {detail.status !== 'blacklist' ? (
              <div className="rpm-form-grid" style={{ marginTop: '0.75rem' }}>
                <TextAreaField label="سبب الإدراج في القائمة السوداء" value={blacklistReason} onChange={(e) => setBlacklistReason(e.target.value)} />
              </div>
            ) : null}
          </>
        ) : null}
      </Sheet>
    </div>
  )
}
