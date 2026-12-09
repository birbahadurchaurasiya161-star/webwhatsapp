import { useState } from 'react'
import { Link, useLocation } from 'react-router'
import { InstagramCard } from '@/components/integrations/InstagramCard'
import { WhatsAppCard } from '@/components/integrations/WhatsAppCard'
import { AlertIcon, CheckIcon, DownloadIcon, FacebookIcon, RefreshIcon, SpinnerIcon, YouTubeIcon } from '@/components/icons'
import { Card, ErrorBlock, LoadingBlock, Modal, Notice, PageHeader, StatusBadge } from '@/components/ui/panel'
import { useApiData } from '@/hooks/useApiData'
import { useWorkspaceMembers } from '@/hooks/useWorkspaceMembers'
import { getErrorMessage } from '@/lib/api'
import { formatDate, formatDateTime, formatNumber } from '@/lib/format'
import { buttonClass, selectClass } from '@/lib/uiStyles'
import { facebookService } from '@/services/facebookService'
import type { FacebookLeadForm, FacebookOverview, FacebookPage, FacebookResult } from '@/types/facebook'

const PERMISSION_HELP: Record<string, string> = {
  pages_show_list: 'See the list of Pages you manage',
  pages_read_engagement: 'Read basic Page information',
  pages_manage_metadata: 'Turn on lead notifications (webhooks) for a Page',
  pages_manage_ads: 'Read lead forms of your Page',
  leads_retrieval: 'Download the leads people submit',
  business_management: 'Access Pages owned by your Business Manager',
}

/**
 * /integrations — Official Meta Facebook Lead Ads (integrations.manage)।
 * Connect (Facebook Login) → Page चुनो (webhook) → Form on/off + auto-assign। Tokens server पर encrypted।
 */
export function IntegrationsPage() {
  const location = useLocation()
  const { data, error, loading, reload, setData } = useApiData(() => facebookService.overview(), 'facebook-integration')
  const [notice, setNotice] = useState<{ tone: 'success' | 'error'; text: string } | null>(() => {
    const text = (location.state as { notice?: string } | null)?.notice
    return text ? { tone: 'success', text } : null
  })
  const [busy, setBusy] = useState<string | null>(null)
  const [confirmDisconnect, setConfirmDisconnect] = useState(false)

  async function run(key: string, action: () => Promise<FacebookResult | string>) {
    setBusy(key)
    setNotice(null)
    try {
      const res = await action()
      if (typeof res === 'string') {
        setNotice({ tone: 'success', text: res })
      } else {
        setData(res.data)
        setNotice({ tone: 'success', text: res.message })
      }
    } catch (e) {
      setNotice({ tone: 'error', text: getErrorMessage(e) })
    } finally {
      setBusy(null)
    }
  }

  async function connect() {
    setBusy('connect')
    setNotice(null)
    try {
      window.location.assign(await facebookService.connectUrl())   // Facebook का अपना login page
    } catch (e) {
      setNotice({ tone: 'error', text: getErrorMessage(e) })
      setBusy(null)
    }
  }

  return (
    <div className="space-y-6">
      <PageHeader title="Integrations" description="Bring leads into your CRM automatically from the tools you already use." />

      {notice && <Notice tone={notice.tone}>{notice.text}</Notice>}

      <WhatsAppCard onNotice={(tone, text) => setNotice({ tone, text })} />

      {loading && !data ? (
        <LoadingBlock />
      ) : error ? (
        <ErrorBlock message={error} onRetry={reload} />
      ) : data ? (
        <FacebookCard
          data={data}
          busy={busy}
          onConnect={connect}
          onCheck={() => run('check', () => facebookService.check())}
          onDisconnect={() => setConfirmDisconnect(true)}
          onSubscribe={(page, on) => run(`page-${page.id}`, () => facebookService.setSubscribed(page.id, on))}
          onSyncForms={(page) => run(`sync-${page.id}`, () => facebookService.syncForms(page.id))}
          onUpdateForm={(form, input) => run(`form-${form.id}`, () => facebookService.updateForm(form.id, input))}
          onImport={(form) => run(`import-${form.id}`, () => facebookService.importForm(form.id))}
        />
      ) : null}

      <InstagramCard onNotice={(tone, text) => setNotice({ tone, text })} />

      <Card className="flex flex-col gap-4 p-5 lg:flex-row lg:items-center lg:justify-between">
        <div className="flex min-w-0 gap-3">
          <span className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-red-50 text-red-600">
            <YouTubeIcon className="size-5" />
          </span>
          <div>
            <h2 className="text-base font-semibold text-slate-900">YouTube lead tracking</h2>
            <p className="mt-0.5 text-sm text-slate-600">Channel analytics (read-only), tracking links for your videos and website forms that turn viewers into attributed leads.</p>
          </div>
        </div>
        <Link to="/youtube" className={`${buttonClass('secondary')} shrink-0`}>
          Open YouTube tracking
        </Link>
      </Card>

      <Modal title="Disconnect Facebook?" open={confirmDisconnect} onClose={() => setConfirmDisconnect(false)}>
        <p className="text-sm text-slate-600">
          New Facebook leads will stop arriving and saved Facebook access will be deleted. Leads already in your CRM are kept.
        </p>
        <div className="mt-5 flex justify-end gap-2">
          <button type="button" className={buttonClass('secondary')} onClick={() => setConfirmDisconnect(false)}>
            Cancel
          </button>
          <button
            type="button"
            className={buttonClass('danger')}
            disabled={busy === 'disconnect'}
            onClick={async () => {
              await run('disconnect', () => facebookService.disconnect())
              setConfirmDisconnect(false)
            }}
          >
            {busy === 'disconnect' && <SpinnerIcon className="size-4 animate-spin" />}
            Disconnect
          </button>
        </div>
      </Modal>
    </div>
  )
}

function FacebookCard({
  data,
  busy,
  onConnect,
  onCheck,
  onDisconnect,
  onSubscribe,
  onSyncForms,
  onUpdateForm,
  onImport,
}: {
  data: FacebookOverview
  busy: string | null
  onConnect: () => void
  onCheck: () => void
  onDisconnect: () => void
  onSubscribe: (page: FacebookPage, on: boolean) => void
  onSyncForms: (page: FacebookPage) => void
  onUpdateForm: (form: FacebookLeadForm, input: { is_enabled?: boolean; assigned_user_id?: string | null }) => void
  onImport: (form: FacebookLeadForm) => void
}) {
  const integration = data.integration
  const needsReconnect = integration?.status === 'error' || data.pages.some((p) => p.status === 'error')

  const connectButton = (label: string, variant: 'primary' | 'secondary' = 'primary') => (
    <button type="button" className={buttonClass(variant)} onClick={onConnect} disabled={busy === 'connect' || !data.configured}>
      {busy === 'connect' ? <SpinnerIcon className="size-4 animate-spin" /> : <FacebookIcon className="size-4" />}
      {label}
    </button>
  )

  return (
    <Card>
      <div className="flex flex-col gap-4 border-b border-slate-100 p-5 lg:flex-row lg:items-start lg:justify-between">
        <div className="flex gap-3">
          <span className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-[#1877F2]/10 text-[#1877F2]">
            <FacebookIcon className="size-5" />
          </span>
          <div>
            <div className="flex flex-wrap items-center gap-2">
              <h2 className="text-base font-semibold text-slate-900">Facebook Lead Ads</h2>
              {integration && (needsReconnect ? <ReconnectBadge /> : <StatusBadge status="active" />)}
            </div>
            <p className="mt-0.5 text-sm text-slate-600">
              New leads from your Facebook &amp; Instagram Instant Forms arrive here within seconds, tagged with source “Facebook”.
            </p>
            {integration && (
              <p className="mt-1 text-xs text-slate-500">
                Connected as <span className="font-medium text-slate-700">{integration.facebook_user ?? 'Facebook user'}</span>
                {integration.connected_by && <> by {integration.connected_by}</>}
                {integration.connected_at && <> on {formatDate(integration.connected_at)}</>}
                {integration.last_checked_at && <> · Checked {formatDateTime(integration.last_checked_at)}</>}
              </p>
            )}
          </div>
        </div>
        {integration && (
          <div className="flex shrink-0 flex-wrap gap-2">
            <button type="button" className={buttonClass('secondary')} onClick={onCheck} disabled={busy === 'check'}>
              {busy === 'check' ? <SpinnerIcon className="size-4 animate-spin" /> : <RefreshIcon className="size-4" />}
              Check connection
            </button>
            {connectButton('Reconnect', 'secondary')}
            <button type="button" className={buttonClass('secondary')} onClick={onDisconnect}>
              Disconnect
            </button>
          </div>
        )}
      </div>

      <div className="space-y-5 p-5">
        {!data.configured && (
          <div className="flex gap-3 rounded-lg bg-amber-50 p-4 text-sm text-amber-900 ring-1 ring-amber-200">
            <AlertIcon className="size-5 shrink-0" />
            <p>Facebook integration has not been set up on this platform yet. Please contact support to enable it.</p>
          </div>
        )}

        {integration?.last_error && (
          <div className="flex flex-col gap-3 rounded-lg bg-amber-50 p-4 text-sm text-amber-900 ring-1 ring-amber-200 sm:flex-row sm:items-center sm:justify-between">
            <div className="flex gap-3">
              <AlertIcon className="size-5 shrink-0" />
              <p>{integration.last_error}</p>
            </div>
            {connectButton('Reconnect now')}
          </div>
        )}

        {!integration ? (
          <div className="grid gap-5 lg:grid-cols-2">
            <div>
              <h3 className="text-sm font-semibold text-slate-900">How it works</h3>
              <ol className="mt-2 list-decimal space-y-1.5 pl-5 text-sm text-slate-600">
                <li>Log in with the Facebook account that manages your Page.</li>
                <li>Choose the Pages whose lead forms should send leads here.</li>
                <li>Pick which forms to import and who gets each new lead.</li>
              </ol>
              <div className="mt-4">{connectButton('Connect Facebook')}</div>
              <p className="mt-3 text-xs text-slate-500">
                We use Meta’s official Graph API. Your Facebook password is never shared with us, and you can disconnect anytime.
              </p>
            </div>
            <div className="rounded-lg bg-slate-50 p-4">
              <h3 className="text-sm font-semibold text-slate-900">Permissions Facebook will ask for</h3>
              <ul className="mt-2 space-y-1.5">
                {data.required_permissions.map((p) => (
                  <li key={p} className="flex gap-2 text-sm text-slate-600">
                    <CheckIcon className="mt-0.5 size-4 shrink-0 text-emerald-600" />
                    <span>{PERMISSION_HELP[p] ?? p}</span>
                  </li>
                ))}
              </ul>
            </div>
          </div>
        ) : data.pages.length === 0 ? (
          <p className="text-sm text-slate-600">
            No Facebook Pages were shared. Click <strong>Reconnect</strong> and select your Pages in the Facebook window.
          </p>
        ) : (
          <div className="space-y-4">
            {integration.token_expires_at && (
              <p className="text-xs text-slate-500">Facebook login valid until {formatDate(integration.token_expires_at)}. We’ll email you before it needs renewing.</p>
            )}
            {data.pages.map((page) => (
              <PageBlock
                key={page.id}
                page={page}
                busy={busy}
                onSubscribe={onSubscribe}
                onSyncForms={onSyncForms}
                onUpdateForm={onUpdateForm}
                onImport={onImport}
              />
            ))}
          </div>
        )}
      </div>
    </Card>
  )
}

function PageBlock({
  page,
  busy,
  onSubscribe,
  onSyncForms,
  onUpdateForm,
  onImport,
}: {
  page: FacebookPage
  busy: string | null
  onSubscribe: (page: FacebookPage, on: boolean) => void
  onSyncForms: (page: FacebookPage) => void
  onUpdateForm: (form: FacebookLeadForm, input: { is_enabled?: boolean; assigned_user_id?: string | null }) => void
  onImport: (form: FacebookLeadForm) => void
}) {
  const members = useWorkspaceMembers()
  const usable = page.status === 'active'
  const pageBusy = busy === `page-${page.id}`

  return (
    <div className="rounded-lg ring-1 ring-slate-200">
      <div className="flex flex-col gap-3 p-4 sm:flex-row sm:items-center sm:justify-between">
        <div className="min-w-0">
          <div className="flex flex-wrap items-center gap-2">
            <h3 className="truncate text-sm font-semibold text-slate-900">{page.name}</h3>
            {page.status === 'error' ? (
              <ReconnectBadge />
            ) : page.status === 'disconnected' ? (
              <StatusBadge status="inactive" />
            ) : page.is_subscribed ? (
              <span className="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-700 ring-1 ring-emerald-600/20 ring-inset">
                <span className="size-1.5 rounded-full bg-emerald-500" /> Receiving leads
              </span>
            ) : null}
          </div>
          <p className="mt-0.5 text-xs text-slate-500">
            {page.last_lead_at ? `Last lead ${formatDateTime(page.last_lead_at)}` : 'No leads received yet'}
          </p>
          {page.last_error && page.status !== 'active' && <p className="mt-1 text-xs text-amber-700">{page.last_error}</p>}
        </div>
        <div className="flex flex-wrap gap-2">
          {page.is_subscribed && usable && (
            <button type="button" className={buttonClass('secondary')} onClick={() => onSyncForms(page)} disabled={busy === `sync-${page.id}`}>
              {busy === `sync-${page.id}` ? <SpinnerIcon className="size-4 animate-spin" /> : <RefreshIcon className="size-4" />}
              Refresh forms
            </button>
          )}
          {page.is_subscribed ? (
            <button type="button" className={buttonClass('secondary')} onClick={() => onSubscribe(page, false)} disabled={pageBusy}>
              {pageBusy && <SpinnerIcon className="size-4 animate-spin" />}
              Stop leads
            </button>
          ) : usable ? (
            <button type="button" className={buttonClass('primary')} onClick={() => onSubscribe(page, true)} disabled={pageBusy}>
              {pageBusy && <SpinnerIcon className="size-4 animate-spin" />}
              Receive leads
            </button>
          ) : null}
        </div>
      </div>

      {page.is_subscribed && (
        <div className="border-t border-slate-100">
          {page.forms.length === 0 ? (
            <p className="p-4 text-sm text-slate-500">No lead forms found on this Page yet. Create an Instant Form in Meta Ads Manager, then click Refresh forms.</p>
          ) : (
            <div className="overflow-x-auto">
              <table className="min-w-full divide-y divide-slate-100 text-sm">
                <thead className="bg-slate-50 text-left text-xs font-medium tracking-wide whitespace-nowrap text-slate-500 uppercase">
                  <tr>
                    <th className="px-4 py-2">Import</th>
                    <th className="px-4 py-2">Lead form</th>
                    <th className="px-4 py-2">Assign new leads to</th>
                    <th className="px-4 py-2 text-right">Leads</th>
                    <th className="px-4 py-2 text-right">Duplicates</th>
                    <th className="px-4 py-2" />
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {page.forms.map((form) => {
                    const formBusy = busy === `form-${form.id}`
                    return (
                      <tr key={form.id} className={form.is_enabled ? '' : 'bg-slate-50/60 text-slate-500'}>
                        <td className="px-4 py-3">
                          <input
                            type="checkbox"
                            className="size-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500"
                            checked={form.is_enabled}
                            disabled={formBusy}
                            aria-label={`Import leads from ${form.name}`}
                            onChange={(e) => onUpdateForm(form, { is_enabled: e.target.checked })}
                          />
                        </td>
                        <td className="min-w-52 px-4 py-3">
                          <div className="font-medium text-slate-900">{form.name}</div>
                          <div className="text-xs text-slate-500">
                            {form.fb_status && form.fb_status !== 'ACTIVE' ? `${form.fb_status.toLowerCase()} · ` : ''}
                            {form.last_lead_at ? `Last lead ${formatDateTime(form.last_lead_at)}` : 'No leads yet'}
                          </div>
                        </td>
                        <td className="px-4 py-3">
                          <select
                            className={`${selectClass} w-44`}
                            value={form.assigned_user?.id ?? ''}
                            disabled={formBusy}
                            aria-label={`Assignee for ${form.name}`}
                            onChange={(e) => onUpdateForm(form, { assigned_user_id: e.target.value || null })}
                          >
                            <option value="">Unassigned</option>
                            {form.assigned_user && !members.some((m) => m.id === form.assigned_user?.id) && (
                              <option value={form.assigned_user.id}>{form.assigned_user.name}</option>
                            )}
                            {members.map((m) => (
                              <option key={m.id} value={m.id}>
                                {m.name}
                              </option>
                            ))}
                          </select>
                        </td>
                        <td className="px-4 py-3 text-right tabular-nums">{formatNumber(form.leads_count)}</td>
                        <td className="px-4 py-3 text-right tabular-nums">{formatNumber(form.duplicates_count)}</td>
                        <td className="px-4 py-3 text-right">
                          <button
                            type="button"
                            className={buttonClass('secondary')}
                            onClick={() => onImport(form)}
                            disabled={!form.is_enabled || !usable || busy === `import-${form.id}`}
                            title="Fetch recent leads from this form (no duplicates are created)"
                          >
                            {busy === `import-${form.id}` ? <SpinnerIcon className="size-4 animate-spin" /> : <DownloadIcon className="size-4" />}
                            Import
                          </button>
                        </td>
                      </tr>
                    )
                  })}
                </tbody>
              </table>
            </div>
          )}
        </div>
      )}
    </div>
  )
}

function ReconnectBadge() {
  return (
    <span className="inline-flex items-center rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-800 ring-1 ring-amber-600/20 ring-inset">
      Needs reconnect
    </span>
  )
}
