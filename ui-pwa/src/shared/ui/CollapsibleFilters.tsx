import { useEffect, useId, useState, type ReactNode } from 'react'
import { Button } from './Button'
import './CollapsibleFilters.css'

type Props = {
  /** عنوان الشريط المطوي */
  label?: string
  /** عدد الفلاتر النشطة (يظهر كشارة) */
  activeCount?: number
  /** يفتح تلقائياً لو فيه فلاتر نشطة */
  forceOpen?: boolean
  /** مسح كل الفلاتر */
  onClear?: () => void
  clearLabel?: string
  children: ReactNode
  className?: string
  /** تلميح تحت الحقول عند الفتح */
  hint?: ReactNode
}

/** شريط فلاتر متقدّمة: مطوي افتراضياً، يتفتح عند الحاجة. */
export function CollapsibleFilters({
  label = 'فلاتر إضافية',
  activeCount = 0,
  forceOpen = false,
  onClear,
  clearLabel = 'مسح الفلاتر',
  children,
  className,
  hint,
}: Props) {
  const panelId = useId()
  const [open, setOpen] = useState(forceOpen || activeCount > 0)

  useEffect(() => {
    if (forceOpen || activeCount > 0) setOpen(true)
  }, [forceOpen, activeCount])

  return (
    <section
      className={['rpm-collapsible-filters', open ? 'is-open' : '', className].filter(Boolean).join(' ')}
      aria-label={label}
    >
      <div className="rpm-collapsible-filters__bar">
        <button
          type="button"
          className="rpm-collapsible-filters__toggle"
          aria-expanded={open}
          aria-controls={panelId}
          onClick={() => setOpen((v) => !v)}
        >
          <span className="rpm-collapsible-filters__title">{label}</span>
          {activeCount > 0 ? (
            <span className="rpm-collapsible-filters__count" aria-label={`${activeCount} فلتر نشط`}>
              {activeCount}
            </span>
          ) : null}
          <span className="rpm-collapsible-filters__chevron" aria-hidden>
            {open ? '▴' : '▾'}
          </span>
        </button>
        {activeCount > 0 && onClear ? (
          <Button
            type="button"
            variant="ghost"
            size="sm"
            onClick={onClear}
          >
            {clearLabel}
          </Button>
        ) : null}
      </div>

      {open ? (
        <div id={panelId} className="rpm-collapsible-filters__panel">
          <div className="rpm-collapsible-filters__fields">
            {children}
          </div>
          {hint ? <div className="rpm-collapsible-filters__hint muted">{hint}</div> : null}
        </div>
      ) : null}
    </section>
  )
}
