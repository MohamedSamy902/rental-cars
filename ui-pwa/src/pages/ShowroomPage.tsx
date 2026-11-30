import { useEffect, useMemo, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { api, type ApiError } from '@/shared/api/client'
import { useNewContract } from '@/shared/contracts/newContractContext'
import { formatMoney, formatDate } from '@/shared/lib/format'
import { useQueryTab } from '@/shared/lib/useQueryTab'
import { shareVehicleWhatsApp, shareVehicleWhatsAppError } from '@/shared/lib/shareVehicleWhatsApp'
import {
  PageHeader, EmptyState, SkeletonBlock, ErrorState, StatusPill, Button,
  DateField, AuthMediaImage, useToast,
} from '@/shared/ui'
import './pages.css'
import './ShowroomPage.css'

type ShowroomVehicle = {
  id: number
  brand: string
  model: string
  year: number
  category: string
  fuel_type: string
  transmission?: string | null
  color?: string | null
  seats?: number | null
  plate?: string
  daily_rate: number
  half_monthly_rate: number
  monthly_rate: number
  default_deposit: number
  status: string
  available: boolean
  returning_on?: string | null
  primary_photo_url?: string | null
}

const ShowroomPageTabs = ['all', 'available', 'busy'] as const

export function ShowroomPage() {
  const { openNewContract } = useNewContract()
  const toast = useToast()
  const [searchParams, setSearchParams] = useSearchParams()
  const [center, setCenter] = useState('')
  const [rows, setRows] = useState<ShowroomVehicle[]>([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [chip, setChip] = useQueryTab({ allowed: ShowroomPageTabs, defaultValue: 'all' })
  const dateFrom = searchParams.get('from') || ''
  const dateTo = searchParams.get('to') || ''
  const hasPeriod = Boolean(dateFrom || dateTo)

  function patchFilters(patch: Record<string, string | null>) {
    setSearchParams((prev) => {
      const next = new URLSearchParams(prev)
      for (const [key, value] of Object.entries(patch)) {
        if (value == null || value === '') next.delete(key)
        else next.set(key, value)
      }
      return next
    }, { replace: true })
  }

  async function load() {
    setLoading(true)
    setError('')
    try {
      const qs = new URLSearchParams()
      if (dateFrom) qs.set('from', dateFrom)
      if (dateTo) qs.set('to', dateTo)
      const path = qs.toString() ? `/showroom?${qs}` : '/showroom'
      const res = await api<{
        data: {
          center_name?: string
          center_phone?: string
          min_rental_days?: number
          vehicles: ShowroomVehicle[]
        }
      }>(path)
      setCenter(res.data.center_name || 'المعرض')
      setRows(res.data.vehicles || [])
    } catch (e) {
      setError((e as ApiError).message)
    } finally {
      setLoading(false)
    }
  }

  useEffect(() => {
    void load()
    const t = window.setInterval(() => void load(), 30000)
    return () => window.clearInterval(t)
  }, [dateFrom, dateTo])

  const filtered = useMemo(() => {
    if (hasPeriod) return rows
    if (chip === 'available') return rows.filter((v) => v.available)
    if (chip === 'busy') return rows.filter((v) => !v.available)
    return rows
  }, [rows, chip, hasPeriod])

  function shareWhatsApp(v: ShowroomVehicle) {
    void (async () => {
      try {
        await shareVehicleWhatsApp(v.id)
      } catch (e) {
        toast.error(shareVehicleWhatsAppError(e))
      }
    })()
  }

  function bookVehicle(v: ShowroomVehicle) {
    openNewContract({
      vehicleId: v.id,
      startsAt: dateFrom || undefined,
      plannedEndsAt: dateTo || undefined,
    })
  }

  const canBook = (v: ShowroomVehicle) => hasPeriod || v.available

  return (
    <div className="rpm-stack rpm-showroom">
      <PageHeader
        title={center || 'المعرض'}
        subtitle="كتالوج · أسعار · توفر حسب المدة · حجز فوري"
        action={<Button variant="secondary" onClick={() => void load()}>تحديث</Button>}
      />

      <section className="rpm-showroom__filters" aria-label="فلاتر المعرض">
        <div className="rpm-showroom__filter-fields">
          <DateField
            label="من تاريخ"
            value={dateFrom}
            onChange={(e) => patchFilters({ from: e.target.value })}
          />
          <DateField
            label="إلى تاريخ"
            value={dateTo}
            onChange={(e) => patchFilters({ to: e.target.value })}
          />
        </div>
        {hasPeriod ? (
          <div className="rpm-showroom__filter-footer">
            <p className="rpm-showroom__filter-hint muted">
              عربيات بلا حجز في المدة — اضغط حجز فوري وهتتنقل المدة للعقد.
            </p>
            <Button variant="ghost" size="sm" onClick={() => patchFilters({ from: null, to: null })}>
              مسح المدة
            </Button>
          </div>
        ) : (
          <p className="rpm-showroom__filter-hint muted">
            اختَر من/إلى عشان تشوف العربيات الفاضية في المدة دي.
          </p>
        )}
      </section>

      {!hasPeriod ? (
        <div className="rpm-showroom__chips" role="tablist" aria-label="تصفية التوفر">
          {([
            { id: 'all', label: 'الكل' },
            { id: 'available', label: 'متاحة الآن' },
            { id: 'busy', label: 'غير متاحة' },
          ] as const).map((c) => (
            <button
              key={c.id}
              type="button"
              className={`rpm-chip ${chip === c.id ? 'is-active' : ''}`}
              onClick={() => setChip(c.id)}
            >
              {c.label}
            </button>
          ))}
        </div>
      ) : null}

      {loading ? <SkeletonBlock rows={5} /> : null}
      {!loading && error ? <ErrorState title="تعذّر تحميل المعرض" description={error} action={<Button onClick={() => void load()}>إعادة</Button>} /> : null}
      {!loading && !error && filtered.length === 0 ? (
        <EmptyState
          title="لا توجد عربيات مطابقة"
          description={hasPeriod ? 'جرّب مدة تانية أو امسح فلتر التاريخ.' : 'غيّر التصفية أو حدّث القائمة.'}
        />
      ) : null}

      {!loading && !error && filtered.length > 0 ? (
        <div className="rpm-showroom__grid">
          {filtered.map((v) => (
            <article key={v.id} className="rpm-showroom__card">
              <div className="rpm-showroom__hero">
                {v.primary_photo_url ? (
                  <AuthMediaImage
                    src={v.primary_photo_url}
                    alt={`${v.brand} ${v.model}`}
                    className="rpm-showroom__photo"
                  />
                ) : (
                  <div className="rpm-showroom__photo is-empty" aria-hidden>
                    <span>{v.brand.slice(0, 1)}</span>
                  </div>
                )}
                <div className="rpm-showroom__hero-badge">
                  <StatusPill
                    status={canBook(v) ? 'available' : 'rented'}
                    label={
                      hasPeriod
                        ? 'متاحة للمدة'
                        : v.available
                          ? 'متاحة الآن'
                          : v.returning_on
                            ? `تعود ${formatDate(v.returning_on)}`
                            : 'غير متاحة'
                    }
                  />
                </div>
              </div>

              <div className="rpm-showroom__body">
                <div className="rpm-showroom__identity">
                  <span className="rpm-showroom__category">{v.category}</span>
                  <h3>{v.brand} {v.model}</h3>
                  <div className="rpm-showroom__meta">
                    <span>{v.year}</span>
                    {v.plate ? <span className="rpm-showroom__plate">{v.plate}</span> : null}
                  </div>
                </div>

                <ul className="rpm-showroom__specs">
                  <li>{v.fuel_type}</li>
                  {v.transmission ? <li>{v.transmission}</li> : null}
                  {v.color ? <li>{v.color}</li> : null}
                  {v.seats ? <li>{v.seats} مقاعد</li> : null}
                </ul>

                <div className="rpm-showroom__rates" aria-label="الأسعار">
                  <div className="rpm-showroom__rate"><span>يومي</span><strong>{formatMoney(v.daily_rate)}</strong></div>
                  <div className="rpm-showroom__rate"><span>نص شهر</span><strong>{formatMoney(v.half_monthly_rate)}</strong></div>
                  <div className="rpm-showroom__rate"><span>شهري</span><strong>{formatMoney(v.monthly_rate)}</strong></div>
                </div>

                <p className="rpm-showroom__deposit">
                  <span>التأمين النقدي</span>
                  <strong>{formatMoney(v.default_deposit)}</strong>
                </p>

                <div className="rpm-showroom__actions">
                  <Button
                    disabled={!canBook(v)}
                    onClick={() => bookVehicle(v)}
                  >
                    حجز فوري
                  </Button>
                  <Button variant="secondary" onClick={() => shareWhatsApp(v)}>واتساب</Button>
                </div>
              </div>
            </article>
          ))}
        </div>
      ) : null}
    </div>
  )
}
