import type { Contract } from './contractModel'

/**
 * تقدير الإجمالي النهائي عند الاستلام بنفس معادلة الباك
 * (إيجار − خصم + باقة كم مسبقة إن لم يُرسل إجمالي زيادة يدوي + زيادة + أضرار + تأمين تشغيل + رسوم أخرى + رسوم تأخير + تسليم).
 */
export function estimateReturnFinalTotal(input: {
  selected: Pick<
    Contract,
    | 'discount'
    | 'prepaid_excess_km_amount'
    | 'frozen_operating_insurance_fee'
    | 'other_fees'
    | 'delivery_service_fee'
  >
  /** إيجار المدة النهائي المكتوب (أو المعبّأ) */
  periodRent: number
  lateFee: number
  excessKmAmount: number
  damageFee: number
  /** إن true: excess_km_amount إجمالي يدوي ولا تُضاف الباقة المسبقة */
  hasManualExcessTotal: boolean
}): number {
  const rent = Math.max(0, Math.round(input.periodRent || 0))
  const discount = Math.max(0, Math.round(Number(input.selected.discount || 0)))
  const prepaid = input.hasManualExcessTotal
    ? 0
    : Math.max(0, Math.round(Number(input.selected.prepaid_excess_km_amount || 0)))
  const excess = Math.max(0, Math.round(input.excessKmAmount || 0))
  const damage = Math.max(0, Math.round(input.damageFee || 0))
  const operating = Math.max(0, Math.round(Number(input.selected.frozen_operating_insurance_fee || 0)))
  const other = Math.max(0, Math.round(Number(input.selected.other_fees || 0)))
  const late = Math.max(0, Math.round(input.lateFee || 0))
  const delivery = Math.max(0, Math.round(Number(input.selected.delivery_service_fee || 0)))

  return Math.max(0, rent - discount + prepaid + excess + damage + operating + other + late + delivery)
}
