import { useState, type FormEvent } from 'react'
import { FormField } from '@/components/forms/FormField'
import { SpinnerIcon } from '@/components/icons'
import { Modal, Notice } from '@/components/ui/panel'
import { getErrorMessage, getValidationErrors } from '@/lib/api'
import { inputClass } from '@/lib/formStyles'
import { buttonClass, selectClass } from '@/lib/uiStyles'
import { teamService } from '@/services/teamService'
import type { TeamOverview } from '@/types/team'

type Roles = TeamOverview['meta']['assignable_roles']

/** Employee को email से invite — role सिर्फ़ वही जो यह user दे सकता है (server भी जाँचता है) */
export function InviteMemberModal({ roles, onClose, onInvited }: { roles: Roles; onClose: () => void; onInvited: (message: string) => void }) {
  const defaultRole = roles.find((r) => r.slug === 'agent') ?? roles[roles.length - 1]
  const [email, setEmail] = useState('')
  const [name, setName] = useState('')
  const [roleId, setRoleId] = useState<number | ''>(defaultRole?.id ?? '')
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  async function submit(e: FormEvent) {
    e.preventDefault()
    if (roleId === '') return
    setBusy(true)
    setErrors({})
    setError(null)
    try {
      const invite = await teamService.invite({ email: email.trim(), name: name.trim() || undefined, role_id: roleId })
      onInvited(`Invitation sent to ${invite.email}.`)
    } catch (err) {
      const fields = getValidationErrors(err)
      if (fields) setErrors(fields)
      else setError(getErrorMessage(err))
      setBusy(false)
    }
  }

  return (
    <Modal title="Invite team member" open onClose={onClose}>
      <form onSubmit={(e) => void submit(e)} className="space-y-4" noValidate>
        {error && <Notice tone="error">{error}</Notice>}
        {roles.length === 0 ? (
          <Notice tone="error">You cannot assign any role. Ask the workspace owner for access.</Notice>
        ) : (
          <>
            <FormField id="invite-email" label="Work email" error={errors.email}>
              <input
                id="invite-email"
                type="email"
                required
                autoComplete="off"
                value={email}
                onChange={(e) => setEmail(e.target.value)}
                className={inputClass(!!errors.email)}
                placeholder="priya@company.com"
              />
            </FormField>
            <FormField id="invite-name" label="Name (optional)" error={errors.name}>
              <input id="invite-name" value={name} onChange={(e) => setName(e.target.value)} className={inputClass(!!errors.name)} maxLength={100} />
            </FormField>
            <FormField
              id="invite-role"
              label="Role"
              error={errors.role_id}
              hint="They get this role's permissions as soon as they accept."
            >
              <select id="invite-role" value={roleId} onChange={(e) => setRoleId(Number(e.target.value))} className={`${selectClass} w-full`}>
                {roles.map((r) => (
                  <option key={r.id} value={r.id}>
                    {r.name}
                    {r.is_system ? '' : ' (custom)'}
                  </option>
                ))}
              </select>
            </FormField>
            <p className="text-xs text-slate-500">We'll email them a secure link that expires in 7 days.</p>
          </>
        )}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={buttonClass('secondary')}>
            Cancel
          </button>
          <button type="submit" disabled={busy || roles.length === 0 || !email.trim()} className={buttonClass('primary')}>
            {busy && <SpinnerIcon className="size-4 animate-spin" />}
            Send invite
          </button>
        </div>
      </form>
    </Modal>
  )
}
