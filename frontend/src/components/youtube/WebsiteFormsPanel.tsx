import { useState, type FormEvent } from 'react'
import { CopyIcon, PencilIcon, PlusIcon, RefreshIcon, SpinnerIcon, TrashIcon } from '@/components/icons'
import { Card, CardHeader, EmptyBlock, ErrorBlock, LoadingBlock, Modal } from '@/components/ui/panel'
import { useApiData } from '@/hooks/useApiData'
import { useWorkspaceMembers } from '@/hooks/useWorkspaceMembers'
import { getErrorMessage } from '@/lib/api'
import { copyText } from '@/lib/clipboard'
import { formatDateTime, formatNumber } from '@/lib/format'
import { inputClass } from '@/lib/formStyles'
import { buttonClass, selectClass } from '@/lib/uiStyles'
import { youtubeService } from '@/services/youtubeService'
import type { WebsiteForm, WebsiteFormInput } from '@/types/youtube'

function snippet(form: WebsiteForm): string {
  return `<form data-crm-form="${form.public_key}">
  <input name="name" placeholder="Your name">
  <input name="phone" placeholder="Phone number" required>
  <input name="email" type="email" placeholder="Email (optional)">
  <textarea name="message" placeholder="What do you need?"></textarea>
  <input name="_hp" style="display:none" tabindex="-1" autocomplete="off">
  <button type="submit">Send</button>
  <p data-crm-message></p>
</form>
<script src="${form.embed_url}" async></script>`
}

/** Website forms: customer की website का form → CRM lead (UTM / YouTube click id के साथ) */
export function WebsiteFormsPanel({ canManage, onNotice }: { canManage: boolean; onNotice: (tone: 'success' | 'error', text: string) => void }) {
  const forms = useApiData(() => youtubeService.forms(), 'yt-forms')
  const [editing, setEditing] = useState<WebsiteForm | 'new' | null>(null)
  const [codeFor, setCodeFor] = useState<WebsiteForm | null>(null)
  const [confirm, setConfirm] = useState<{ form: WebsiteForm; action: 'delete' | 'rotate' } | null>(null)
  const [busy, setBusy] = useState(false)

  async function runConfirm() {
    if (!confirm) return
    setBusy(true)
    try {
      if (confirm.action === 'delete') {
        onNotice('success', await youtubeService.deleteForm(confirm.form.id))
      } else {
        const res = await youtubeService.rotateFormKey(confirm.form.id)
        onNotice('success', res.message)
        setCodeFor(res.data)
      }
      setConfirm(null)
      forms.reload()
    } catch (e) {
      onNotice('error', getErrorMessage(e))
    } finally {
      setBusy(false)
    }
  }

  return (
    <Card>
      <CardHeader
        title="Website forms"
        description="Add a lead form to your website. Submissions become leads, and visitors who came from a tracking link are attributed to the YouTube video."
        actions={
          canManage && (
            <button type="button" className={buttonClass('primary')} onClick={() => setEditing('new')}>
              <PlusIcon className="size-4" />
              New form
            </button>
          )
        }
      />
      {forms.loading && !forms.data ? (
        <LoadingBlock />
      ) : forms.error ? (
        <ErrorBlock message={forms.error} onRetry={forms.reload} />
      ) : !forms.data?.length ? (
        <EmptyBlock title="No website forms yet" description="Create a form, then paste its code on the page your tracking links point to." />
      ) : (
        <ul className="divide-y divide-slate-100">
          {forms.data.map((f) => (
            <li key={f.id} className="flex flex-col gap-3 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
              <div className="min-w-0">
                <p className="font-medium text-slate-900">
                  {f.name}
                  {!f.is_active && <span className="ml-2 rounded bg-slate-100 px-1.5 py-0.5 text-xs font-normal text-slate-600">Off</span>}
                </p>
                <p className="mt-0.5 text-xs text-slate-500">
                  {formatNumber(f.submissions_count)} submissions · last {f.last_submission_at ? formatDateTime(f.last_submission_at) : 'never'} ·{' '}
                  {f.allowed_domains.length ? f.allowed_domains.join(', ') : 'any website'}
                  {f.assigned_user && ` · assigned to ${f.assigned_user.name}`}
                </p>
              </div>
              <div className="flex shrink-0 items-center gap-1">
                <button type="button" className={buttonClass('secondary')} onClick={() => setCodeFor(f)}>
                  Get code
                </button>
                {canManage && (
                  <>
                    <button type="button" onClick={() => setEditing(f)} className="rounded p-1.5 text-slate-500 hover:bg-slate-100" aria-label={`Edit ${f.name}`}>
                      <PencilIcon className="size-4" />
                    </button>
                    <button type="button" onClick={() => setConfirm({ form: f, action: 'rotate' })} className="rounded p-1.5 text-slate-500 hover:bg-slate-100" aria-label={`New key for ${f.name}`} title="Create a new form key">
                      <RefreshIcon className="size-4" />
                    </button>
                    <button type="button" onClick={() => setConfirm({ form: f, action: 'delete' })} className="rounded p-1.5 text-slate-500 hover:bg-rose-50 hover:text-rose-600" aria-label={`Delete ${f.name}`}>
                      <TrashIcon className="size-4" />
                    </button>
                  </>
                )}
              </div>
            </li>
          ))}
        </ul>
      )}

      {editing && (
        <FormModal
          form={editing === 'new' ? null : editing}
          onClose={() => setEditing(null)}
          onSaved={(msg, saved) => {
            setEditing(null)
            onNotice('success', msg)
            forms.reload()
            if (editing === 'new') setCodeFor(saved)
          }}
        />
      )}

      <Modal title={`Website code – ${codeFor?.name ?? ''}`} open={codeFor !== null} onClose={() => setCodeFor(null)} wide>
        {codeFor && (
          <div className="space-y-4 text-sm">
            <p className="text-slate-600">
              Paste this on the page your tracking links point to. Style it like the rest of your site — only the <span className="font-mono">name</span> attributes matter. The script remembers UTM tags and the YouTube click id for 30 days, without third-party cookies.
            </p>
            <pre className="max-h-72 overflow-auto rounded-lg bg-slate-900 p-4 text-xs leading-relaxed text-slate-100">{snippet(codeFor)}</pre>
            <div className="flex flex-wrap items-center justify-between gap-2">
              <p className="text-xs text-slate-500">
                Already have a form? POST JSON fields <span className="font-mono">name, phone, email, message, utm_*, ytc</span> to <span className="font-mono break-all">{codeFor.submit_url}</span>
              </p>
              <button type="button" className={buttonClass('primary')} onClick={() => copyText(snippet(codeFor), (m, ok) => onNotice(ok ? 'success' : 'error', m))}>
                <CopyIcon className="size-4" />
                Copy code
              </button>
            </div>
          </div>
        )}
      </Modal>

      <Modal title={confirm?.action === 'delete' ? 'Delete website form?' : 'Create a new form key?'} open={confirm !== null} onClose={() => setConfirm(null)}>
        <p className="text-sm text-slate-600">
          {confirm?.action === 'delete'
            ? `“${confirm.form.name}” will stop accepting submissions. Leads it collected are kept.`
            : 'Use this if spam is coming through. The code currently on your website will stop working until you paste the new code.'}
        </p>
        <div className="mt-5 flex justify-end gap-2">
          <button type="button" className={buttonClass('secondary')} onClick={() => setConfirm(null)}>
            Cancel
          </button>
          <button type="button" className={buttonClass(confirm?.action === 'delete' ? 'danger' : 'primary')} onClick={runConfirm} disabled={busy}>
            {busy && <SpinnerIcon className="size-4 animate-spin" />}
            {confirm?.action === 'delete' ? 'Delete form' : 'Create new key'}
          </button>
        </div>
      </Modal>
    </Card>
  )
}

function FormModal({ form, onClose, onSaved }: { form: WebsiteForm | null; onClose: () => void; onSaved: (message: string, saved: WebsiteForm) => void }) {
  const members = useWorkspaceMembers()
  const [name, setName] = useState(form?.name ?? '')
  const [domains, setDomains] = useState((form?.allowed_domains ?? []).join(', '))
  const [assignee, setAssignee] = useState(form?.assigned_user?.id ?? '')
  const [redirect, setRedirect] = useState(form?.redirect_url ?? '')
  const [active, setActive] = useState(form?.is_active ?? true)
  const [error, setError] = useState<string | null>(null)
  const [saving, setSaving] = useState(false)

  async function submit(e: FormEvent) {
    e.preventDefault()
    setSaving(true)
    setError(null)
    const input: WebsiteFormInput = {
      name,
      allowed_domains: domains.split(/[\s,]+/).map((d) => d.trim().replace(/^https?:\/\//, '').replace(/\/.*$/, '')).filter(Boolean),
      assigned_user_id: assignee || null,
      redirect_url: redirect || null,
      is_active: active,
    }
    try {
      const res = await youtubeService.saveForm(input, form?.id)
      onSaved(res.message, res.data)
    } catch (err) {
      setError(getErrorMessage(err))
    } finally {
      setSaving(false)
    }
  }

  return (
    <Modal title={form ? 'Edit website form' : 'New website form'} open onClose={onClose}>
      <form onSubmit={submit} className="space-y-4 text-sm">
        {error && <p className="rounded-lg bg-rose-50 px-3 py-2 text-rose-700">{error}</p>}
        <div>
          <label htmlFor="wf-name" className="block font-medium text-slate-700">
            Form name
          </label>
          <input id="wf-name" value={name} onChange={(e) => setName(e.target.value)} required placeholder="Contact page" className={`${inputClass(false)} mt-1`} />
        </div>
        <div>
          <label htmlFor="wf-domains" className="block font-medium text-slate-700">
            Allowed websites
          </label>
          <input id="wf-domains" value={domains} onChange={(e) => setDomains(e.target.value)} placeholder="yourwebsite.com, shop.yourwebsite.com" className={`${inputClass(false)} mt-1`} />
          <p className="mt-1 text-xs text-slate-500">Recommended. Only these sites (and their subdomains) can submit. Leave empty to allow any site.</p>
        </div>
        <div>
          <label htmlFor="wf-assignee" className="block font-medium text-slate-700">
            Assign new leads to
          </label>
          <select id="wf-assignee" value={assignee} onChange={(e) => setAssignee(e.target.value)} className={`${selectClass} mt-1`}>
            <option value="">Use lead assignment rules</option>
            {members.map((m) => (
              <option key={m.id} value={m.id}>
                {m.name}
              </option>
            ))}
          </select>
        </div>
        <div>
          <label htmlFor="wf-redirect" className="block font-medium text-slate-700">
            Thank-you page (optional)
          </label>
          <input id="wf-redirect" value={redirect} onChange={(e) => setRedirect(e.target.value)} placeholder="https://yourwebsite.com/thank-you" className={`${inputClass(false)} mt-1`} />
          <p className="mt-1 text-xs text-slate-500">Only used by plain HTML forms that post without the script.</p>
        </div>
        {form && (
          <label className="flex items-center gap-2 text-slate-700">
            <input type="checkbox" checked={active} onChange={(e) => setActive(e.target.checked)} className="size-4 rounded border-slate-300" />
            Accept submissions
          </label>
        )}
        <div className="flex justify-end gap-2">
          <button type="button" className={buttonClass('secondary')} onClick={onClose}>
            Cancel
          </button>
          <button type="submit" className={buttonClass('primary')} disabled={saving}>
            {saving && <SpinnerIcon className="size-4 animate-spin" />}
            {form ? 'Save changes' : 'Create form'}
          </button>
        </div>
      </form>
    </Modal>
  )
}
