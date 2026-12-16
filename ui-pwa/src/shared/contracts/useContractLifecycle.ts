import { useState } from 'react'
import { api, type ApiError } from '@/shared/api/client'
import { useToast } from '@/shared/ui'
import { type ActionKind, type Contract, type VehicleOption } from './contractModel'
import { estimateReturnFinalTotal } from './returnClosePreview'
import { estimatePeriodRentWithBasis, resolveBasisAfterExtension } from './extendPricing'

const emptyForm = {
  odometer_out: '', odometer_in: '', damage_fee: '', excess_km_amount: '', late_fee_amount: '', period_rent_amount: '', reason: '', planned_ends_at: '',
  extension_days: '', period_rent: '',
  replacement_vehicle_id: '', method: 'cash', receipt_number: '',
  notes: '', damage_position: '', damage_description: '',
  damage_photo_path: '', deduct_amount: '', deduct_reason: '',
  payment_amount: '', payment_method: 'cash', balance_due_on: '',
  // افتراضي: المتبقي لسه على العميل — مش «استلمته» عشان ما يتسجّلش تحصيل بالغلط
  remaining_collected: '0', remaining_payment_method: 'cash',
  surplus_action: 'refund', surplus_payment_method: 'cash',
}

export function useContractLifecycle(onMutated?: () => void) {
  const toast = useToast()
  const [action, setAction] = useState<ActionKind>(null)
  const [selected, setSelected] = useState<Contract | null>(null)
  const [vehicles, setVehicles] = useState<VehicleOption[]>([])
  const [saving, setSaving] = useState(false)
  const [actionForm, setActionForm] = useState(emptyForm)

  async function openAction(kind: ActionKind, contract: Contract) {
    setSelected(contract)
    setAction(kind)
    setActionForm({
      ...emptyForm,
      odometer_out: String(contract.vehicle?.odometer ?? contract.odometer_out ?? ''),
      odometer_in: String(contract.odometer_out ?? contract.vehicle?.odometer ?? ''),
      receipt_number: `R-${contract.number}`,
      balance_due_on: contract.balance_due_on
        ? String(contract.balance_due_on).slice(0, 10)
        : '',
    })
    if (kind === 'swap' || kind === 'extend') {
      const v = await api<{ data: VehicleOption[] }>('/vehicles?per_page=100')
      setVehicles(v.data)
    }
    if (
      kind === 'return'
      || kind === 'swap'
      || kind === 'collect'
      || kind === 'extend'
      || (kind === 'handover' && (contract.ledger?.balance === undefined))
    ) {
      try {
        const dossier = await api<{ data: Contract }>(`/contracts/${contract.id}`)
        const merged = {
          ...contract,
          ...dossier.data,
          open_violations: dossier.data.open_violations ?? contract.open_violations ?? [],
          open_violations_total: dossier.data.open_violations_total
            ?? dossier.data.ledger?.violations_due
            ?? contract.open_violations_total
            ?? 0,
          open_violations_count: dossier.data.open_violations?.length
            ?? contract.open_violations_count
            ?? 0,
        }
        setSelected(merged)
        if (merged.balance_due_on) {
          setActionForm((prev) => ({
            ...prev,
            balance_due_on: prev.balance_due_on || String(merged.balance_due_on).slice(0, 10),
          }))
        }
      } catch {
        /* الشيت يعمل ببيانات القائمة إن وُجدت */
      }
    }
  }

  function closeAction() {
    setAction(null)
    setSelected(null)
  }

  async function approve(id: number) {
    try {
      await api(`/contracts/${id}/approve`, { method: 'POST' })
      toast.success('تمّت موافقة الإدارة وتثبيت الأسعار.')
      onMutated?.()
    } catch (e) {
      toast.error((e as ApiError).message)
    }
  }

  /** سوبر أدمن فقط — حذف ناعم للعقد وكل الماليات/المخالفات/الصيانة المرتبطة. */
  async function softDelete(id: number): Promise<boolean> {
    const ok1 = window.confirm(
      'حذف هذا العقد؟ سيُخفى العقد مع المدفوعات والقيود والتأمين والمخالفات والفحوصات والصيانة المرتبطة. لا يمكن التراجع من الواجهة.',
    )
    if (!ok1) return false
    const ok2 = window.confirm('تأكيد نهائي: حذف العقد وكل ما يخصه؟')
    if (!ok2) return false
    try {
      await api(`/contracts/${id}`, { method: 'DELETE' })
      toast.success('تم حذف العقد وما يخصه.')
      onMutated?.()
      return true
    } catch (e) {
      toast.error((e as ApiError).message)
      return false
    }
  }

  async function softPurgeAll(): Promise<boolean> {
    const ok1 = window.confirm(
      'مسح كل العقود ناعماً مع الماليات والمخالفات، وحذف أوامر الشغل/الصيانة المتبقية؟ هذا للسوبر أدمن فقط.',
    )
    if (!ok1) return false
    const typed = window.prompt('اكتب بالضبط: حذف الكل')
    if (typed !== 'حذف الكل') {
      toast.error('لم يُكتب التأكيد المطلوب.')
      return false
    }
    try {
      await api('/contracts/soft-purge-all', { method: 'POST', json: { confirm: 'حذف الكل' } })
      toast.success('تم الحذف الناعم لكل العقود والصيانات.')
      onMutated?.()
      return true
    } catch (e) {
      toast.error((e as ApiError).message)
      return false
    }
  }

  async function runAction(formOverride?: Partial<typeof emptyForm>) {
    if (!selected || !action) return
    const form = formOverride ? { ...actionForm, ...formOverride } : actionForm
    if (formOverride) setActionForm(form)

    if (action === 'handover') {
      const paid = form.payment_amount ? Number(form.payment_amount) : 0
      // دفعة التسليم تُحسب على المتبقي فقط (يشمل أي تمديد غير محصّل)، لا إجمالي العقد.
      const total = Number(selected.ledger?.balance ?? selected.final_total ?? selected.ledger?.contract_total ?? 0)
      const left = Math.max(0, total - paid)
      if (paid > 0 && left > 0 && !form.balance_due_on) {
        toast.error('حدد تاريخ تحصيل باقي المبلغ')
        return
      }
    }
    if (action === 'collect') {
      const paid = Number(form.payment_amount || 0)
      const remaining = Number(selected.ledger?.balance || 0)
      if (paid > 0 && paid < remaining && !form.balance_due_on) {
        toast.error('حدد تاريخ تحصيل الباقي التالي')
        return
      }
    }
    if (action === 'return') {
      // المتبقي بعد الإجمالي النهائي (نفس معادلة الباك): إن لم يُستلم يلزم تاريخ تحصيل.
      const paid = Number(selected.ledger?.paid || 0)
      const bookedDays = Math.max(1, Math.floor(Number(selected.approved_days || selected.booked_days || 1)))
      const frozenTotal = Math.max(0, Math.round(Number(selected.display_period_rent || selected.period_rent || 0))) || estimatePeriodRentWithBasis(
        bookedDays,
        selected.rent_basis === 'half_monthly' || selected.rent_basis === 'monthly'
          ? selected.rent_basis
          : resolveBasisAfterExtension(selected.rent_basis, bookedDays, bookedDays),
        selected.frozen_daily_rate || 0,
        selected.frozen_half_monthly_rate,
        selected.frozen_monthly_rate,
      )
      const expected = estimateReturnFinalTotal({
        selected,
        periodRent: form.period_rent_amount !== '' ? Number(form.period_rent_amount) : frozenTotal,
        lateFee: Number(form.late_fee_amount || 0),
        excessKmAmount: Number(form.excess_km_amount || 0),
        damageFee: Number(form.damage_fee || 0),
        hasManualExcessTotal: form.excess_km_amount !== '',
      })
      const owed = Math.max(0, expected - paid)
      const dueOn = form.balance_due_on || selected.balance_due_on || ''
      if (owed > 0 && form.remaining_collected !== '1' && !dueOn) {
        toast.error('حدّد تاريخ تحصيل المتبقي — تقدر تستلم العربية والمتبقي يفضل على العميل')
        return
      }
    }
    if (action === 'extend') {
      const days = Number(form.extension_days || 0)
      const rent = Number(form.period_rent || 0)
      if (!Number.isFinite(days) || days < 1) {
        toast.error('أدخل مدة التمديد بالأيام')
        return
      }
      if (!Number.isFinite(rent) || rent < 1) {
        toast.error('أدخل إيجار مدة التمديد فقط')
        return
      }
      const paid = form.payment_amount ? Number(form.payment_amount) : 0
      if (!Number.isFinite(paid) || paid < 0) {
        toast.error('المحصّل عند التمديد لا يمكن أن يكون سالباً')
        return
      }
      if (paid > rent) {
        toast.error('المحصّل عند التمديد لا يزيد عن إيجار مدة التمديد')
        return
      }
      if (paid > 0 && paid < rent && !form.balance_due_on) {
        toast.error('حدد تاريخ تحصيل باقي مبلغ التمديد')
        return
      }
    }

    setSaving(true)
    try {
      if (action === 'handover') {
        await api(`/contracts/${selected.id}/handover`, {
          method: 'POST',
          json: {
            odometer_out: Number(form.odometer_out),
            notes: form.notes || undefined,
            payment_amount: form.payment_amount ? Number(form.payment_amount) : undefined,
            payment_method: form.payment_method || 'cash',
            balance_due_on: form.balance_due_on || undefined,
          },
        })
        toast.success('تم التسليم وتفعيل العقد.')
      } else if (action === 'return') {
        const damages = form.damage_position && form.damage_description
          ? [{
              position: form.damage_position,
              description: form.damage_description,
              photo_path: form.damage_photo_path || undefined,
            }]
          : []
        await api(`/contracts/${selected.id}/return`, {
          method: 'POST',
          json: {
            odometer_in: Number(form.odometer_in),
            damage_fee: form.damage_fee ? Number(form.damage_fee) : 0,
            excess_km_amount: form.excess_km_amount !== ''
              ? Math.max(0, Math.round(Number(form.excess_km_amount) || 0))
              : undefined,
            late_fee_amount: form.late_fee_amount !== ''
              ? Math.max(0, Math.round(Number(form.late_fee_amount) || 0))
              : undefined,
            period_rent_amount: form.period_rent_amount !== ''
              ? Math.max(0, Math.round(Number(form.period_rent_amount) || 0))
              : undefined,
            remaining_collected: form.remaining_collected === '1',
            remaining_payment_method: form.remaining_collected === '1'
              ? (form.remaining_payment_method || 'cash')
              : undefined,
            balance_due_on: form.remaining_collected === '1'
              ? undefined
              : (form.balance_due_on || selected?.balance_due_on || undefined),
            surplus_action: form.surplus_action === 'credit' ? 'credit' : 'refund',
            surplus_payment_method: form.surplus_action === 'credit'
              ? undefined
              : (form.surplus_payment_method || 'cash'),
            notes: form.notes || undefined,
            damages,
          },
        })
        toast.success('تم الاستلام وإقفال الإجمالي.')
      } else if (action === 'cancel') {
        await api(`/contracts/${selected.id}/cancel`, { method: 'POST', json: { reason: form.reason } })
        toast.success('تم إلغاء العقد.')
      } else if (action === 'extend') {
        await api(`/contracts/${selected.id}/extend`, {
          method: 'POST',
          json: {
            extension_days: Number(form.extension_days),
            period_rent: Math.round(Number(form.period_rent)),
            payment_amount: form.payment_amount ? Math.round(Number(form.payment_amount)) : undefined,
            payment_method: form.payment_amount ? (form.payment_method || 'cash') : undefined,
            balance_due_on: form.balance_due_on || undefined,
            planned_ends_at: form.planned_ends_at || undefined,
          },
        })
        toast.success('تم تمديد العقد.')
      } else if (action === 'swap') {
        await api(`/contracts/${selected.id}/swap`, {
          method: 'POST',
          json: {
            replacement_vehicle_id: Number(form.replacement_vehicle_id),
            odometer_in: Number(form.odometer_in),
            odometer_out: Number(form.odometer_out),
            damage_fee: form.damage_fee ? Number(form.damage_fee) : 0,
            notes: form.notes || undefined,
            damages: form.damage_position
              ? [{
                  position: form.damage_position,
                  description: form.damage_description || form.damage_position,
                  photo_path: form.damage_photo_path || null,
                }]
              : [],
          },
        })
        toast.success('تم التبديل بسبب عطل.')
      } else if (action === 'deposit') {
        await api(`/contracts/${selected.id}/deposit`, {
          method: 'POST',
          json: {
            method: form.method,
            receipt_number: form.receipt_number,
            amount: selected.frozen_agreed_deposit,
          },
        })
        toast.success('تم قبض التأمين النقدي.')
      } else if (action === 'deduct') {
        await api(`/contracts/${selected.id}/deposit/deduct`, {
          method: 'POST',
          json: { amount: Number(form.deduct_amount), reason: form.deduct_reason },
        })
        toast.success('تم خصم المبلغ من التأمين.')
      } else if (action === 'refund') {
        await api(`/contracts/${selected.id}/deposit/return`, {
          method: 'POST',
          json: { method: form.method, receipt_number: form.receipt_number },
        })
        toast.success('تم رد متبقي التأمين.')
      } else if (action === 'collect') {
        await api('/accounting/payments', {
          method: 'POST',
          json: {
            amount: Number(form.payment_amount),
            method: form.payment_method || 'cash',
            direction: 'in',
            link_type: 'contract',
            link_id: selected.id,
            notes: form.notes || undefined,
            balance_due_on: form.balance_due_on || undefined,
          },
        })
        toast.success('تم تسجيل التحصيل.')
      }
      closeAction()
      onMutated?.()
    } catch (e) {
      toast.error((e as ApiError).message)
    } finally {
      setSaving(false)
    }
  }

  return {
    action, selected, vehicles, saving, actionForm, setActionForm,
    openAction, closeAction, approve, softDelete, softPurgeAll, runAction,
  }
}
