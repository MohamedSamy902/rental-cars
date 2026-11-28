import { AuthMediaImage } from './AuthMediaImage'
import './VehicleThumb.css'

type Props = {
  url?: string | null
  alt: string
  size?: 'sm' | 'md'
}

/** صورة عربية مصغّرة بجانب الاسم في القوائم/التفاصيل. */
export function VehicleThumb({ url, alt, size = 'sm' }: Props) {
  if (!url) {
    return <span className={`rpm-vehicle-thumb is-empty size-${size}`} aria-hidden />
  }
  return (
    <AuthMediaImage
      src={url}
      alt={alt}
      className={`rpm-vehicle-thumb size-${size}`}
    />
  )
}
