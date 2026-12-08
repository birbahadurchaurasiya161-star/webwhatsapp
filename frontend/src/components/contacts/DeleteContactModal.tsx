import { useState } from 'react'
import { SpinnerIcon } from '@/components/icons'
import { Modal, Notice } from '@/components/ui/panel'
import { getErrorMessage } from '@/lib/api'
import { buttonClass } from '@/lib/uiStyles'
import { contactService } from '@/services/contactService'
import type { Contact } from '@/types/contact'

/** Delete से पहले पुष्टि (soft delete — उसी mobile से दोबारा जोड़ने पर history के साथ वापस आ जाता है) */
export function DeleteContactModal({ contact, onClose, onDeleted }: { contact: Contact; onClose: () => void; onDeleted: () => void }) {
  const [deleting, setDeleting] = useState(false)
  const [error, setError] = useState<string | null>(null)

  async function confirm() {
    setDeleting(true)
    setError(null)
    try {
      await contactService.remove(contact.id)
      onDeleted()
    } catch (e) {
      setError(getErrorMessage(e))
      setDeleting(false)
    }
  }

  return (
    <Modal title="Delete contact?" open onClose={onClose}>
      <div className="space-y-4">
        {error && <Notice tone="error">{error}</Notice>}
        <p className="text-sm text-slate-600">
          <span className="font-medium text-slate-900">{contact.name ?? contact.phone}</span> ({contact.phone}) will be removed from your contact
          list. Their leads and chats stay in your account.
        </p>
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={buttonClass('secondary')}>
            Cancel
          </button>
          <button type="button" onClick={() => void confirm()} disabled={deleting} className={buttonClass('danger')}>
            {deleting && <SpinnerIcon className="size-4 animate-spin" />}
            Delete contact
          </button>
        </div>
      </div>
    </Modal>
  )
}
