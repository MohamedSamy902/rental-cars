import { useState } from 'react'
import { AuthMediaImage } from './AuthMediaImage'
import { MediaLightbox } from './MediaLightbox'
import './VehicleThumb.css'

type Props = {
  url?: string | null
  alt: string
  size?: 'sm' | 'md'
  /** فتح الصورة بحجم كبير عند الضغط (افتراضي: نعم) */
  zoomable?: boolean
}

/** صورة عربية مصغّرة بجانب الاسم في القوائم/التفاصيل. */
export function VehicleThumb({ url, alt, size = 'sm', zoomable = true }: Props) {
  const [open, setOpen] = useState(false)

  if (!url) {
    return <span className={`rpm-vehicle-thumb is-empty size-${size}`} aria-hidden />
  }

  if (!zoomable) {
    return (
      <AuthMediaImage
        src={url}
        alt={alt}
        className={`rpm-vehicle-thumb size-${size}`}
      />
    )
  }

  return (
    <>
      <button
        type="button"
        className={`rpm-vehicle-thumb-btn size-${size}`}
        aria-label={`تكبير صورة ${alt}`}
        onClick={(e) => {
          e.stopPropagation()
          setOpen(true)
        }}
      >
        <AuthMediaImage
          src={url}
          alt={alt}
          className={`rpm-vehicle-thumb size-${size}`}
        />
      </button>
      <MediaLightbox open={open} src={url} alt={alt} onClose={() => setOpen(false)} />
    </>
  )
}
