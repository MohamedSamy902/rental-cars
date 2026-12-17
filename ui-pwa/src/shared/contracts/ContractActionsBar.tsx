import { useAuth } from '@/shared/auth/AuthContext'
import { Button } from '@/shared/ui'
import { type ActionKind, type Contract } from './contractModel'
import type { PrintDocKind } from './printContract'

type Props = {
  contract: Contract
  onApprove: () => void
  onAction: (kind: Exclude<ActionKind, null>) => void
  onPrint: (kind?: PrintDocKind) => void
  onShareInvoice?: () => void
  onEdit?: () => void
}

export function ContractActionsBar({ contract: b, onApprove, onAction, onPrint, onShareInvoice, onEdit }: Props) {
  const { can, isIntegrator } = useAuth()
  const canEdit = Boolean(onEdit) && isIntegrator && b.status !== 'cancelled'
  const canApprove = can('contracts.approve')
  const canUpdate = can('contracts.update')
  const canCancel = can('contracts_cancel.approve')
  const canExtend = can('contracts_extend.execute')
  const canSwap = can('contracts_swap.execute')
  const canDeposit = can('deposits.collect')
  const canSettle = can('deposits.settle')
  const canPrint = can('contracts.print')
  const canCollect = can('payments.create')
  const balance = Number(b.ledger?.balance ?? 0)
  const showCollect = canCollect
    && (b.status === 'pending' || b.status === 'approved' || b.status === 'active' || b.status === 'completed')
    && balance > 0

  return (
    <div className="rpm-card__actions cd-actions" role="group" aria-label="إجراءات العقد">
      {canEdit ? (
        <Button type="button" size="sm" className="cd-actions__primary" onClick={onEdit}>تعديل العقد</Button>
      ) : null}
      {b.status === 'pending' ? (
        <>
          {canApprove ? <Button type="button" size="sm" className="cd-actions__primary" onClick={onApprove}>موافقة الإدارة</Button> : null}
          {canCancel ? <Button type="button" size="sm" variant="danger" className="cd-actions__danger" onClick={() => onAction('cancel')}>إلغاء العقد</Button> : null}
        </>
      ) : null}
      {b.status === 'approved' ? (
        <>
          {canUpdate ? <Button type="button" size="sm" className="cd-actions__primary" onClick={() => onAction('handover')}>تسليم</Button> : null}
          {!b.deposit && canDeposit ? <Button type="button" size="sm" variant="secondary" onClick={() => onAction('deposit')}>قبض تأمين</Button> : null}
          {canCancel ? <Button type="button" size="sm" variant="danger" className="cd-actions__danger" onClick={() => onAction('cancel')}>إلغاء العقد</Button> : null}
          {canExtend ? <Button type="button" size="sm" variant="secondary" onClick={() => onAction('extend')}>تمديد</Button> : null}
        </>
      ) : null}
      {b.status === 'active' ? (
        <>
          {canUpdate ? <Button type="button" size="sm" className="cd-actions__primary" onClick={() => onAction('return')}>استلام / إنهاء مبكر</Button> : null}
          {!b.deposit && canDeposit ? <Button type="button" size="sm" variant="secondary" onClick={() => onAction('deposit')}>قبض تأمين</Button> : null}
          {canExtend ? <Button type="button" size="sm" variant="secondary" onClick={() => onAction('extend')}>تمديد</Button> : null}
          {canSwap ? <Button type="button" size="sm" variant="secondary" onClick={() => onAction('swap')}>تبديل عطل</Button> : null}
        </>
      ) : null}
      {showCollect ? (
        <Button type="button" size="sm" variant="secondary" onClick={() => onAction('collect')}>تسديد</Button>
      ) : null}
      {b.deposit && b.deposit.status !== 'returned' && canSettle ? (
        <>
          <Button type="button" size="sm" variant="secondary" onClick={() => onAction('deduct')}>خصم تأمين</Button>
          <Button type="button" size="sm" variant="secondary" onClick={() => onAction('refund')}>رد تأمين</Button>
        </>
      ) : null}
      {canPrint ? (
        <div className="cd-print-actions" role="group" aria-label="طباعة المستندات">
          <Button type="button" size="sm" variant="secondary" className="cd-print-actions__btn" onClick={() => onPrint('contract')}>طباعة العقد</Button>
          <Button type="button" size="sm" variant="secondary" className="cd-print-actions__btn" onClick={() => onPrint('invoice')}>الفاتورة</Button>
          {onShareInvoice && b.customer?.phone?.trim() ? (
            <Button type="button" size="sm" variant="secondary" className="cd-print-actions__btn" onClick={onShareInvoice}>واتساب الفاتورة</Button>
          ) : null}
          <Button type="button" size="sm" variant="secondary" className="cd-print-actions__btn" onClick={() => onPrint('receipt')}>إقرار استلام سيارة</Button>
        </div>
      ) : null}
    </div>
  )
}
