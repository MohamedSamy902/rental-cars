import { useEffect, useState } from 'react'
import { api, type ApiError } from '@/shared/api/client'
import { addCivilDays, civilDateOnly, todayCivilIso } from '@/shared/lib/dates'
import { vehicleCategorySelectOptions } from '@/shared/lib/vehicleCategories'
import { DEFAULT_NATIONALITY } from '@/shared/lib/nationalities'
import { NationalityField } from '@/shared/forms/NationalityField'
import { BrandSelectField } from '@/shared/forms/BrandSelectField'
import {
  Button, Sheet, TextField, NumberField, MoneyField, SelectField, TextAreaField, SwitchField,
  MediaUpload, MultiImageUpload, PlateField, splitPlate, useToast,
  type MultiImageItem,
} from '@/shared/ui'
import { printHtmlDocument } from '@/utils/printHtml'
import { shellOwnerAgreementHtml } from '@/shared/contracts/ownerAgreementPrint'

type OwnerOption = { id: number; full_name: string; phone?: string | null }
type Brand = { id: number; name: string }
type Addon = { id: number; name: string; category?: string | null; default_qty: number }

export type VehicleFormInitial = {
  code?: string | null
  plate?: string | null
  plate_letters?: string | null
  plate_numbers?: string | null
  brand?: string | null
  model?: string | null
  year?: number | string | null
  category?: string | null
  fuel_type?: string | null
  color?: string | null
  transmission?: string | null
  chassis_number?: string | null
  engine_number?: string | null
  engine_capacity?: string | null
  seats?: number | string | null
  odometer?: number | string | null
  daily_rate?: number | string | null
  half_monthly_rate?: number | string | null
  monthly_rate?: number | string | null
  default_deposit?: number | string | null
  purchase_value_estimate?: number | string | null
  tracker_device_number?: string | null
  tracker_sim_number?: string | null
  tracker_sim_last_recharged_on?: string | null
  tracker_sim_next_recharge_on?: string | null
  tracker_sim_recharge_cycle_days?: number | string | null
  notes?: string | null
  is_active?: boolean | null
  owner_id?: number | string | null
  owner_monthly_amount?: number | string | null
  owner_agreement_starts_on?: string | null
  owner_agreement_ends_on?: string | null
}

type Props = {
  open: boolean
  mode: 'create' | 'edit'
  vehicleId?: number
  initial?: VehicleFormInitial | null
  onClose: () => void
  onSaved: (vehicleId?: number) => void
}

type FormState = {
  code: string
  plate_letters: string
  plate_numbers: string
  brand: string
  model: string
  year: string
  category: string
  fuel_type: string
  color: string
  transmission: string
  chassis_number: string
  engine_number: string
  engine_capacity: string
  seats: string
  odometer: string
  daily_rate: string
  half_monthly_rate: string
  monthly_rate: string
  default_deposit: string
  purchase_value_estimate: string
  tracker_device_number: string
  tracker_sim_number: string
  tracker_sim_last_recharged_on: string
  tracker_sim_next_recharge_on: string
  tracker_sim_recharge_cycle_days: string
  notes: string
  is_active: boolean
  owner_id: string
  owner_monthly_amount: string
  owner_mode: 'none' | 'existing' | 'new'
  owner_full_name: string
  owner_phone: string
  owner_nationality: string
  owner_national_id: string
  owner_id_front_path: string
  owner_id_back_path: string
  owner_notes: string
  owner_agreement_starts_on: string
  owner_agreement_ends_on: string
  has_license: boolean
  license_number: string
  license_expires_on: string
  license_issued_on: string
  license_status: 'none' | 'active' | 'expired'
  license_file_path: string
  license_file_path_back: string
}


function emptyForm(): FormState {
  return {
    code: '',
    plate_letters: '',
    plate_numbers: '',
    brand: '',
    model: '',
    year: '',
    category: 'اقتصادي',
    fuel_type: 'بنزين',
    color: '',
    transmission: 'أوتوماتيك',
    chassis_number: '',
    engine_number: '',
    engine_capacity: '',
    seats: '5',
    odometer: '',
    daily_rate: '',
    half_monthly_rate: '',
    monthly_rate: '',
    default_deposit: '',
    purchase_value_estimate: '',
    tracker_device_number: '',
    tracker_sim_number: '',
    tracker_sim_last_recharged_on: '',
    tracker_sim_next_recharge_on: '',
    tracker_sim_recharge_cycle_days: '30',
    notes: '',
    is_active: true,
    owner_id: '',
    owner_monthly_amount: '',
    owner_mode: 'none',
    owner_full_name: '',
    owner_phone: '',
    owner_nationality: DEFAULT_NATIONALITY,
    owner_national_id: '',
    owner_id_front_path: '',
    owner_id_back_path: '',
    owner_notes: '',
    owner_agreement_starts_on: '',
    owner_agreement_ends_on: '',
    has_license: false,
    license_number: '',
    license_expires_on: '',
    license_issued_on: '',
    license_status: 'none',
    license_file_path: '',
    license_file_path_back: '',
  }
}

function str(v: unknown, fallback = '') {
  if (v == null || v === '') return fallback
  return String(v)
}

function fromInitial(initial?: VehicleFormInitial | null): FormState {
  const base = emptyForm()
  if (!initial) return base
  const plate = initial.plate_letters != null || initial.plate_numbers != null
    ? { letters: str(initial.plate_letters), numbers: str(initial.plate_numbers) }
    : splitPlate(str(initial.plate))
  return {
    ...base,
    code: str(initial.code),
    plate_letters: plate.letters,
    plate_numbers: plate.numbers,
    brand: str(initial.brand),
    model: str(initial.model),
    year: str(initial.year),
    category: str(initial.category, 'اقتصادي'),
    fuel_type: str(initial.fuel_type, 'بنزين'),
    color: str(initial.color),
    transmission: str(initial.transmission, 'أوتوماتيك'),
    chassis_number: str(initial.chassis_number),
    engine_number: str(initial.engine_number),
    engine_capacity: str(initial.engine_capacity),
    seats: str(initial.seats, '5'),
    odometer: str(initial.odometer),
    daily_rate: str(initial.daily_rate),
    half_monthly_rate: str(
      initial.half_monthly_rate
        ?? (initial.daily_rate != null && initial.daily_rate !== ''
          ? Math.round(Number(initial.daily_rate) * 15)
          : ''),
    ),
    monthly_rate: str(
      initial.monthly_rate
        ?? (initial.daily_rate != null && initial.daily_rate !== ''
          ? Math.round(Number(initial.daily_rate) * 22)
          : ''),
    ),
    default_deposit: str(initial.default_deposit),
    purchase_value_estimate: str(initial.purchase_value_estimate),
    tracker_device_number: str(initial.tracker_device_number),
    tracker_sim_number: str(initial.tracker_sim_number),
    tracker_sim_last_recharged_on: initial.tracker_sim_last_recharged_on
      ? civilDateOnly(String(initial.tracker_sim_last_recharged_on))
      : '',
    tracker_sim_next_recharge_on: initial.tracker_sim_next_recharge_on
      ? civilDateOnly(String(initial.tracker_sim_next_recharge_on))
      : '',
    tracker_sim_recharge_cycle_days: str(initial.tracker_sim_recharge_cycle_days, '30'),
    notes: str(initial.notes),
    is_active: initial.is_active !== false,
    owner_id: str(initial.owner_id),
    owner_monthly_amount: str(initial.owner_monthly_amount),
    owner_mode: initial.owner_id ? 'existing' : 'none',
    owner_agreement_starts_on: initial.owner_agreement_starts_on
      ? civilDateOnly(String(initial.owner_agreement_starts_on))
      : '',
    owner_agreement_ends_on: initial.owner_agreement_ends_on
      ? civilDateOnly(String(initial.owner_agreement_ends_on))
      : '',
  }
}

function ownerAgreementFields(
  form: FormState,
  setForm: (next: FormState) => void,
  errors: Record<string, string>,
) {
  return (
    <>
      <TextField
        label="بداية عقد المالك"
        type="date"
        required
        value={form.owner_agreement_starts_on}
        error={errors.owner_agreement_starts_on}
        onChange={(e) => setForm({ ...form, owner_agreement_starts_on: e.target.value })}
        hint="من هذا اليوم يُحسب الاستحقاق (نسبة أيام الشهر)"
      />
      <TextField
        label="نهاية عقد المالك"
        type="date"
        required
        value={form.owner_agreement_ends_on}
        error={errors.owner_agreement_ends_on}
        onChange={(e) => setForm({ ...form, owner_agreement_ends_on: e.target.value })}
        hint="مثال: ٣٠ يوماً من ١٠/١١ → النهاية ٠٩/١٢ · يُقسَّم على شهري التقويم · تنبيه قبل الانتهاء بشهر"
      />
    </>
  )
}

/**
 * Unified create/edit vehicle sheet — same field schema both modes.
 * Create: auto code preview, addon chips, inline new owner.
 * Edit: code locked read-only; addons editable via the same catalog chips.
 */
export function VehicleFormSheet({ open, mode, vehicleId, initial, onClose, onSaved }: Props) {
  const toast = useToast()
  const [form, setForm] = useState<FormState>(emptyForm)
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [saving, setSaving] = useState(false)
  const [nextCode, setNextCode] = useState('—')
  const [brands, setBrands] = useState<Brand[]>([])
  const [addons, setAddons] = useState<Addon[]>([])
  const [selectedAddons, setSelectedAddons] = useState<number[]>([])
  const [owners, setOwners] = useState<OwnerOption[]>([])
  const [photos, setPhotos] = useState<MultiImageItem[]>([])

  useEffect(() => {
    if (!open) return
    setErrors({})
    setSelectedAddons([])
    setPhotos([])
    const next = mode === 'edit' ? fromInitial(initial) : emptyForm()
    if (mode === 'edit' && initial) {
      const docs = (initial as VehicleFormInitial & {
        documents?: Array<{
          type?: string
          document_number?: string | null
          expires_on?: string | null
          issued_on?: string | null
          file_path?: string | null
          file_path_back?: string | null
        }>
      }).documents || []
      const lic = docs.find((d) => /رخص|license/i.test(d.type || ''))
      if (lic) {
        const exp = lic.expires_on ? civilDateOnly(String(lic.expires_on)) : ''
        const expired = Boolean(exp && exp < todayCivilIso())
        next.has_license = true
        next.license_number = lic.document_number ? String(lic.document_number) : ''
        next.license_expires_on = exp
        next.license_issued_on = lic.issued_on ? civilDateOnly(String(lic.issued_on)) : ''
        next.license_status = expired ? 'expired' : 'active'
        next.license_file_path = lic.file_path && !String(lic.file_path).startsWith('manual/')
          ? String(lic.file_path)
          : ''
        next.license_file_path_back = lic.file_path_back ? String(lic.file_path_back) : ''
      }
    }
    setForm(next)
    if (mode === 'edit' && vehicleId) {
      void api<{
        data: {
          media?: Array<{
            id: number
            kind: string
            original_name: string
            collection?: string | null
            purpose?: string | null
            mime_type?: string | null
            url: string
          }>
        }
      }>(`/vehicles/${vehicleId}/dossier`)
        .then((res) => {
          const media = res.data.media || []
          const gallery = media
            .filter((m) => {
              const purpose = (m.purpose || '').toLowerCase()
              const collection = (m.collection || '').toLowerCase()
              if (['document', 'license', 'national_id', 'damage'].includes(purpose)) return false
              if (collection === 'vehicle_docs') return false
              if (collection === 'vehicle_photos' || purpose === 'photo' || purpose === 'primary' || purpose === 'gallery') {
                return true
              }
              return m.kind === 'image' || (m.mime_type || '').startsWith('image/')
            })
            .slice()
            .sort((a, b) => {
              const ap = (a.purpose || '') === 'primary' ? 0 : 1
              const bp = (b.purpose || '') === 'primary' ? 0 : 1
              if (ap !== bp) return ap - bp
              return a.id - b.id
            })
            .map((m) => ({
              id: m.id,
              path: `/media/${m.id}/file`,
              original_name: m.original_name,
              purpose: m.purpose,
              url: m.url,
            }))
          setPhotos(gallery)
        })
        .catch(() => setPhotos([]))
    }
    void api<{ data: { brands: Brand[]; addons: Addon[]; next_code: string } }>('/vehicles/catalogs')
      .then((res) => {
        const brandList = res.data.brands || []
        const addonList = res.data.addons || []
        setBrands(brandList)
        setAddons(addonList)
        setNextCode(res.data.next_code || '—')
        if (mode === 'create' && brandList[0]) {
          setForm((f) => (f.brand ? f : { ...f, brand: brandList[0].name }))
        }
        if (mode === 'edit' && initial) {
          const names = new Set(
            ((initial as VehicleFormInitial & { accessories?: Array<{ name?: string | null }> }).accessories || [])
              .map((a) => (a.name || '').trim().toLowerCase())
              .filter(Boolean),
          )
          setSelectedAddons(
            addonList.filter((a) => names.has(a.name.trim().toLowerCase())).map((a) => a.id),
          )
        }
      })
      .catch(() => {
        setBrands([])
        setAddons([])
      })
    void api<{ data: OwnerOption[] }>('/owners?active_only=1&per_page=100')
      .then((res) => setOwners(res.data))
      .catch(() => setOwners([]))
  }, [open, mode, initial, vehicleId])

  function toggleAddon(id: number) {
    setSelectedAddons((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]))
  }

  function corePayload(): Record<string, unknown> {
    return {
      plate_letters: form.plate_letters,
      plate_numbers: form.plate_numbers,
      brand: form.brand,
      model: form.model,
      year: Number(form.year),
      category: form.category,
      fuel_type: form.fuel_type,
      odometer: Number(form.odometer),
      daily_rate: Number(form.daily_rate),
      half_monthly_rate: Number(form.half_monthly_rate),
      monthly_rate: Number(form.monthly_rate),
      default_deposit: Number(form.default_deposit),
      purchase_value_estimate: form.purchase_value_estimate !== ''
        ? Number(form.purchase_value_estimate)
        : null,
      chassis_number: form.chassis_number.trim() || null,
      engine_number: form.engine_number || null,
      engine_capacity: form.engine_capacity || null,
      color: form.color || null,
      transmission: form.transmission || null,
      seats: form.seats !== '' ? Number(form.seats) : null,
      tracker_device_number: form.tracker_device_number || null,
      tracker_sim_number: form.tracker_sim_number || null,
      tracker_sim_last_recharged_on: form.tracker_sim_last_recharged_on || null,
      tracker_sim_next_recharge_on: form.tracker_sim_next_recharge_on || null,
      tracker_sim_recharge_cycle_days: form.tracker_sim_recharge_cycle_days !== ''
        ? Number(form.tracker_sim_recharge_cycle_days)
        : null,
      notes: form.notes || null,
      is_active: form.is_active,
    }
  }

  async function save() {
    setErrors({})
    const local: Record<string, string> = {}
    if (mode === 'create' && !form.chassis_number.trim()) {
      local.chassis_number = 'رقم الشاسيه مطلوب'
    }
    if (mode === 'create' && form.owner_mode === 'new') {
      if (!form.owner_full_name.trim()) local['owner_inline.full_name'] = 'اسم المالك مطلوب'
      if (!form.owner_phone.trim()) local['owner_inline.phone'] = 'رقم الموبايل مطلوب'
      if (!form.owner_nationality.trim()) local['owner_inline.nationality'] = 'الجنسية مطلوبة'
      if (!form.owner_national_id.trim()) local['owner_inline.national_id'] = 'الرقم القومي / رقم الهوية مطلوب'
      if (!form.owner_id_front_path.trim()) local['owner_inline.id_front_path'] = 'صورة البطاقة (وش) مطلوبة'
      if (!form.owner_id_back_path.trim()) local['owner_inline.id_back_path'] = 'صورة البطاقة (ضهر) مطلوبة'
    }
    const ownerLinked = mode === 'create'
      ? form.owner_mode === 'existing' || form.owner_mode === 'new'
      : Boolean(form.owner_id)
    if (ownerLinked) {
      if (mode === 'create' && form.owner_mode === 'existing' && !form.owner_id) {
        local.owner_id = 'اختر المالك'
      }
      if (!form.owner_monthly_amount.trim()) local.owner_monthly_amount = 'المبلغ الشهري مطلوب'
      if (!form.owner_agreement_starts_on.trim()) local.owner_agreement_starts_on = 'بداية عقد المالك مطلوبة'
      if (!form.owner_agreement_ends_on.trim()) local.owner_agreement_ends_on = 'نهاية عقد المالك مطلوبة'
      if (
        form.owner_agreement_starts_on
        && form.owner_agreement_ends_on
        && form.owner_agreement_ends_on < form.owner_agreement_starts_on
      ) {
        local.owner_agreement_ends_on = 'النهاية يجب أن تكون بعد البداية أو مساوية لها'
      }
    }
    if (Object.keys(local).length) {
      setErrors(local)
      toast.error('أكمل الحقول المطلوبة')
      return
    }
    setSaving(true)
    try {
      const payload = corePayload()

      payload.addon_ids = selectedAddons
      payload.photo_media_ids = photos.map((p) => p.id)
      payload.license = {
        has_license: form.has_license,
        document_number: form.has_license && form.license_number ? form.license_number : null,
        expires_on: form.has_license && form.license_expires_on ? form.license_expires_on : null,
        issued_on: form.has_license && form.license_issued_on ? form.license_issued_on : null,
        file_path: form.has_license && form.license_file_path ? form.license_file_path : null,
        file_path_back: form.has_license && form.license_file_path_back ? form.license_file_path_back : null,
        notes: form.has_license
          ? (form.license_status === 'expired' ? 'رخصة منتهية' : (form.license_status === 'active' ? 'رخصة سارية' : null))
          : 'بدون رخصة تسيير',
      }
      if (mode === 'create') {
        if (form.owner_mode === 'existing' && form.owner_id) {
          payload.owner_id = Number(form.owner_id)
          payload.owner_monthly_amount = form.owner_monthly_amount !== '' ? Number(form.owner_monthly_amount) : null
          payload.owner_agreement_starts_on = form.owner_agreement_starts_on || null
          payload.owner_agreement_ends_on = form.owner_agreement_ends_on || null
        } else if (form.owner_mode === 'new') {
          payload.owner_inline = {
            full_name: form.owner_full_name,
            phone: form.owner_phone,
            nationality: form.owner_nationality || DEFAULT_NATIONALITY,
            national_id: form.owner_national_id,
            id_front_path: form.owner_id_front_path,
            id_back_path: form.owner_id_back_path,
            notes: form.owner_notes || null,
          }
          payload.owner_monthly_amount = form.owner_monthly_amount !== '' ? Number(form.owner_monthly_amount) : null
          payload.owner_agreement_starts_on = form.owner_agreement_starts_on || null
          payload.owner_agreement_ends_on = form.owner_agreement_ends_on || null
        }
        const res = await api<{
          data: { id: number }
          message?: string
          owner_agreement?: { html: string; number?: string }
        }>('/vehicles', { method: 'POST', json: payload })
        toast.success(res.message || 'تم إضافة العربية.')
        if (res.owner_agreement?.html) {
          try {
            printHtmlDocument(shellOwnerAgreementHtml(res.owner_agreement.html))
          } catch {
            toast.error('تم الحفظ لكن تعذّرت طباعة عقد المالك.')
          }
        }
        onClose()
        onSaved(res.data?.id)
      } else {
        if (!vehicleId) throw new Error('معرّف العربية مطلوب للتعديل.')
        payload.owner_id = form.owner_id ? Number(form.owner_id) : null
        payload.owner_monthly_amount = form.owner_id && form.owner_monthly_amount !== ''
          ? Number(form.owner_monthly_amount)
          : null
        if (form.owner_id) {
          payload.owner_agreement_starts_on = form.owner_agreement_starts_on || null
          payload.owner_agreement_ends_on = form.owner_agreement_ends_on || null
        } else {
          payload.owner_agreement_starts_on = null
          payload.owner_agreement_ends_on = null
        }
        const res = await api<{
          data: { id: number }
          message?: string
          owner_agreement?: { html: string; number?: string }
        }>(`/vehicles/${vehicleId}`, { method: 'PUT', json: payload })
        toast.success(res.message || 'تم تحديث العربية.')
        if (res.owner_agreement?.html) {
          try {
            printHtmlDocument(shellOwnerAgreementHtml(res.owner_agreement.html))
          } catch {
            toast.error('تم الحفظ لكن تعذّرت طباعة عقد المالك.')
          }
        }
        onClose()
        onSaved(vehicleId)
      }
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

  const codeValue = mode === 'edit' ? (form.code || '—') : nextCode

  return (
    <Sheet
      open={open}
      title={mode === 'edit' ? 'تعديل العربية' : 'إضافة عربية جديدة'}
      onClose={onClose}
      footer={
        <>
          <Button loading={saving} onClick={() => void save()}>
            {mode === 'edit' ? 'حفظ التعديلات' : 'حفظ العربية'}
          </Button>
          <Button variant="secondary" onClick={onClose}>إلغاء</Button>
        </>
      }
    >
      <div className="rpm-form-grid">
        <TextField
          label="الكود الداخلي"
          value={codeValue}
          disabled
          hint={mode === 'edit' ? 'يُدار تلقائياً ولا يُعدَّل يدوياً' : 'يُولَّد تلقائياً بالتسلسل عند الحفظ'}
        />
        <PlateField
          required
          letters={form.plate_letters}
          numbers={form.plate_numbers}
          error={errors.plate || errors.plate_letters || errors.plate_numbers}
          onLettersChange={(plate_letters) => setForm({ ...form, plate_letters })}
          onNumbersChange={(plate_numbers) => setForm({ ...form, plate_numbers })}
        />
        <BrandSelectField
          brands={brands}
          value={form.brand}
          required
          error={errors.brand}
          onChange={(brand) => setForm({ ...form, brand })}
          onBrandsChange={setBrands}
        />
        <TextField label="الموديل" required value={form.model} error={errors.model} onChange={(e) => setForm({ ...form, model: e.target.value })} />
        <NumberField label="سنة الصنع" required value={form.year} error={errors.year} onChange={(e) => setForm({ ...form, year: e.target.value })} />
        <MoneyField
          label="ثمن العربية التقديري"
          value={form.purchase_value_estimate}
          error={errors.purchase_value_estimate}
          hint="اقتراح فقط عند تفعيل التزام الثمن في الحجز — لا يُطبع مباشرة"
          onChange={(e) => setForm({ ...form, purchase_value_estimate: e.target.value })}
        />
        <SelectField
          label="الفئة"
          required
          options={vehicleCategorySelectOptions(form.category)}
          value={form.category}
          onChange={(e) => setForm({ ...form, category: e.target.value })}
        />
        <SelectField label="نوع الوقود" required options={[{ value: 'بنزين', label: 'بنزين' }, { value: 'ديزل', label: 'ديزل' }, { value: 'هجين', label: 'هجين' }]} value={form.fuel_type} onChange={(e) => setForm({ ...form, fuel_type: e.target.value })} />
        <TextField label="اللون" value={form.color} onChange={(e) => setForm({ ...form, color: e.target.value })} />
        <SelectField label="ناقل الحركة" options={[{ value: 'أوتوماتيك', label: 'أوتوماتيك' }, { value: 'مانيوال', label: 'مانيوال' }]} value={form.transmission} onChange={(e) => setForm({ ...form, transmission: e.target.value })} />
        <NumberField label="عدد المقاعد" value={form.seats} onChange={(e) => setForm({ ...form, seats: e.target.value })} />
        <TextField label="رقم الشاسيه" required value={form.chassis_number} error={errors.chassis_number} hint="إنجليزي/أرقام فقط · 5–32" onChange={(e) => setForm({ ...form, chassis_number: e.target.value })} />
        <TextField label="رقم المحرك" value={form.engine_number} error={errors.engine_number} hint="إنجليزي/أرقام فقط · 5–32" onChange={(e) => setForm({ ...form, engine_number: e.target.value })} />
        <TextField label="سعة المحرك" value={form.engine_capacity} onChange={(e) => setForm({ ...form, engine_capacity: e.target.value })} />
        <NumberField label="العداد الفعلي" required value={form.odometer} error={errors.odometer} onChange={(e) => setForm({ ...form, odometer: e.target.value })} />
        <MoneyField
          label="الإيجار اليومي"
          required
          value={form.daily_rate}
          error={errors.daily_rate}
          onChange={(e) => {
            const daily = Number(e.target.value || 0)
            setForm({
              ...form,
              daily_rate: e.target.value,
              half_monthly_rate: Number.isFinite(daily) && daily > 0
                ? String(Math.round(daily * 15))
                : form.half_monthly_rate,
              monthly_rate: Number.isFinite(daily) && daily > 0
                ? String(Math.round(daily * 22))
                : form.monthly_rate,
            })
          }}
          hint="لمدة ١–١٠ أيام"
        />
        <MoneyField
          label="سعر نص الشهر (١٥ يوماً)"
          required
          value={form.half_monthly_rate}
          error={errors.half_monthly_rate}
          onChange={(e) => setForm({ ...form, half_monthly_rate: e.target.value })}
          hint="لمدة ١١–٢٠ يوماً · يُقترح يومي×١٥"
        />
        <MoneyField
          label="السعر الشهري (٣٠ يوماً)"
          required
          value={form.monthly_rate}
          error={errors.monthly_rate}
          onChange={(e) => setForm({ ...form, monthly_rate: e.target.value })}
          hint="لمدة ٢١ يوماً فأكثر · يُقترح يومي×٢٢"
        />
        <MoneyField label="التأمين النقدي الافتراضي" required value={form.default_deposit} error={errors.default_deposit} onChange={(e) => setForm({ ...form, default_deposit: e.target.value })} />
        <TextField label="رقم جهاز التتبع" value={form.tracker_device_number} onChange={(e) => setForm({ ...form, tracker_device_number: e.target.value })} />
        <TextField label="رقم شريحة التتبع" value={form.tracker_sim_number} onChange={(e) => setForm({ ...form, tracker_sim_number: e.target.value })} />
        <TextField
          label="آخر شحن للشريحة"
          type="date"
          value={form.tracker_sim_last_recharged_on}
          onChange={(e) => {
            const last = e.target.value
            const cycle = Number(form.tracker_sim_recharge_cycle_days) || 30
            let next = form.tracker_sim_next_recharge_on
            if (last) {
              next = addCivilDays(last, cycle)
            }
            setForm({ ...form, tracker_sim_last_recharged_on: last, tracker_sim_next_recharge_on: next })
          }}
          hint="عند التعديل يُحسب ميعاد الشحن القادم من دورة الشحن"
        />
        <TextField
          label="ميعاد الشحن القادم"
          type="date"
          value={form.tracker_sim_next_recharge_on}
          onChange={(e) => setForm({ ...form, tracker_sim_next_recharge_on: e.target.value })}
        />
        <NumberField
          label="دورة الشحن بالأيام"
          value={form.tracker_sim_recharge_cycle_days}
          onChange={(e) => setForm({ ...form, tracker_sim_recharge_cycle_days: e.target.value })}
          hint="افتراضي 30 — تُستخدم عند تسجيل شحن جديد"
        />

        {mode === 'create' ? (
          <>
            <SelectField
              label="المالك"
              value={form.owner_mode}
              onChange={(e) => setForm({ ...form, owner_mode: e.target.value as FormState['owner_mode'], owner_id: '' })}
              options={[
                { value: 'none', label: '— ملك الشركة —' },
                { value: 'existing', label: 'مالك مسجّل' },
                { value: 'new', label: 'إنشاء مالك جديد من هنا' },
              ]}
            />
            {form.owner_mode === 'existing' ? (
              <SelectField
                label="اختيار المالك"
                required
                value={form.owner_id}
                options={[
                  { value: '', label: 'اختر…' },
                  ...owners.map((o) => ({ value: String(o.id), label: o.full_name + (o.phone ? ` · ${o.phone}` : '') })),
                ]}
                onChange={(e) => setForm({ ...form, owner_id: e.target.value })}
              />
            ) : null}
            {form.owner_mode === 'new' ? (
              <>
                <TextField label="اسم المالك" required value={form.owner_full_name} error={errors['owner_inline.full_name']} onChange={(e) => setForm({ ...form, owner_full_name: e.target.value })} />
                <TextField label="هاتف المالك" required value={form.owner_phone} error={errors['owner_inline.phone']} onChange={(e) => setForm({ ...form, owner_phone: e.target.value })} />
                <NationalityField
                  label="جنسية المالك"
                  error={errors['owner_inline.nationality']}
                  value={form.owner_nationality}
                  onChange={(owner_nationality) => setForm({ ...form, owner_nationality })}
                />
                <TextField label="الرقم القومي / رقم الهوية" required value={form.owner_national_id} error={errors['owner_inline.national_id']} onChange={(e) => setForm({ ...form, owner_national_id: e.target.value })} />
                <MediaUpload
                  label="بطاقة المالك — وش"
                  required
                  error={errors['owner_inline.id_front_path']}
                  value={form.owner_id_front_path || null}
                  collection="owner_ids"
                  purpose="national_id"
                  accept="image"
                  onChange={(path) => setForm({ ...form, owner_id_front_path: path || '' })}
                />
                <MediaUpload
                  label="بطاقة المالك — ضهر"
                  required
                  error={errors['owner_inline.id_back_path']}
                  value={form.owner_id_back_path || null}
                  collection="owner_ids"
                  purpose="national_id"
                  accept="image"
                  onChange={(path) => setForm({ ...form, owner_id_back_path: path || '' })}
                />
                <TextAreaField label="ملاحظات المالك" value={form.owner_notes} onChange={(e) => setForm({ ...form, owner_notes: e.target.value })} />
              </>
            ) : null}
            {form.owner_mode !== 'none' ? (
              <>
                <MoneyField
                  label="المبلغ الشهري للمالك"
                  value={form.owner_monthly_amount}
                  onChange={(e) => setForm({ ...form, owner_monthly_amount: e.target.value })}
                />
                {ownerAgreementFields(form, setForm, errors)}
              </>
            ) : null}
          </>
        ) : (
          <>
            <SelectField
              label="المالك"
              value={form.owner_id}
              onChange={(e) => setForm({ ...form, owner_id: e.target.value })}
              options={[
                { value: '', label: '— ملك الشركة —' },
                ...owners.map((o) => ({ value: String(o.id), label: o.full_name + (o.phone ? ` · ${o.phone}` : '') })),
              ]}
            />
            {form.owner_id ? (
              <>
                <MoneyField label="المبلغ الشهري للمالك" required value={form.owner_monthly_amount} onChange={(e) => setForm({ ...form, owner_monthly_amount: e.target.value })} />
                {ownerAgreementFields(form, setForm, errors)}
              </>
            ) : null}
          </>
        )}

        <div className="rpm-field" style={{ gridColumn: '1 / -1' }}>
          <span className="rpm-field__label">بيانات الإضافة / المستلزمات</span>
          <span className="rpm-field__hint">اختر المستلزمات من القائمة الرئيسية لإضافتها أو تحديثها مع العربية</span>
          <div style={{ display: 'flex', flexWrap: 'wrap', gap: '0.5rem', marginBlockStart: '0.5rem' }}>
            {addons.map((a) => {
              const on = selectedAddons.includes(a.id)
              return (
                <Button key={a.id} type="button" size="sm" variant={on ? 'accent' : 'secondary'} onClick={() => toggleAddon(a.id)}>
                  {a.name}
                </Button>
              )
            })}
            {!addons.length ? <span className="muted">لا توجد بيانات إضافة بعد</span> : null}
          </div>
        </div>

        <div className="rpm-inline-box" style={{ margin: 0, gridColumn: '1 / -1' }}>
          <p className="rpm-inline-box__title">صور العربية</p>
          <MultiImageUpload
            label="صور العرض"
            value={photos}
            onChange={setPhotos}
            collection="vehicle_photos"
            attachableType={vehicleId ? 'vehicle' : undefined}
            attachableId={vehicleId}
            max={12}
            hint="اضغط «اختيار عدة من المعرض» وحدّد أكثر من صورة دفعة واحدة — مش استبدال · الأولى أساسية جنب اللوحة"
          />
        </div>

        <div className="rpm-inline-box" style={{ margin: 0, gridColumn: '1 / -1' }}>
          <p className="rpm-inline-box__title">رخصة التسيير</p>
          <SwitchField
            label="يوجد رخصة تسيير"
            checked={form.has_license}
            onChange={(has_license) => setForm({
              ...form,
              has_license,
              license_status: has_license ? (form.license_status === 'none' ? 'active' : form.license_status) : 'none',
            })}
          />
          {form.has_license ? (
            <div className="rpm-form-grid" style={{ marginBlockStart: '0.5rem' }}>
              <TextField
                label="رقم الرخصة"
                value={form.license_number}
                error={errors['license.document_number']}
                onChange={(e) => setForm({ ...form, license_number: e.target.value })}
              />
              <SelectField
                label="حالة الرخصة"
                value={form.license_status === 'none' ? 'active' : form.license_status}
                onChange={(e) => setForm({ ...form, license_status: e.target.value as FormState['license_status'] })}
                options={[
                  { value: 'active', label: 'سارية' },
                  { value: 'expired', label: 'منتهية' },
                ]}
              />
              <TextField
                label="تاريخ الإصدار"
                type="date"
                value={form.license_issued_on}
                onChange={(e) => setForm({ ...form, license_issued_on: e.target.value })}
              />
              <TextField
                label="تاريخ الانتهاء"
                type="date"
                value={form.license_expires_on}
                error={errors['license.expires_on']}
                onChange={(e) => {
                  const license_expires_on = e.target.value
                  const expired = license_expires_on && license_expires_on < todayCivilIso()
                  setForm({
                    ...form,
                    license_expires_on,
                    license_status: expired ? 'expired' : 'active',
                  })
                }}
                hint="يُسمح برخصة منتهية — يُحدَّث الحالة تلقائياً"
              />
              <div className="rpm-license-uploads">
                <MediaUpload
                  label="صورة الرخصة (وش)"
                  value={form.license_file_path || null}
                  collection="vehicle_docs"
                  purpose="document"
                  accept="image"
                  attachableType={vehicleId ? 'vehicle' : undefined}
                  attachableId={vehicleId}
                  onChange={(path) => setForm((f) => ({ ...f, license_file_path: path || '' }))}
                  hint={mode === 'edit' ? 'عند رفع صورة جديدة تُحفظ الرخصة السابقة في السجل التاريخي' : 'JPG أو PNG · يُفضَّل وضوح عالٍ'}
                />
                <MediaUpload
                  label="صورة الرخصة (ضهر)"
                  value={form.license_file_path_back || null}
                  collection="vehicle_docs"
                  purpose="document"
                  accept="image"
                  attachableType={vehicleId ? 'vehicle' : undefined}
                  attachableId={vehicleId}
                  onChange={(path) => setForm((f) => ({ ...f, license_file_path_back: path || '' }))}
                />
              </div>
            </div>
          ) : (
            <p className="muted" style={{ marginBlockStart: '0.35rem' }}>يمكن إضافة العربية بدون رخصة تسيير وتسجيلها لاحقاً من ملف العربية.</p>
          )}
        </div>

        <TextAreaField label="ملاحظات" value={form.notes} onChange={(e) => setForm({ ...form, notes: e.target.value })} />
        <SwitchField label="نشطة" checked={form.is_active} onChange={(v) => setForm({ ...form, is_active: v })} />
      </div>
    </Sheet>
  )
}
