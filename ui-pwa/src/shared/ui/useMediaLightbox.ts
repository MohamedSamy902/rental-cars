import { useCallback, useState } from 'react'

/** حالة بسيطة لفتح صورة ميديا في الـ lightbox. */
export function useMediaLightbox() {
  const [src, setSrc] = useState<string | null>(null)
  const [alt, setAlt] = useState('معاينة الصورة')

  const open = useCallback((nextSrc: string, nextAlt = 'معاينة الصورة') => {
    if (!nextSrc) return
    setSrc(nextSrc)
    setAlt(nextAlt)
  }, [])

  const close = useCallback(() => {
    setSrc(null)
  }, [])

  return {
    open,
    close,
    src,
    alt,
    isOpen: Boolean(src),
  }
}
