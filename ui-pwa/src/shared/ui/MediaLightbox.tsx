import { useEffect } from 'react'
import { createPortal } from 'react-dom'
import { AnimatePresence, motion } from 'framer-motion'
import { AuthMediaImage } from './AuthMediaImage'
import { IconClose } from './Icons'
import './MediaLightbox.css'

type Props = {
  open: boolean
  src: string | null
  alt?: string
  onClose: () => void
}

/** عرض صورة ميديا محمية بحجم كبير (إغلاق بالخلفية / زر / Escape). */
export function MediaLightbox({ open, src, alt = 'معاينة الصورة', onClose }: Props) {
  useEffect(() => {
    if (!open) return undefined
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') onClose()
    }
    const prev = document.body.style.overflow
    document.body.style.overflow = 'hidden'
    window.addEventListener('keydown', onKey)
    return () => {
      document.body.style.overflow = prev
      window.removeEventListener('keydown', onKey)
    }
  }, [open, onClose])

  return createPortal(
    <AnimatePresence>
      {open && src ? (
        <motion.div
          key="rpm-media-lightbox"
          className="rpm-lightbox"
          role="dialog"
          aria-modal="true"
          aria-label={alt}
          initial={{ opacity: 0 }}
          animate={{ opacity: 1 }}
          exit={{ opacity: 0 }}
          transition={{ duration: 0.18 }}
          onClick={(e) => {
            e.stopPropagation()
            onClose()
          }}
        >
          <button
            type="button"
            className="rpm-lightbox__close"
            aria-label="إغلاق"
            onClick={(e) => {
              e.stopPropagation()
              onClose()
            }}
          >
            <IconClose size={22} />
          </button>
          <motion.div
            className="rpm-lightbox__frame"
            initial={{ scale: 0.94, opacity: 0.7 }}
            animate={{ scale: 1, opacity: 1 }}
            exit={{ scale: 0.96, opacity: 0 }}
            transition={{ type: 'spring', stiffness: 380, damping: 28 }}
            onClick={(e) => e.stopPropagation()}
          >
            <AuthMediaImage src={src} alt={alt} className="rpm-lightbox__img" />
          </motion.div>
          <p className="rpm-lightbox__hint">اضغط خارج الصورة أو Esc للإغلاق</p>
        </motion.div>
      ) : null}
    </AnimatePresence>,
    document.body,
  )
}
