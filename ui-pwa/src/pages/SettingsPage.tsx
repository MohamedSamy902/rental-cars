import { useEffect, useRef, useState } from 'react'
import { api, type ApiError } from '@/shared/api/client'
import { useAuth } from '@/shared/auth/AuthContext'
import {
  DocumentTemplatesPanel,
  type DocumentTemplatesPanelHandle,
} from '@/shared/forms/DocumentTemplatesPanel'
import {
  PageHeader, Button, TextField, TextAreaField, NumberField, SwitchField, MediaUpload, useToast, SkeletonBlock,
} from '@/shared/ui'
import './pages.css'

type Ops = {
  default_daily_km?: number
  excess_km_rate?: number
  currency?: string
  require_handover_signature?: boolean
  require_return_signature_always?: boolean
  expense_ask_petty_cash_source?: boolean
  owner_dues_counts_from?: string | null
  print_phone?: string | null
  print_address?: string | null
  print_commercial_register?: string | null
  print_tax_info?: string | null
  print_signer_name?: string | null
  company_tagline?: string | null
  contract_terms?: string | null
}

export function SettingsPage() {
  const toast = useToast()
  const { isIntegrator, can, refreshUser } = useAuth()
  const templatesRef = useRef<DocumentTemplatesPanelHandle>(null)
  const [data, setData] = useState<any>(null)
  const [saving, setSaving] = useState(false)
  const [centerName, setCenterName] = useState('')
  const [printFooter, setPrintFooter] = useState('')
  const [logoPath, setLogoPath] = useState('')
  const [printPhone, setPrintPhone] = useState('')
  const [printAddress, setPrintAddress] = useState('')
  const [printCr, setPrintCr] = useState('')
  const [printTax, setPrintTax] = useState('')
  const [printSigner, setPrintSigner] = useState('')
  const [companyTagline, setCompanyTagline] = useState('')
  const [contractTerms, setContractTerms] = useState('')
  const [ops, setOps] = useState<Ops>({})

  useEffect(() => {
    api<{ data: any }>('/settings/tenant').then((r) => {
      setData(r.data)
      setCenterName(r.data?.center_name || '')
      setPrintFooter(r.data?.print_footer || '')
      setLogoPath(r.data?.logo_path || '')
      const operational = r.data?.operational || {}
      setPrintPhone(operational.print_phone || '')
      setPrintAddress(operational.print_address || '')
      setPrintCr(operational.print_commercial_register || '')
      setPrintTax(operational.print_tax_info || '')
      setPrintSigner(operational.print_signer_name || '')
      setCompanyTagline(operational.company_tagline || 'لخدمات رجال الأعمال')
      setContractTerms(operational.contract_terms || '')
      setOps({
        default_daily_km: operational.default_daily_km ?? 200,
        excess_km_rate: operational.excess_km_rate ?? 5,
        currency: operational.currency ?? 'EGP',
        require_handover_signature: operational.require_handover_signature ?? true,
        require_return_signature_always: operational.require_return_signature_always ?? false,
        expense_ask_petty_cash_source: operational.expense_ask_petty_cash_source ?? true,
        owner_dues_counts_from: operational.owner_dues_counts_from || '2026-11-01',
      })
    })
  }, [])

  async function save() {
    if (!can('settings.update') && !isIntegrator) {
      toast.error('لا صلاحية لتعديل الإعدادات.')
      return
    }
    setSaving(true)
    try {
      // أولاً: ثبّت أي قوالب معدَّلة (إقرار/عقد) — كان زر الصفحة يحفظ الشركة فقط فيختفي التعديل عند الرجوع.
      const flush = await templatesRef.current?.flushDirty()
      if (flush && flush.failed > 0) {
        toast.error(`تعذّر حفظ ${flush.failed} قالب — راجع قسم القوالب وأعد المحاولة.`)
        return
      }

      const res = await api<{ data: any; message: string }>('/settings/operational', {
        method: 'PUT',
        json: {
          center_name: centerName,
          print_footer: printFooter,
          logo_path: logoPath || null,
          print_phone: printPhone || null,
          print_address: printAddress || null,
          print_commercial_register: printCr || null,
          print_tax_info: printTax || null,
          print_signer_name: printSigner || null,
          company_tagline: companyTagline || null,
          contract_terms: contractTerms || null,
          operational: ops,
        },
      })
      setData(res.data)
      void refreshUser()
      const tplNote = flush && flush.saved > 0 ? ` · وحُفظ ${flush.saved} قالب` : ''
      toast.success((res.message || 'تم الحفظ.') + tplNote)
    } catch (e) {
      toast.error((e as ApiError).message)
    } finally {
      setSaving(false)
    }
  }

  if (!data) return <SkeletonBlock rows={5} />

  const canEditSettings = can('settings.update') || isIntegrator

  return (
    <div className="rpm-stack">
      <PageHeader
        title="الإعدادات"
        subtitle="إعدادات التشغيل اليومية للمعرض"
        action={canEditSettings ? <Button loading={saving} onClick={() => void save()}>حفظ الكل</Button> : null}
      />

      <section className="rpm-panel">
        <div className="rpm-panel__head"><h3>الشركة</h3></div>
        <div className="rpm-form-grid">
          <TextField label="اسم الشركة" value={centerName} onChange={(e) => setCenterName(e.target.value)} />
        </div>
      </section>

      {canEditSettings ? (
      <section className="rpm-panel">
        <div className="rpm-panel__head"><h3>قالب وبنود العقد والطباعة</h3></div>
        <p className="muted" style={{ marginBlockEnd: '0.75rem' }}>
          بيانات ترويسة عقد الإيجار المطبوع (الشركة · المفوض · السجل). البنود القانونية تُعدَّل من «قوالب العقود والمستندات» أدناه بواسطة من يملك صلاحية تعديل الإعدادات فقط.
        </p>
        <div className="rpm-form-grid">
          <TextField label="اسم الشركة على المطبوعات" value={centerName} onChange={(e) => setCenterName(e.target.value)} />
          <TextField label="الشعار الفرعي تحت اللوجو" value={companyTagline} onChange={(e) => setCompanyTagline(e.target.value)} />
          <TextField label="المفوض بالتوقيع" value={printSigner} onChange={(e) => setPrintSigner(e.target.value)} hint="يظهر في رأس العقد وتوقيع الطرف الأول" />
          <TextField label="هاتف الشركة" value={printPhone} onChange={(e) => setPrintPhone(e.target.value)} />
          <TextField label="عنوان الشركة" value={printAddress} onChange={(e) => setPrintAddress(e.target.value)} />
          <TextField
            label="السجل التجاري"
            value={printCr}
            onChange={(e) => setPrintCr(e.target.value)}
            hint="يظهر تلقائياً في رأس عقد الإيجار والختم على كل العقود"
          />
          <TextField label="البطاقة الضريبية / الرقم الضريبي" value={printTax} onChange={(e) => setPrintTax(e.target.value)} />
          <MediaUpload
            label="شعار الشركة على المطبوعات"
            collection="tenant"
            purpose="logo"
            value={logoPath || null}
            onChange={(path) => setLogoPath(path || '')}
            accept="image"
          />
          <TextAreaField
            label="بنود إضافية اختيارية"
            value={contractTerms}
            onChange={(e) => setContractTerms(e.target.value)}
            hint="نص حر يُلحق بعد البنود في القالب الافتراضي (اختياري)"
          />
          <TextAreaField
            label="ملاحظات التذييل"
            value={printFooter}
            onChange={(e) => setPrintFooter(e.target.value)}
            hint="سطر ختامي على العقد والفاتورة وإقرار استلام السيارة"
          />
        </div>
      </section>
      ) : (
      <section className="rpm-panel">
        <div className="rpm-panel__head"><h3>الطباعة</h3></div>
        <p className="muted" style={{ margin: 0 }}>
          معاينة وطباعة العقود تتم من شاشة العقد. تعديل قوالب المستندات متاح لمن يملك صلاحية تعديل الإعدادات فقط.
        </p>
      </section>
      )}

      {canEditSettings ? (
      <section className="rpm-stack" style={{ gap: '0.75rem' }}>
        <header className="rpm-panel__head" style={{ margin: 0 }}>
          <h3 style={{ margin: 0 }}>قوالب العقود والمستندات</h3>
        </header>
        <DocumentTemplatesPanel ref={templatesRef} />
      </section>
      ) : null}

      <section className="rpm-panel">
        <div className="rpm-panel__head"><h3>التشغيل والعقود</h3></div>
        <div className="rpm-form-grid">
          <NumberField
            label="الكيلومتر اليومي الافتراضي"
            value={String(ops.default_daily_km ?? '')}
            onChange={(e) => setOps({ ...ops, default_daily_km: Number(e.target.value) })}
          />
          <NumberField
            label="سعر الكيلومتر الزائد"
            value={String(ops.excess_km_rate ?? '')}
            onChange={(e) => setOps({ ...ops, excess_km_rate: Number(e.target.value) })}
          />
          <SwitchField
            label="إلزام توقيع التسليم"
            checked={Boolean(ops.require_handover_signature)}
            onChange={(v) => setOps({ ...ops, require_handover_signature: v })}
          />
          <SwitchField
            label="إلزام توقيع الاستلام دائماً"
            checked={Boolean(ops.require_return_signature_always)}
            onChange={(v) => setOps({ ...ops, require_return_signature_always: v })}
          />
          <div style={{ gridColumn: '1 / -1', display: 'grid', gap: '0.25rem' }}>
            <SwitchField
              label="السؤال عند المصروف (من العهدة أم من خارج العهدة)"
              checked={ops.expense_ask_petty_cash_source !== false}
              onChange={(v) => setOps({ ...ops, expense_ask_petty_cash_source: v })}
            />
            <span className="muted" style={{ fontSize: '0.82rem' }}>
              عند إيقاف هذا الإعداد يختفي سؤال مصدر الصرف من شاشة المصروفات ويُسجَّل كل مصروف تلقائياً على عهدة الموظف.
            </span>
          </div>
          <TextField
            label="بداية احتساب مستحقات الملاك"
            type="date"
            value={ops.owner_dues_counts_from || ''}
            onChange={(e) => setOps({ ...ops, owner_dues_counts_from: e.target.value || null })}
            hint="تاريخ تشغيل لمرة واحدة (مش كل سنة). مثال 01/11/2026: الشهور قبله متتحسبش أبداً، ومنه واللي بعده يتراكموا عادي سنة ورا سنة"
          />
        </div>
      </section>
    </div>
  )
}
