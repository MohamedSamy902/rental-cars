import { useState } from 'react'
import { AuthMediaImage } from './AuthMediaImage'
import { MediaLightbox } from './MediaLightbox'
import './VehicleListPhoto.css'

type Props = {
  url?: string | null
  alt: string
  /** تكبير الصورة عند الضغط (افتراضي: لا) */
  zoomable?: boolean
}

/** صورة العربية كعمود مستقل في الجداول وكصورة جانبية بطول كارت الموبايل (الأسطول · العقود). */
export function VehicleListPhoto({ url, alt, zoomable = false }: Props) {
  const [open, setOpen] = useState(false)

  if (!url) {
    return <span className="rpm-list-photo is-empty" aria-hidden />
  }

  if (!zoomable) {
    return <AuthMediaImage src={url} alt={alt} className="rpm-list-photo" />
  }

  return (
    <>
      <button
        type="button"
        className="rpm-list-photo-btn"
        aria-label={`تكبير صورة ${alt}`}
        onClick={(e) => {
          e.stopPropagation()
          setOpen(true)
        }}
      >
        <AuthMediaImage src={url} alt={alt} className="rpm-list-photo" />
      </button>
      <MediaLightbox open={open} src={url} alt={alt} onClose={() => setOpen(false)} />
    </>
  )
}
