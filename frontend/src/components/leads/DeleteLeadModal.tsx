import { useState } from 'react'
import { SpinnerIcon } from '@/components/icons'
import { Modal, Notice } from '@/components/ui/panel'
import { getErrorMessage } from '@/lib/api'
import { buttonClass } from '@/lib/uiStyles'
import { leadService } from '@/services/leadService'
import type { Lead } from '@/types/lead'

/** Delete से पहले पुष्टि (soft delete) */
export function DeleteLeadModal({ lead, onClose, onDeleted }: { lead: Lead; onClose: () => void; onDeleted: () => void }) {
  const [deleting, setDeleting] = useState(false)
  const [error, setError] = useState<string | null>(null)

  async function confirm() {
    setDeleting(true)
    setError(null)
    try {
      await leadService.remove(lead.id)
      onDeleted()
    } catch (e) {
      setError(getErrorMessage(e))
      setDeleting(false)
    }
  }

  return (
    <Modal title="Delete lead?" open onClose={onClose}>
      <div className="space-y-4">
        {error && <Notice tone="error">{error}</Notice>}
        <p className="text-sm text-slate-600">
          <span className="font-medium text-slate-900">{lead.name ?? lead.phone}</span> will be removed from your leads, along with its
          follow-up. A linked contact is not affected.
        </p>
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={buttonClass('secondary')}>
            Cancel
          </button>
          <button type="button" onClick={() => void confirm()} disabled={deleting} className={buttonClass('danger')}>
            {deleting && <SpinnerIcon className="size-4 animate-spin" />}
            Delete lead
          </button>
        </div>
      </div>
    </Modal>
  )
}
