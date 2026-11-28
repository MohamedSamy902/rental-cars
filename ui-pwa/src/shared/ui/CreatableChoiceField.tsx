import { useMemo, useState } from 'react'
import { Button } from './Button'
import { SelectField, type SelectOption } from './SelectField'
import { TextField } from './Field'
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
  hint,
  disabled,
  addLabel = 'خيار غير موجود في القائمة',
  addHint = 'اكتب الاسم ثم اضغط إضافة ليظهر في الاختيارات',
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

  const selectOptions: SelectOption[] = merged.map((o) => ({ value: o, label: o }))

  function addCustom() {
    const next = draft.trim()
    if (!next) return
    if (!merged.includes(next)) {
      setLocalExtra((prev) => [...prev, next])
      onOptionAdded?.(next)
    }
    onChange(next)
    setDraft('')
  }

  return (
    <div className="rpm-creatable-choice">
      <SelectField
        label={label}
        required={required}
        error={error}
        hint={hint}
        disabled={disabled}
        value={value}
        options={selectOptions}
        placeholder="اختر…"
        onChange={(e) => onChange(e.target.value)}
      />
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
