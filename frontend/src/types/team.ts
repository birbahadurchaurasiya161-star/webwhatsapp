/** Team Management — GET /team, /team/roles, /invitations/{token} */

export interface RoleRef {
  id: number
  name: string
  slug: string
}

export interface TeamMember {
  id: string // user ULID
  name: string
  email: string
  role: RoleRef
  status: 'active' | 'suspended' | 'invited'
  is_owner: boolean
  is_me: boolean
  joined_at: string | null
  last_login_at: string | null
  invited_by: string | null
  leads_count: number
  contacts_count: number
}

export interface TeamInvitation {
  id: string
  email: string
  name: string | null
  role: RoleRef | null
  invited_by: string | null
  expires_at: string
  is_expired: boolean
  sent_at: string | null
}

export interface TeamOverview {
  data: { members: TeamMember[]; invitations: TeamInvitation[] }
  meta: {
    abilities: { invite: boolean; update: boolean; remove: boolean; manage_roles: boolean }
    seats: { used: number; limit: number | null }
    assignable_roles: (RoleRef & { is_system: boolean })[]
  }
}

export interface RoleDetail extends RoleRef {
  description: string | null
  is_system: boolean
  permissions: string[]
  members_count: number
  is_mine: boolean
}

export interface PermissionEntry {
  name: string
  description: string | null
}

export type MatrixColumn = 'view' | 'create' | 'edit' | 'delete' | 'export'

export interface PermissionGroup {
  group: string
  label: string
  columns: Record<MatrixColumn, PermissionEntry | null>
  more: PermissionEntry[]
}

export interface RoleList {
  data: RoleDetail[]
  meta: { abilities: { manage: boolean }; groups: PermissionGroup[]; grantable: string[] }
}

export interface RoleInput {
  name: string
  description?: string | null
  permissions: string[]
}

export interface InvitationInfo {
  email: string
  name: string | null
  business: string
  role: string | null
  invited_by: string | null
  expires_at: string
  account_exists: boolean
  logged_in_as: string | null
}
