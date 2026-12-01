import { useEffect, useId, useRef, useState } from 'react'
import { api, apiUpload, type ApiError } from '@/shared/api/client'
import { heicToJpeg, isHeicFile } from '@/shared/lib/heicConvert'
import {
  acceptForKind,
  DEFAULT_MEDIA_LIMITS,
  getMediaLimits,
  maxMbForFile,
  type MediaLimits,
} from '@/shared/lib/mediaLimits'
import { AuthMediaImage } from './AuthMediaImage'
import { FieldShell } from './Field'
import './MultiImageUpload.css'

export type MultiImageItem = {
  id: number
  path: string
  original_name?: string
  purpose?: string | null
  url?: string
}

type AcceptKind = 'image' | 'both'

type Props = {
  label: string
  value: MultiImageItem[]
  onChange: (items: MultiImageItem[]) => void
  collection?: string
  /** غرض ثابت لكل الملفات (مثل ticket للمخالفات). إن غاب: الأولى primary والباقي photo. */
  purpose?: string
  /** إن وُجدت عربية: تُربط الصور فوراً */
  attachableType?: string
  attachableId?: number
  accept?: AcceptKind
  max?: number
  /** إخفاء شارة «أساسية» (مناسب للمخالفات) */
  showPrimaryBadge?: boolean
  required?: boolean
  error?: string
  hint?: string
  disabled?: boolean
}

async function prepareUploadFile(file: File): Promise<File> {
  if (!isHeicFile(file)) return file
  try {
    return await heicToJpeg(file)
  } catch {
    return file
  }
}

/** رفع عدة صور/ملفات مع اختيار متعدد من المعرض ومعاينة شبكة وإزالة فردية. */
export function MultiImageUpload({
  label,
  value,
  onChange,
  collection = 'vehicle_photos',
  purpose,
  attachableType,
  attachableId,
  accept = 'image',
  max = 12,
  showPrimaryBadge = true,
  required,
  error,
  hint,
  disabled,
}: Props) {
  const inputId = useId()
  const galleryRef = useRef<HTMLInputElement>(null)
  const cameraRef = useRef<HTMLInputElement>(null)
  const [uploading, setUploading] = useState(false)
  const [localError, setLocalError] = useState<string | null>(null)
  const [limits, setLimits] = useState<MediaLimits>(DEFAULT_MEDIA_LIMITS)

  useEffect(() => {
    let cancelled = false
    void getMediaLimits().then((l) => {
      if (!cancelled) setLimits(l)
    })
    return () => {
      cancelled = true
    }
  }, [])

  async function onPick(files: FileList | null) {
    if (!files?.length || disabled) return
    setLocalError(null)
    const room = Math.max(0, max - value.length)
    if (room <= 0) {
      setLocalError(`الحد الأقصى ${max} ملفات`)
      return
    }

    const liveLimits = await getMediaLimits()
    setLimits(liveLimits)
    const picked = Array.from(files).slice(0, room)
    setUploading(true)
    const next = [...value]
    try {
      for (let i = 0; i < picked.length; i += 1) {
        const file = picked[i]
        const maxMb = maxMbForFile(liveLimits, file, accept)
        if (file.size > maxMb * 1024 * 1024) {
          setLocalError(`«${file.name || 'ملف'}» أكبر من ${maxMb} ميجا`)
          break
        }
        const uploadFile = await prepareUploadFile(file)
        const fd = new FormData()
        fd.append('file', uploadFile)
        fd.append('collection', collection)
        const itemPurpose = purpose || (next.length === 0 ? 'primary' : 'photo')
        fd.append('purpose', itemPurpose)
        if (attachableType) fd.append('attachable_type', attachableType)
        if (attachableId) fd.append('attachable_id', String(attachableId))

        const res = await apiUpload<{
          data: {
            id: number
            original_name: string
            purpose?: string | null
            url?: string
          }
        }>('/media', fd)
        const media = res.data
        next.push({
          id: media.id,
          path: `/media/${media.id}/file`,
          original_name: media.original_name,
          purpose: media.purpose || itemPurpose,
          url: media.url,
        })
      }
      onChange(next)
    } catch (e) {
      setLocalError((e as ApiError).message || 'فشل رفع الملفات')
      if (next.length !== value.length) onChange(next)
    } finally {
      setUploading(false)
      if (galleryRef.current) galleryRef.current.value = ''
      if (cameraRef.current) cameraRef.current.value = ''
    }
  }

  async function removeAt(index: number) {
    const item = value[index]
    if (!item) return
    setLocalError(null)
    try {
      await api(`/media/${item.id}`, { method: 'DELETE' })
    } catch {
      /* إن فشل الحذف نُزيل من القائمة محلياً؛ الربط يُصحَّح عند الحفظ */
    }
    const next = value.filter((_, i) => i !== index).map((p, i) => ({
      ...p,
      purpose: purpose
        ? (p.purpose || purpose)
        : (i === 0 ? 'primary' : (p.purpose === 'primary' ? 'photo' : p.purpose)),
    }))
    onChange(next)
  }

  const showError = error || localError || undefined
  const acceptAttr = acceptForKind(limits, accept)
  const atCap = value.length >= max
  const phpWarn = typeof limits.php_upload_max_mb === 'number'
    && limits.php_upload_max_mb > 0
    && limits.php_upload_max_mb < (limits.image_max_mb || 400)
  const resolvedHint = disabled
    ? undefined
    : (hint
      ?? (accept === 'both'
        ? `يمكن رفع حتى ${max} صور أو فيديو دفعة واحدة من المعرض · أو الكاميرا`
        : `يمكن رفع حتى ${max} صور · من المعرض أو الكاميرا · الأولى تُعرض جنب اللوحة`))
  const phpHint = phpWarn
    ? `تنبيه: حد السيرفر الحالي ${limits.php_upload_max_mb} ميجا — أقل من حد التطبيق. قد تفشل صور الآيفون الكبيرة.`
    : undefined

  return (
    <FieldShell
      label={label}
      required={required}
      error={showError}
      hint={[resolvedHint, phpHint].filter(Boolean).join(' · ') || undefined}
      htmlFor={disabled ? undefined : inputId}
    >
      <div className={`rpm-multi-img ${disabled ? 'is-disabled' : ''} ${uploading ? 'is-uploading' : ''}`}>
        {value.length > 0 ? (
          <ul className="rpm-multi-img__grid" aria-label={label}>
            {value.map((item, index) => (
              <li key={item.id} className="rpm-multi-img__card">
                <AuthMediaImage
                  src={item.url || item.path}
                  alt={item.original_name || `ملف ${index + 1}`}
                  className="rpm-multi-img__thumb"
                />
                {showPrimaryBadge && index === 0 ? <span className="rpm-multi-img__badge">أساسية</span> : null}
                {!disabled ? (
                  <button
                    type="button"
                    className="rpm-multi-img__remove"
                    aria-label={`إزالة ${item.original_name || `ملف ${index + 1}`}`}
                    onClick={() => void removeAt(index)}
                  >
                    إزالة
                  </button>
                ) : null}
              </li>
            ))}
          </ul>
        ) : (
          <div className="rpm-multi-img__empty" aria-hidden>
            لا ملفات بعد — ارفع صورة أو أكثر من المعرض
          </div>
        )}
        {!disabled ? (
          <div className="rpm-multi-img__actions">
            <input
              ref={galleryRef}
              id={inputId}
              type="file"
              accept={acceptAttr}
              multiple
              disabled={uploading || atCap}
              className="rpm-multi-img__input"
              onChange={(e) => void onPick(e.target.files)}
            />
            <input
              ref={cameraRef}
              type="file"
              accept={acceptAttr}
              capture="environment"
              disabled={uploading || atCap}
              className="rpm-multi-img__input"
              onChange={(e) => void onPick(e.target.files)}
            />
            <button
              type="button"
              className="rpm-multi-img__btn"
              disabled={uploading || atCap}
              onClick={() => galleryRef.current?.click()}
            >
              {uploading ? 'جارٍ الرفع…' : value.length ? 'إضافة من المعرض' : 'من المعرض'}
            </button>
            <button
              type="button"
              className="rpm-multi-img__btn"
              disabled={uploading || atCap}
              onClick={() => cameraRef.current?.click()}
            >
              كاميرا
            </button>
            {value.length > 0 ? (
              <span className="rpm-multi-img__count">{value.length} / {max}</span>
            ) : null}
          </div>
        ) : null}
        {uploading ? (
          <p className="rpm-multi-img__progress" role="status" aria-live="polite">جارٍ الرفع…</p>
        ) : null}
      </div>
    </FieldShell>
  )
}
