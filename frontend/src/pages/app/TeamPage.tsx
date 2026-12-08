import { useState } from 'react'
import { useSearchParams } from 'react-router'
import { MailIcon, PlusIcon, SpinnerIcon, TrashIcon } from '@/components/icons'
import { RolesPanel } from '@/components/team/RolesPanel'
import { InviteMemberModal } from '@/components/team/InviteMemberModal'
import { Card, CardHeader, ErrorBlock, LoadingBlock, Modal, Notice, PageHeader, StatusBadge } from '@/components/ui/panel'
import { useApiData } from '@/hooks/useApiData'
import { getErrorMessage } from '@/lib/api'
import { formatDate, formatDateTime } from '@/lib/format'
import { buttonClass, selectClass } from '@/lib/uiStyles'
import { teamService } from '@/services/teamService'
import type { TeamInvitation, TeamMember, TeamOverview } from '@/types/team'

const TABS = [
  { key: 'members', label: 'Members' },
  { key: 'roles', label: 'Roles & permissions' },
] as const

/**
 * /team — Team Management (Tenant Admin)।
 * Members: role बदलना, active/inactive, remove; pending invites। Roles: custom roles + permission matrix।
 * Buttons abilities के हिसाब से दिखते हैं — असली जाँच (owner/self/escalation) server पर।
 */
export function TeamPage() {
  const [params, setParams] = useSearchParams()
  const tab = params.get('tab') === 'roles' ? 'roles' : 'members'
  const { data, error, loading, reload, setData } = useApiData(() => teamService.overview(), 'team')
  const [inviting, setInviting] = useState(false)
  const [removing, setRemoving] = useState<TeamMember | null>(null)
  const [notice, setNotice] = useState<{ tone: 'success' | 'error'; text: string } | null>(null)
  const [busyId, setBusyId] = useState<string | null>(null)

  const abilities = data?.meta.abilities
  const seats = data?.meta.seats
  const seatsFull = !!seats && seats.limit !== null && seats.used >= seats.limit

  async function run(id: string, action: () => Promise<string | void>, success: string) {
    setBusyId(id)
    setNotice(null)
    try {
      const message = await action()
      setNotice({ tone: 'success', text: message || success })
      reload()
    } catch (e) {
      setNotice({ tone: 'error', text: getErrorMessage(e) })
    } finally {
      setBusyId(null)
    }
  }

  function patchMember(id: string, patch: Partial<TeamMember>) {
    setData((prev: TeamOverview | null) =>
      prev ? { ...prev, data: { ...prev.data, members: prev.data.members.map((m) => (m.id === id ? { ...m, ...patch } : m)) } } : prev,
    )
  }

  return (
    <div className="space-y-6">
      <PageHeader
        title="Team"
        description="Invite employees, choose what each person can see and do, and switch access off when someone leaves."
        actions={
          abilities?.invite && (
            <button type="button" onClick={() => setInviting(true)} disabled={seatsFull} className={buttonClass('primary')} title={seatsFull ? 'Your plan’s member limit is reached' : undefined}>
              <PlusIcon className="size-4" />
              Invite member
            </button>
          )
        }
      />

      <div className="flex gap-1 overflow-x-auto border-b border-slate-200 [scrollbar-width:none]" role="tablist">
        {TABS.map((t) => (
          <button
            key={t.key}
            type="button"
            role="tab"
            aria-selected={tab === t.key}
            onClick={() => setParams(t.key === 'members' ? {} : { tab: t.key }, { replace: true })}
            className={`-mb-px shrink-0 border-b-2 px-4 py-2.5 text-sm font-medium transition ${
              tab === t.key ? 'border-brand-600 text-brand-700' : 'border-transparent text-slate-500 hover:text-slate-800'
            }`}
          >
            {t.label}
          </button>
        ))}
      </div>

      {notice && <Notice tone={notice.tone}>{notice.text}</Notice>}

      {tab === 'roles' ? (
        <RolesPanel onChanged={reload} />
      ) : error ? (
        <ErrorBlock message={error} onRetry={reload} />
      ) : loading && !data ? (
        <LoadingBlock />
      ) : data ? (
        <>
          <Card>
            <CardHeader
              title="Members"
              description={
                seats && seats.limit !== null
                  ? `${seats.used} of ${seats.limit} seats used on your plan (pending invites included)`
                  : `${data.data.members.length} people`
              }
            />
            <ul className="divide-y divide-slate-100">
              {data.data.members.map((m) => {
                const editable = !m.is_owner && !m.is_me
                const busy = busyId === m.id
                const inactive = m.status === 'suspended'
                return (
                  <li key={m.id} className={`flex flex-col gap-3 px-5 py-4 sm:flex-row sm:items-center sm:justify-between ${inactive ? 'bg-slate-50/70' : ''}`}>
                    <div className="flex min-w-0 items-center gap-3">
                      <span
                        className={`grid size-10 shrink-0 place-items-center rounded-full text-sm font-semibold ${
                          inactive ? 'bg-slate-200 text-slate-500' : 'bg-brand-50 text-brand-700'
                        }`}
                      >
                        {m.name.charAt(0).toUpperCase()}
                      </span>
                      <div className="min-w-0">
                        <p className="flex flex-wrap items-center gap-1.5 text-sm font-medium text-slate-900">
                          <span className="truncate">{m.name}</span>
                          {m.is_me && <span className="rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-600">You</span>}
                          {inactive && <StatusBadge status="inactive" />}
                        </p>
                        <p className="truncate text-xs text-slate-500">{m.email}</p>
                        <p className="mt-0.5 text-xs text-slate-400">
                          {m.leads_count} leads · {m.contacts_count} contacts
                          {m.last_login_at ? ` · Last login ${formatDateTime(m.last_login_at)}` : m.joined_at ? ` · Joined ${formatDate(m.joined_at)}` : ''}
                        </p>
                      </div>
                    </div>

                    <div className="flex shrink-0 flex-wrap items-center gap-2">
                      {editable && abilities?.update && data.meta.assignable_roles.some((r) => r.id === m.role.id) ? (
                        <select
                          aria-label={`Role for ${m.name}`}
                          value={m.role.id}
                          disabled={busy}
                          onChange={(e) => {
                            const roleId = Number(e.target.value)
                            const role = data.meta.assignable_roles.find((r) => r.id === roleId)
                            if (role) patchMember(m.id, { role })
                            void run(m.id, () => teamService.updateMember(m.id, { role_id: roleId }), 'Role updated.')
                          }}
                          className={`${selectClass} py-1.5`}
                        >
                          {data.meta.assignable_roles.map((r) => (
                            <option key={r.id} value={r.id}>
                              {r.name}
                            </option>
                          ))}
                        </select>
                      ) : (
                        <span className="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-700" title={m.is_owner ? 'The owner always has full access' : undefined}>
                          {m.role.name}
                        </span>
                      )}

                      {editable && abilities?.update && (
                        <button
                          type="button"
                          disabled={busy}
                          onClick={() =>
                            void run(
                              m.id,
                              () => teamService.updateMember(m.id, { status: inactive ? 'active' : 'suspended' }),
                              inactive ? 'Member activated.' : 'Member deactivated.',
                            )
                          }
                          className={buttonClass('secondary')}
                        >
                          {busy && <SpinnerIcon className="size-4 animate-spin" />}
                          {inactive ? 'Activate' : 'Deactivate'}
                        </button>
                      )}
                      {editable && abilities?.remove && (
                        <button type="button" onClick={() => setRemoving(m)} className={buttonClass('secondary')} aria-label={`Remove ${m.name}`}>
                          <TrashIcon className="size-4 text-rose-600" />
                        </button>
                      )}
                    </div>
                  </li>
                )
              })}
            </ul>
          </Card>

          {abilities?.invite && (
            <Card>
              <CardHeader title="Pending invitations" description="People who haven't accepted yet. Links expire after 7 days." />
              {data.data.invitations.length === 0 ? (
                <p className="px-5 py-6 text-sm text-slate-500">No pending invitations.</p>
              ) : (
                <ul className="divide-y divide-slate-100">
                  {data.data.invitations.map((i) => (
                    <InvitationRow
                      key={i.id}
                      invite={i}
                      busy={busyId === i.id}
                      onResend={() => void run(i.id, () => teamService.resendInvite(i.id), `Invitation resent to ${i.email}.`)}
                      onCancel={() => void run(i.id, () => teamService.cancelInvite(i.id), 'Invitation cancelled.')}
                    />
                  ))}
                </ul>
              )}
            </Card>
          )}
        </>
      ) : null}

      {inviting && data && (
        <InviteMemberModal
          roles={data.meta.assignable_roles}
          onClose={() => setInviting(false)}
          onInvited={(text) => {
            setInviting(false)
            setNotice({ tone: 'success', text })
            reload()
          }}
        />
      )}
      {removing && (
        <RemoveMemberModal
          member={removing}
          onClose={() => setRemoving(null)}
          onRemoved={() => {
            setNotice({ tone: 'success', text: `${removing.name} was removed from the workspace.` })
            setRemoving(null)
            reload()
          }}
        />
      )}
    </div>
  )
}

function InvitationRow({ invite, busy, onResend, onCancel }: { invite: TeamInvitation; busy: boolean; onResend: () => void; onCancel: () => void }) {
  return (
    <li className="flex flex-col gap-3 px-5 py-3 sm:flex-row sm:items-center sm:justify-between">
      <div className="flex min-w-0 items-center gap-3">
        <span className="grid size-10 shrink-0 place-items-center rounded-full bg-violet-50 text-violet-600">
          <MailIcon className="size-5" />
        </span>
        <div className="min-w-0">
          <p className="flex flex-wrap items-center gap-1.5 text-sm font-medium text-slate-900">
            <span className="truncate">{invite.name ? `${invite.name} · ${invite.email}` : invite.email}</span>
            {invite.is_expired ? <StatusBadge status="expired" /> : <StatusBadge status="invited" />}
          </p>
          <p className="text-xs text-slate-500">
            {invite.role?.name ?? '—'}
            {invite.invited_by ? ` · invited by ${invite.invited_by}` : ''} · {invite.is_expired ? 'expired' : 'expires'} {formatDate(invite.expires_at)}
          </p>
        </div>
      </div>
      <div className="flex shrink-0 gap-2">
        <button type="button" disabled={busy} onClick={onResend} className={buttonClass('secondary')}>
          {busy && <SpinnerIcon className="size-4 animate-spin" />}
          Resend
        </button>
        <button type="button" disabled={busy} onClick={onCancel} className={buttonClass('secondary')}>
          Cancel
        </button>
      </div>
    </li>
  )
}

function RemoveMemberModal({ member, onClose, onRemoved }: { member: TeamMember; onClose: () => void; onRemoved: () => void }) {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)

  async function confirm() {
    setBusy(true)
    setError(null)
    try {
      await teamService.removeMember(member.id)
      onRemoved()
    } catch (e) {
      setError(getErrorMessage(e))
      setBusy(false)
    }
  }

  return (
    <Modal title="Remove member?" open onClose={onClose}>
      <div className="space-y-4">
        {error && <Notice tone="error">{error}</Notice>}
        <p className="text-sm text-slate-600">
          <span className="font-medium text-slate-900">{member.name}</span> will lose access to this workspace immediately. Their{' '}
          {member.leads_count} leads, {member.contacts_count} contacts and open tasks become unassigned. Their account stays, so you can
          invite them again later.
        </p>
        <p className="text-xs text-slate-500">Only need a pause? Use Deactivate instead — nothing gets unassigned.</p>
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={buttonClass('secondary')}>
            Cancel
          </button>
          <button type="button" onClick={() => void confirm()} disabled={busy} className={buttonClass('danger')}>
            {busy && <SpinnerIcon className="size-4 animate-spin" />}
            Remove member
          </button>
        </div>
      </div>
    </Modal>
  )
}
