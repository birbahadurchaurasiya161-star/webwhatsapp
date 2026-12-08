import { useState } from 'react'
import { PencilIcon, PlusIcon, ShieldIcon, SpinnerIcon, TrashIcon } from '@/components/icons'
import { Card, CardHeader, ErrorBlock, LoadingBlock, Modal, Notice } from '@/components/ui/panel'
import { useApiData } from '@/hooks/useApiData'
import { getErrorMessage } from '@/lib/api'
import { buttonClass } from '@/lib/uiStyles'
import { teamService } from '@/services/teamService'
import type { RoleDetail } from '@/types/team'
import { RoleEditorModal } from './RoleEditorModal'

type Editor = { mode: 'create' | 'edit' | 'view'; role: RoleDetail | null }

/** Roles & permissions — system roles (सिर्फ़ देखना / copy) + इस workspace के custom roles */
export function RolesPanel({ onChanged }: { onChanged: () => void }) {
  const { data, error, loading, reload } = useApiData(() => teamService.roles(), 'team-roles')
  const [editor, setEditor] = useState<Editor | null>(null)
  const [deleting, setDeleting] = useState<RoleDetail | null>(null)
  const [notice, setNotice] = useState<string | null>(null)

  if (error) return <ErrorBlock message={error} onRetry={reload} />
  if (loading && !data) return <LoadingBlock />
  if (!data) return null

  const canManage = data.meta.abilities.manage
  const system = data.data.filter((r) => r.is_system)
  const custom = data.data.filter((r) => !r.is_system)

  function saved(message: string) {
    setEditor(null)
    setDeleting(null)
    setNotice(message)
    reload()
    onChanged()
  }

  const row = (r: RoleDetail) => (
    <li key={r.id} className="flex flex-wrap items-center justify-between gap-3 px-5 py-3">
      <div className="min-w-0">
        <p className="flex items-center gap-2 text-sm font-medium text-slate-900">
          {r.name}
          {r.is_mine && <span className="rounded-full bg-brand-50 px-2 py-0.5 text-xs font-medium text-brand-700">Your role</span>}
        </p>
        <p className="mt-0.5 text-xs text-slate-500">
          {r.description ? `${r.description} · ` : ''}
          {r.permissions.length} permissions · {r.members_count} {r.members_count === 1 ? 'member' : 'members'}
        </p>
      </div>
      <div className="flex shrink-0 gap-2">
        <button type="button" onClick={() => setEditor({ mode: 'view', role: r })} className={buttonClass('secondary')}>
          View
        </button>
        {canManage && r.is_system && r.slug !== 'owner' && (
          <button type="button" onClick={() => setEditor({ mode: 'create', role: r })} className={buttonClass('secondary')} title="Start a custom role from these permissions">
            Copy
          </button>
        )}
        {canManage && !r.is_system && !r.is_mine && (
          <>
            <button type="button" onClick={() => setEditor({ mode: 'edit', role: r })} className={buttonClass('secondary')} aria-label={`Edit ${r.name}`}>
              <PencilIcon className="size-4" />
              Edit
            </button>
            <button type="button" onClick={() => setDeleting(r)} className={buttonClass('secondary')} aria-label={`Delete ${r.name}`}>
              <TrashIcon className="size-4 text-rose-600" />
            </button>
          </>
        )}
      </div>
    </li>
  )

  return (
    <div className="space-y-6">
      {notice && <Notice tone="success">{notice}</Notice>}

      <Card>
        <CardHeader
          title="Custom roles"
          description="Mix exactly the permissions a job needs — e.g. a telecaller who can only view and edit their own leads."
          actions={
            canManage && (
              <button type="button" onClick={() => setEditor({ mode: 'create', role: null })} className={buttonClass('primary')}>
                <PlusIcon className="size-4" />
                New role
              </button>
            )
          }
        />
        {custom.length === 0 ? (
          <div className="flex items-center gap-3 px-5 py-6 text-sm text-slate-500">
            <ShieldIcon className="size-5 text-slate-400" />
            No custom roles yet.{canManage ? ' Create one, or copy a built-in role to start.' : ''}
          </div>
        ) : (
          <ul className="divide-y divide-slate-100">{custom.map(row)}</ul>
        )}
      </Card>

      <Card>
        <CardHeader title="Built-in roles" description="Available in every workspace. They can't be edited." />
        <ul className="divide-y divide-slate-100">{system.map(row)}</ul>
      </Card>

      {editor && (
        <RoleEditorModal
          mode={editor.mode}
          role={editor.role}
          groups={data.meta.groups}
          grantable={data.meta.grantable}
          onClose={() => setEditor(null)}
          onSaved={saved}
        />
      )}
      {deleting && <DeleteRoleModal role={deleting} onClose={() => setDeleting(null)} onDeleted={() => saved('Role deleted.')} />}
    </div>
  )
}

function DeleteRoleModal({ role, onClose, onDeleted }: { role: RoleDetail; onClose: () => void; onDeleted: () => void }) {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)

  async function confirm() {
    setBusy(true)
    setError(null)
    try {
      await teamService.deleteRole(role.id)
      onDeleted()
    } catch (e) {
      setError(getErrorMessage(e))
      setBusy(false)
    }
  }

  return (
    <Modal title="Delete role?" open onClose={onClose}>
      <div className="space-y-4">
        {error && <Notice tone="error">{error}</Notice>}
        <p className="text-sm text-slate-600">
          <span className="font-medium text-slate-900">{role.name}</span> will be deleted.
          {role.members_count > 0 && ` Move its ${role.members_count} member(s) to another role first.`}
        </p>
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={buttonClass('secondary')}>
            Cancel
          </button>
          <button type="button" onClick={() => void confirm()} disabled={busy} className={buttonClass('danger')}>
            {busy && <SpinnerIcon className="size-4 animate-spin" />}
            Delete role
          </button>
        </div>
      </div>
    </Modal>
  )
}
