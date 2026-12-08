import { useState, type FormEvent } from 'react'
import { FormField } from '@/components/forms/FormField'
import { SpinnerIcon } from '@/components/icons'
import { Modal, Notice } from '@/components/ui/panel'
import { getErrorMessage, getValidationErrors } from '@/lib/api'
import { inputClass } from '@/lib/formStyles'
import { buttonClass } from '@/lib/uiStyles'
import { teamService } from '@/services/teamService'
import type { MatrixColumn, PermissionGroup, RoleDetail } from '@/types/team'

const COLUMNS: { key: MatrixColumn; label: string }[] = [
  { key: 'view', label: 'View' },
  { key: 'create', label: 'Create' },
  { key: 'edit', label: 'Edit' },
  { key: 'delete', label: 'Delete' },
  { key: 'export', label: 'Export' },
]

/**
 * Role editor — permission matrix (module × View/Create/Edit/Delete/Export) + हर module की बाकी permissions।
 * mode 'view' = system role (सिर्फ़ देखना); 'create' में `base` से copy कर सकते हैं।
 * जो permission आपके पास नहीं, वो disabled (server भी यही जाँचता है — escalation नहीं)।
 */
export function RoleEditorModal({
  mode,
  role,
  groups,
  grantable,
  onClose,
  onSaved,
}: {
  mode: 'create' | 'edit' | 'view'
  role: RoleDetail | null
  groups: PermissionGroup[]
  grantable: string[]
  onClose: () => void
  onSaved: (message: string) => void
}) {
  const readOnly = mode === 'view'
  const [name, setName] = useState(mode === 'edit' ? (role?.name ?? '') : mode === 'create' && role ? `${role.name} copy` : (role?.name ?? ''))
  const [description, setDescription] = useState(mode === 'view' ? (role?.description ?? '') : mode === 'edit' ? (role?.description ?? '') : '')
  const [selected, setSelected] = useState<Set<string>>(
    // Copy से नया role: सिर्फ़ वो permissions जो आप दे सकते हैं; edit/view: role की असली permissions
    () => new Set((role?.permissions ?? []).filter((p) => mode !== 'create' || grantable.includes(p))),
  )
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const canGrant = (perm: string) => !readOnly && grantable.includes(perm)

  function toggle(perm: string) {
    if (!canGrant(perm)) return
    setSelected((prev) => {
      const next = new Set(prev)
      if (next.has(perm)) next.delete(perm)
      else next.add(perm)
      return next
    })
  }

  function toggleRow(group: PermissionGroup) {
    const perms = [...Object.values(group.columns), ...group.more].filter((p) => p !== null).map((p) => p.name).filter(canGrant)
    const allOn = perms.every((p) => selected.has(p))
    setSelected((prev) => {
      const next = new Set(prev)
      perms.forEach((p) => (allOn ? next.delete(p) : next.add(p)))
      return next
    })
  }

  async function submit(e: FormEvent) {
    e.preventDefault()
    setBusy(true)
    setErrors({})
    setError(null)
    const input = { name: name.trim(), description: description.trim() || null, permissions: [...selected] }
    try {
      if (mode === 'edit' && role) await teamService.updateRole(role.id, input)
      else await teamService.createRole(input)
      onSaved(mode === 'edit' ? 'Role updated.' : 'Role created.')
    } catch (err) {
      const fields = getValidationErrors(err)
      if (fields) {
        setErrors(fields)
        if (fields.permissions) setError(fields.permissions)
      } else setError(getErrorMessage(err))
      setBusy(false)
    }
  }

  const title = readOnly ? `${role?.name} permissions` : mode === 'edit' ? `Edit role: ${role?.name}` : 'New custom role'

  return (
    <Modal title={title} open onClose={onClose} wide>
      <form onSubmit={(e) => void submit(e)} className="space-y-4" noValidate>
        {error && <Notice tone="error">{error}</Notice>}
        {readOnly ? (
          <p className="text-sm text-slate-600">
            {role?.description} Built-in roles can't be changed — create a custom role to adjust permissions.
          </p>
        ) : (
          <div className="grid gap-4 sm:grid-cols-2">
            <FormField id="role-name" label="Role name" error={errors.name}>
              <input id="role-name" value={name} onChange={(e) => setName(e.target.value)} className={inputClass(!!errors.name)} maxLength={50} placeholder="e.g. Telecaller" />
            </FormField>
            <FormField id="role-description" label="Description (optional)" error={errors.description}>
              <input
                id="role-description"
                value={description}
                onChange={(e) => setDescription(e.target.value)}
                className={inputClass(!!errors.description)}
                maxLength={255}
              />
            </FormField>
          </div>
        )}

        <div className="overflow-x-auto rounded-lg ring-1 ring-slate-200">
          <table className="w-full min-w-[640px] text-sm">
            <thead className="bg-slate-50 text-xs font-medium tracking-wide text-slate-500 uppercase">
              <tr>
                <th className="px-3 py-2 text-left">Module</th>
                {COLUMNS.map((c) => (
                  <th key={c.key} className="w-16 px-2 py-2 text-center">
                    {c.label}
                  </th>
                ))}
                <th className="px-3 py-2 text-left">More</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {groups.map((g) => (
                <tr key={g.group} className="align-top">
                  <td className="px-3 py-2.5">
                    {readOnly ? (
                      <span className="font-medium text-slate-800">{g.label}</span>
                    ) : (
                      <button type="button" onClick={() => toggleRow(g)} className="font-medium text-slate-800 hover:text-brand-700" title="Toggle all in this module">
                        {g.label}
                      </button>
                    )}
                  </td>
                  {COLUMNS.map((c) => {
                    const perm = g.columns[c.key]
                    return (
                      <td key={c.key} className="px-2 py-2.5 text-center">
                        {perm ? (
                          <input
                            type="checkbox"
                            aria-label={`${g.label}: ${c.label}`}
                            title={perm.description ?? perm.name}
                            checked={selected.has(perm.name)}
                            disabled={!canGrant(perm.name)}
                            onChange={() => toggle(perm.name)}
                            className="size-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500 disabled:opacity-40"
                          />
                        ) : (
                          <span className="text-slate-300">—</span>
                        )}
                      </td>
                    )
                  })}
                  <td className="px-3 py-2">
                    <div className="flex flex-wrap gap-1.5">
                      {g.more.map((p) => {
                        const on = selected.has(p.name)
                        return (
                          <label
                            key={p.name}
                            title={p.name}
                            className={`inline-flex items-center gap-1.5 rounded-md px-2 py-1 text-xs ring-1 ring-inset ${
                              on ? 'bg-brand-50 text-brand-800 ring-brand-200' : 'bg-white text-slate-600 ring-slate-200'
                            } ${canGrant(p.name) ? 'cursor-pointer' : 'opacity-60'}`}
                          >
                            <input
                              type="checkbox"
                              checked={on}
                              disabled={!canGrant(p.name)}
                              onChange={() => toggle(p.name)}
                              className="size-3.5 rounded border-slate-300 text-brand-600 focus:ring-brand-500"
                            />
                            {p.description ?? p.name}
                          </label>
                        )
                      })}
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>

        {!readOnly && (
          <p className="text-xs text-slate-500">
            Without <span className="font-medium">View all</span>, members see only the leads and contacts assigned to them. Greyed-out
            permissions are ones you don't have yourself.
          </p>
        )}

        <div className="flex items-center justify-between gap-2">
          <span className="text-xs text-slate-500">{selected.size} permissions selected</span>
          <div className="flex gap-2">
            <button type="button" onClick={onClose} className={buttonClass('secondary')}>
              {readOnly ? 'Close' : 'Cancel'}
            </button>
            {!readOnly && (
              <button type="submit" disabled={busy || !name.trim() || selected.size === 0} className={buttonClass('primary')}>
                {busy && <SpinnerIcon className="size-4 animate-spin" />}
                {mode === 'edit' ? 'Save role' : 'Create role'}
              </button>
            )}
          </div>
        </div>
      </form>
    </Modal>
  )
}
