import { formatNumber } from '@/shared/lib/format'

export const HANDOVER_BASIS = 'handover_24h'

export type ReturnTimingState = 'early' | 'late' | 'on_time'

export type ReturnTiming = {
  state: ReturnTimingState
  /** عدد أيام التأخير المبدوءة (كل ٢٤ ساعة يوم) — صفر إن لم يتأخر */
  lateStartedDays: number
  /** مدة الفرق مكتوبة بالعربية (مثال: يوم و3 ساعات) */
  label: string
}

/** أيام الاستخدام المبدوءة (كل ٢٤ ساعة يوم) من البداية حتى الآن/وقت الاستلام — سقفها أيام الحجز. */
export function startedUsageDays(
  startsAt: string,
  bookedDays: number,
  plannedEndsAt?: string | null,
  returnedAt: string | Date | null | undefined = null,
): number {
  const booked = Math.max(1, Math.floor(Number(bookedDays) || 1))
  const start = new Date(startsAt).getTime()
  const at = (returnedAt ? new Date(returnedAt) : new Date()).getTime()
  if (!Number.isFinite(start) || !Number.isFinite(at) || at <= start) return Math.min(booked, 1)
  if (plannedEndsAt) {
    const planned = new Date(plannedEndsAt).getTime()
    if (Number.isFinite(planned) && at > planned) return booked
  }
  return Math.min(booked, Math.max(1, Math.ceil((at - start) / 86_400_000)))
}

export function isHandoverBasis(basis?: string | null): boolean {
  return basis === HANDOVER_BASIS
}

/** مدة نصية من ميلي ثانية: «يومان و3 ساعات» / «5 ساعات» / «20 دقيقة». */
export function describeDuration(ms: number): string {
  const totalMinutes = Math.max(0, Math.floor(ms / 60000))
  const days = Math.floor(totalMinutes / 1440)
  const hours = Math.floor((totalMinutes % 1440) / 60)
  const minutes = totalMinutes % 60
  const dayText = days === 1 ? 'يوم' : days === 2 ? 'يومان' : `${formatNumber(days)} أيام`
  const hourText = hours === 1 ? 'ساعة' : hours === 2 ? 'ساعتان' : hours <= 10 ? `${formatNumber(hours)} ساعات` : `${formatNumber(hours)} ساعة`
  const minuteText = minutes === 1 ? 'دقيقة' : minutes === 2 ? 'دقيقتان' : minutes <= 10 ? `${formatNumber(minutes)} دقائق` : `${formatNumber(minutes)} دقيقة`
  if (days > 0 && hours > 0) return `${dayText} و${hourText}`
  if (days > 0) return dayText
  if (hours > 0) return minutes > 0 && hours < 24 ? `${hourText} و${minuteText}` : hourText
  return minuteText
}

/** مقارنة وقت الاستلام (الفعلي أو الآن) بالنهاية المخططة — نفس حدّ الباك (أي زيادة = متأخر، بلا مهلة ٦٠ث). */
export function returnTiming(plannedEndsAt: string, returnedAt: string | Date | null | undefined): ReturnTiming | null {
  const planned = new Date(plannedEndsAt).getTime()
  const at = (returnedAt ? new Date(returnedAt) : new Date()).getTime()
  if (!Number.isFinite(planned) || !Number.isFinite(at)) return null
  const diff = at - planned
  if (diff === 0) return { state: 'on_time', lateStartedDays: 0, label: 'في الموعد' }
  if (diff < 0) return { state: 'early', lateStartedDays: 0, label: describeDuration(-diff) }
  return { state: 'late', lateStartedDays: Math.max(1, Math.ceil(diff / 86_400_000)), label: describeDuration(diff) }
}
