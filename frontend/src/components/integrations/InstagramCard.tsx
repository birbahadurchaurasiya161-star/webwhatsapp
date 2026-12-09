import { useState } from 'react'
import { Link } from 'react-router'
import { AlertIcon, CheckIcon, InstagramIcon, RefreshIcon, SpinnerIcon } from '@/components/icons'
import { Card, ErrorBlock, LoadingBlock, Modal, StatusBadge } from '@/components/ui/panel'
import { useApiData } from '@/hooks/useApiData'
import { useWorkspaceMembers } from '@/hooks/useWorkspaceMembers'
import { getErrorMessage } from '@/lib/api'
import { formatDate, formatDateTime } from '@/lib/format'
import { buttonClass, selectClass } from '@/lib/uiStyles'
import { instagramService } from '@/services/instagramService'
import type { InstagramAccount, InstagramResult } from '@/types/instagram'

const PERMISSION_HELP: Record<string, string> = {
  instagram_business_basic: 'Read your account name, username and profile photo',
  instagram_business_manage_messages: 'Receive and reply to Direct Messages',
}

/**
 * Integrations → Instagram card (integrations.manage)।
 * Official Instagram Login; सिर्फ़ Business / Creator accounts; सिर्फ़ messaging permissions।
 */
export function InstagramCard({ onNotice }: { onNotice: (tone: 'success' | 'error', text: string) => void }) {
  const { data, error, loading, reload, setData } = useApiData(() => instagramService.overview(), 'instagram-integration')
  const members = useWorkspaceMembers()
  const [busy, setBusy] = useState<string | null>(null)
  const [disconnecting, setDisconnecting] = useState<InstagramAccount | null>(null)

  async function run(key: string, action: () => Promise<InstagramResult>) {
    setBusy(key)
    try {
      const res = await action()
      setData(res.data)
      onNotice('success', res.message)
    } catch (e) {
      onNotice('error', getErrorMessage(e))
    } finally {
      setBusy(null)
    }
  }

  async function connect() {
    setBusy('connect')
    try {
      window.location.assign(await instagramService.connectUrl())
    } catch (e) {
      onNotice('error', getErrorMessage(e))
      setBusy(null)
    }
  }

  const connectButton = (label: string, variant: 'primary' | 'secondary' = 'primary') => (
    <button type="button" className={buttonClass(variant)} onClick={connect} disabled={busy === 'connect' || !data?.configured}>
      {busy === 'connect' ? <SpinnerIcon className="size-4 animate-spin" /> : <InstagramIcon className="size-4" />}
      {label}
    </button>
  )

  return (
    <Card>
      <div className="flex flex-col gap-4 border-b border-slate-100 p-5 lg:flex-row lg:items-start lg:justify-between">
        <div className="flex min-w-0 gap-3">
          <span className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-gradient-to-br from-amber-100 via-pink-100 to-violet-100 text-pink-600">
            <InstagramIcon className="size-5" />
          </span>
          <div>
            <h2 className="text-base font-semibold text-slate-900">Instagram Direct Messages</h2>
            <p className="mt-0.5 text-sm text-slate-600">
              DMs to your Instagram Business or Creator account arrive in{' '}
              <Link to="/instagram" className="font-medium text-brand-700 hover:underline">
                Instagram DMs
              </Link>
              . New people become leads with source “Instagram”.
            </p>
          </div>
        </div>
        {data && data.accounts.length > 0 && <div className="flex shrink-0 gap-2">{connectButton('Add account', 'secondary')}</div>}
      </div>

      <div className="space-y-4 p-5">
        {loading && !data ? (
          <LoadingBlock />
        ) : error ? (
          <ErrorBlock message={error} onRetry={reload} />
        ) : data ? (
          <>
            {!data.configured && (
              <div className="flex gap-3 rounded-lg bg-amber-50 p-4 text-sm text-amber-900 ring-1 ring-amber-200">
                <AlertIcon className="size-5 shrink-0" />
                <p>Instagram integration has not been set up on this platform yet. Please contact support to enable it.</p>
              </div>
            )}

            {data.accounts.length === 0 ? (
              <div className="grid gap-5 lg:grid-cols-2">
                <div>
                  <h3 className="text-sm font-semibold text-slate-900">Before you connect</h3>
                  <ul className="mt-2 list-disc space-y-1.5 pl-5 text-sm text-slate-600">
                    <li>Your account must be a Business or Creator account (personal accounts are not supported by Instagram).</li>
                    <li>
                      In the Instagram app: Settings → Messages and story replies → Message controls → turn on <strong>Allow access to messages</strong>.
                    </li>
                    <li>You can reply within 24 hours of a customer’s last message. Instagram does not allow messaging people first.</li>
                  </ul>
                  <div className="mt-4">{connectButton('Connect Instagram')}</div>
                </div>
                <div className="rounded-lg bg-slate-50 p-4">
                  <h3 className="text-sm font-semibold text-slate-900">Permissions Instagram will ask for</h3>
                  <ul className="mt-2 space-y-1.5">
                    {data.required_permissions.map((p) => (
                      <li key={p} className="flex gap-2 text-sm text-slate-600">
                        <CheckIcon className="mt-0.5 size-4 shrink-0 text-emerald-600" />
                        <span>{PERMISSION_HELP[p] ?? p}</span>
                      </li>
                    ))}
                  </ul>
                  <p className="mt-3 text-xs text-slate-500">We never see your Instagram password, posts or followers. Disconnect anytime.</p>
                </div>
              </div>
            ) : (
              data.accounts.map((a) => {
                const broken = a.status !== 'active'
                return (
                  <div key={a.id} className="rounded-lg p-4 ring-1 ring-slate-200">
                    <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                      <div className="flex min-w-0 gap-3">
                        {a.profile_picture_url ? (
                          <img src={a.profile_picture_url} alt="" className="size-10 shrink-0 rounded-full object-cover" referrerPolicy="no-referrer" />
                        ) : (
                          <span className="flex size-10 shrink-0 items-center justify-center rounded-full bg-pink-50 text-sm font-semibold text-pink-700">
                            {a.username.slice(0, 1).toUpperCase()}
                          </span>
                        )}
                        <div className="min-w-0">
                          <div className="flex flex-wrap items-center gap-2">
                            <span className="truncate text-sm font-semibold text-slate-900">@{a.username}</span>
                            {broken ? (
                              <span className="inline-flex items-center rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-800 ring-1 ring-amber-600/20 ring-inset">
                                Needs reconnect
                              </span>
                            ) : a.is_subscribed ? (
                              <StatusBadge status="active" />
                            ) : (
                              <StatusBadge status="inactive" />
                            )}
                            <span className="text-xs text-slate-500">{a.account_type === 'MEDIA_CREATOR' ? 'Creator' : 'Business'}</span>
                          </div>
                          <p className="mt-0.5 text-xs text-slate-500">
                            {a.conversations_count} conversation{a.conversations_count === 1 ? '' : 's'}
                            {a.last_webhook_at && <> · Last activity {formatDateTime(a.last_webhook_at)}</>}
                            {a.token_expires_at && <> · Login renews automatically (valid until {formatDate(a.token_expires_at)})</>}
                          </p>
                          {a.last_error && <p className="mt-1 text-xs text-amber-700">{a.last_error}</p>}
                        </div>
                      </div>
                      <div className="flex shrink-0 flex-wrap gap-2">
                        {broken ? (
                          connectButton('Reconnect')
                        ) : !a.is_subscribed ? (
                          <button type="button" className={buttonClass('primary')} disabled={busy === `sub-${a.id}`} onClick={() => run(`sub-${a.id}`, () => instagramService.resubscribe(a.id))}>
                            Turn on messages
                          </button>
                        ) : null}
                        <button type="button" className={buttonClass('secondary')} disabled={busy === `check-${a.id}`} onClick={() => run(`check-${a.id}`, () => instagramService.check(a.id))}>
                          {busy === `check-${a.id}` ? <SpinnerIcon className="size-4 animate-spin" /> : <RefreshIcon className="size-4" />}
                          Check
                        </button>
                        <button type="button" className={buttonClass('secondary')} onClick={() => setDisconnecting(a)}>
                          Disconnect
                        </button>
                      </div>
                    </div>

                    <div className="mt-4 flex flex-col gap-3 border-t border-slate-100 pt-4 sm:flex-row sm:items-center sm:gap-6">
                      <label className="flex items-center gap-2 text-sm text-slate-700">
                        <input
                          type="checkbox"
                          className="size-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500"
                          checked={a.auto_create_leads}
                          disabled={busy === `upd-${a.id}`}
                          onChange={(e) => run(`upd-${a.id}`, () => instagramService.update(a.id, { auto_create_leads: e.target.checked }))}
                        />
                        Create a lead for each new person who messages
                      </label>
                      <label className="flex items-center gap-2 text-sm text-slate-700">
                        <span className="whitespace-nowrap">Assign new chats to</span>
                        <select
                          className={`${selectClass} w-44`}
                          value={a.assigned_user?.id ?? ''}
                          disabled={busy === `upd-${a.id}`}
                          onChange={(e) => run(`upd-${a.id}`, () => instagramService.update(a.id, { assigned_user_id: e.target.value || null }))}
                        >
                          <option value="">Unassigned</option>
                          {a.assigned_user && !members.some((m) => m.id === a.assigned_user?.id) && <option value={a.assigned_user.id}>{a.assigned_user.name}</option>}
                          {members.map((m) => (
                            <option key={m.id} value={m.id}>
                              {m.name}
                            </option>
                          ))}
                        </select>
                      </label>
                    </div>
                  </div>
                )
              })
            )}
          </>
        ) : null}
      </div>

      <Modal title={`Disconnect @${disconnecting?.username ?? ''}?`} open={!!disconnecting} onClose={() => setDisconnecting(null)}>
        <p className="text-sm text-slate-600">
          New Instagram messages will stop arriving, and this account’s conversations will be removed from Instagram DMs. Leads already created are kept.
        </p>
        <div className="mt-5 flex justify-end gap-2">
          <button type="button" className={buttonClass('secondary')} onClick={() => setDisconnecting(null)}>
            Cancel
          </button>
          <button
            type="button"
            className={buttonClass('danger')}
            disabled={busy === 'disconnect'}
            onClick={async () => {
              if (!disconnecting) return
              await run('disconnect', () => instagramService.disconnect(disconnecting.id))
              setDisconnecting(null)
            }}
          >
            {busy === 'disconnect' && <SpinnerIcon className="size-4 animate-spin" />}
            Disconnect
          </button>
        </div>
      </Modal>
    </Card>
  )
}
