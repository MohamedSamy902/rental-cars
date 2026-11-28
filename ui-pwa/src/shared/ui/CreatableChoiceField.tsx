import { useMemo, useState } from 'react'
import { Button } from './Button'
import { FieldShell, TextField } from './Field'
import './CreatableChoiceField.css'

type Props = {
  label: string
  value: string
  options: string[]
  onChange: (value: string) => void
  /** يُستدعى عند إضافة خيار جديد ليُدمج في قائمة الأب */
  onOptionAdded?: (value: string) => void
  required?: boolean
  error?: string
  hint?: string
  disabled?: boolean
  addLabel?: string
  addHint?: string
}

export function CreatableChoiceField({
  label,
  value,
  options,
  onChange,
  onOptionAdded,
  required,
  error,
  hint = 'اضغط اختياراً من القائمة، أو أضف خياراً غير موجود',
  disabled,
  addLabel = 'خيار غير موجود في القائمة',
  addHint = 'اكتب الاسم ثم اضغط إضافة',
}: Props) {
  const [draft, setDraft] = useState('')
  const [localExtra, setLocalExtra] = useState<string[]>([])

  const merged = useMemo(() => {
    const set = new Set<string>()
    for (const o of [...options, ...localExtra, value]) {
      const t = o.trim()
      if (t) set.add(t)
    }
    return [...set]
  }, [options, localExtra, value])

  function addCustom() {
    const next = draft.trim()
    if (!next || disabled) return
    if (!merged.includes(next)) {
      setLocalExtra((prev) => [...prev, next])
      onOptionAdded?.(next)
    }
    onChange(next)
    setDraft('')
  }

  return (
    <div className="rpm-creatable-choice">
      <FieldShell label={label} required={required} error={error} hint={hint}>
        <div className="rpm-creatable-choice__chips" role="listbox" aria-label={label} aria-disabled={disabled || undefined}>
          {merged.map((opt) => {
            const active = value === opt
            const isCustom = !options.includes(opt)
            return (
              <button
                key={opt}
                type="button"
                role="option"
                aria-selected={active}
                disabled={disabled}
                className={`rpm-creatable-choice__chip${active ? ' is-active' : ''}${isCustom ? ' is-custom' : ''}`}
                onClick={() => onChange(opt)}
              >
                {opt}
              </button>
            )
          })}
        </div>
      </FieldShell>
      {!disabled ? (
        <div className="rpm-creatable-choice__add">
          <TextField
            label={addLabel}
            value={draft}
            hint={addHint}
            onChange={(e) => setDraft(e.target.value)}
            onKeyDown={(e) => {
              if (e.key === 'Enter') {
                e.preventDefault()
                addCustom()
              }
            }}
          />
          <Button type="button" variant="secondary" disabled={!draft.trim()} onClick={addCustom}>
            إضافة
          </Button>
        </div>
      ) : null}
    </div>
  )
}
