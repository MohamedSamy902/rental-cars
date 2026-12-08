import { useCallback, useEffect, useState } from 'react'
import { Navigate } from 'react-router-dom'
import { api, type ApiError } from '@/shared/api/client'
import { useAuth } from '@/shared/auth/AuthContext'
import { formatMoney } from '@/shared/lib/format'
import { PageHeader, Button, TextField, SwitchField, SelectField, useToast, SkeletonBlock, EmptyState } from '@/shared/ui'
import './pages.css'

type Flags = Record<string, boolean>

type AutoLateRow = {
  contract_id: number
  number: string
  old_final_total: number
  new_final_total: number
  removed_auto_late_fee: number
  days_deflated: boolean
  delta_final: number
}

const FLAG_LABELS: Record<string, string> = {
  inventory: 'المخزون',
  petty_cash: 'العهدة',
  showroom: 'وضع المعرض',
  department_notice: 'إخطار القسم',
  chat: 'المحادثة',
  hr: 'الموارد البشرية',
}

const CONFIRM_PHRASE = 'تصحيح التأخير التلقائي'

export function IntegratorPage() {
  const { isIntegrator } = useAuth()
  const toast = useToast()
  const [loading, setLoading] = useState(true)
  const [saving, setSaving] = useState(false)
  const [centerName, setCenterName] = useState('')
  const [printFooter, setPrintFooter] = useState('')
  const [multiBranch, setMultiBranch] = useState(false)
  const [brand, setBrand] = useState('#0D9488')
  const [flags, setFlags] = useState<Flags>({})

  const [lateRows, setLateRows] = useState<AutoLateRow[]>([])
  const [lateMeta, setLateMeta] = useState({ count: 0, total_delta: 0 })
  const [lateLoading, setLateLoading] = useState(false)
  const [lateApplying, setLateApplying] = useState(false)
  const [lateSurplus, setLateSurplus] = useState<'credit' | 'refund'>('credit')
  const [lateConfirm, setLateConfirm] = useState('')

  const loadLateCandidates = useCallback(async () => {
    setLateLoading(true)
    try {
      const res = await api<{ data: AutoLateRow[]; meta: { count: number; total_delta: number } }>(
        '/contracts/auto-late-corrections',
      )
      setLateRows(res.data || [])
      setLateMeta({
        count: res.meta?.count ?? (res.data?.length || 0),
        total_delta: res.meta?.total_delta ?? 0,
      })
    } catch (e) {
      toast.error((e as ApiError).message || 'تعذّر تحميل مرشحي التصحيح.')
    } finally {
      setLateLoading(false)
    }
  }, [toast])

  useEffect(() => {
    if (!isIntegrator) return
    api<{ data: any }>('/settings/tenant')
      .then((r) => {
        setCenterName(r.data?.center_name || '')
        setPrintFooter(r.data?.print_footer || '')
        setMultiBranch(Boolean(r.data?.multi_branch))
        setBrand(r.data?.colors?.brand || '#0D9488')
        const incoming = { ...(r.data?.feature_flags || {}) } as Flags
        delete incoming.evaluations
        setFlags({
          inventory: true,
          petty_cash: true,
          showroom: true,
          department_notice: true,
          chat: true,
          hr: true,
          ...incoming,
        })
      })
      .finally(() => setLoading(false))
    void loadLateCandidates()
  }, [isIntegrator, loadLateCandidates])

  if (!isIntegrator) return <Navigate to="/settings" replace />

  async function save() {
    setSaving(true)
    try {
      await api('/integrator/tenant', {
        method: 'PUT',
        json: {
          center_name: centerName,
          print_footer: printFooter,
          multi_branch: multiBranch,
          colors: { brand },
          feature_flags: flags,
        },
      })
      toast.success('تم حفظ إعدادات المُدمج.')
    } catch (e) {
      toast.error((e as ApiError).message)
    } finally {
      setSaving(false)
    }
  }

  async function applyLateCorrections() {
    if (lateConfirm.trim() !== CONFIRM_PHRASE) {
      toast.error(`اكتب للتأكيد: ${CONFIRM_PHRASE}`)
      return
    }
    if (lateRows.length === 0) {
      toast.error('لا مرشحين للتطبيق.')
      return
    }
    setLateApplying(true)
    try {
      const res = await api<{
        message?: string
        data: { applied: AutoLateRow[]; failed: { number: string; message: string }[] }
      }>('/contracts/auto-late-corrections/apply', {
        method: 'POST',
        json: {
          confirm: CONFIRM_PHRASE,
          surplus_action: lateSurplus,
        },
      })
      const applied = res.data?.applied?.length ?? 0
      const failed = res.data?.failed?.length ?? 0
      toast.success(res.message || `تم تصحيح ${applied} عقداً.`)
      if (failed > 0) {
        toast.error(`فشل ${failed} عقداً — راجع السجل.`)
      }
      setLateConfirm('')
      await loadLateCandidates()
    } catch (e) {
      toast.error((e as ApiError).message || 'تعذّر التطبيق الجماعي.')
    } finally {
      setLateApplying(false)
    }
  }

  if (loading) return <SkeletonBlock rows={6} />

  return (
    <div className="rpm-stack">
      <PageHeader
        title="لوحة المُدمج"
        subtitle="خاصة بمقدّم النظام فقط — فيتشر فلاج · ألوان · تعدد فروع · هوية الشركة · تصحيحات جماعية"
        action={<Button loading={saving} onClick={() => void save()}>حفظ</Button>}
      />
      <section className="rpm-panel">
        <div className="rpm-panel__head"><h3>هوية الشركة</h3></div>
        <div className="rpm-form-grid">
          <TextField label="اسم الشركة" value={centerName} onChange={(e) => setCenterName(e.target.value)} />
          <TextField label="تذييل الطباعة" value={printFooter} onChange={(e) => setPrintFooter(e.target.value)} />
          <TextField label="لون العلامة" type="color" value={brand} onChange={(e) => setBrand(e.target.value)} />
          <SwitchField label="تعدد الفروع" checked={multiBranch} onChange={setMultiBranch} />
        </div>
      </section>
      <section className="rpm-panel">
        <div className="rpm-panel__head"><h3>فيتشر فلاج الوحدات</h3></div>
        <div className="rpm-form-grid">
          {Object.keys(FLAG_LABELS).map((key) => (
            <SwitchField
              key={key}
              label={FLAG_LABELS[key]}
              checked={Boolean(flags[key])}
              onChange={(v) => setFlags((f) => ({ ...f, [key]: v }))}
            />
          ))}
        </div>
      </section>

      <section className="rpm-panel">
        <div className="rpm-panel__head">
          <h3>تصحيح التأخير التلقائي (كل العقود المكتملة)</h3>
          <Button variant="secondary" size="sm" disabled={lateLoading || lateApplying} onClick={() => void loadLateCandidates()}>
            {lateLoading ? 'جارٍ التحديث…' : 'تحديث القائمة'}
          </Button>
        </div>
        <p className="muted" style={{ marginBlockStart: 0 }}>
          يزيل رسوم التأخير التلقائية القديمة (أيام × سعر يومي) ويخفّض أيام الإيجار المُضخَّمة على كل العقود المطابقة — قيود تعويضية بلا مسح قيد الإقفال (ك٫١). يمكن أيضاً من تفاصيل عقد واحد أو عبر:
          {' '}
          <code>php artisan contracts:correct-auto-late-closes --dry-run</code>
        </p>
        {lateLoading && lateRows.length === 0 ? (
          <SkeletonBlock rows={3} />
        ) : lateRows.length === 0 ? (
          <EmptyState title="لا عقود مطابقة" description="لا مكتملات بنمط تأخير تلقائي يحتاج تصحيحاً." />
        ) : (
          <>
            <p>
              <strong>{lateMeta.count}</strong>
              {' '}
              عقداً · إجمالي التخفيض
              {' '}
              <strong>{formatMoney(lateMeta.total_delta)}</strong>
            </p>
            <div className="rpm-dense-list" style={{ maxBlockSize: '20rem', overflow: 'auto', marginBlockEnd: '1rem' }}>
              {lateRows.map((r) => (
                <div key={r.contract_id} className="rpm-dense-row">
                  <div>
                    <strong>{r.number}</strong>
                    <p className="muted">
                      {formatMoney(r.old_final_total)}
                      {' → '}
                      {formatMoney(r.new_final_total)}
                      {r.removed_auto_late_fee > 0 ? ` · رسوم تُزال ${formatMoney(r.removed_auto_late_fee)}` : ''}
                      {r.days_deflated ? ' · أيام خُفّضت' : ''}
                    </p>
                  </div>
                </div>
              ))}
            </div>
            <div className="rpm-form-grid">
              <SelectField
                label="تسوية فائض المدفوع"
                value={lateSurplus}
                onChange={(e) => setLateSurplus(e.target.value === 'refund' ? 'refund' : 'credit')}
                options={[
                  { value: 'credit', label: 'رصيد دائن للعميل' },
                  { value: 'refund', label: 'رد نقدي للعميل الآن' },
                ]}
              />
              <TextField
                label={`اكتب للتأكيد: ${CONFIRM_PHRASE}`}
                value={lateConfirm}
                onChange={(e) => setLateConfirm(e.target.value)}
              />
            </div>
            <div className="rpm-actions-row" style={{ marginBlockStart: '0.75rem' }}>
              <Button
                disabled={lateApplying || lateConfirm.trim() !== CONFIRM_PHRASE}
                onClick={() => void applyLateCorrections()}
              >
                {lateApplying ? 'جارٍ التطبيق…' : `تطبيق على ${lateMeta.count} عقداً`}
              </Button>
            </div>
          </>
        )}
      </section>
    </div>
  )
}
