// Auth API के TypeScript types
// (backend/app/Http/Resources/UserResource.php और TenantResource.php से मेल खाते हैं)

export interface User {
  id: string // ULID — database की असली numeric id कभी frontend पर नहीं आती
  name: string
  email: string
  phone: string | null
  email_verified: boolean
  created_at: string
}

export interface Tenant {
  id: string
  name: string
  slug: string
  status: 'trialing' | 'active' | 'suspended' | 'canceled'
  trial_ends_at: string | null
  timezone: string
  currency: string
}

/** System roles + custom roles (workspace अपने roles बना सकता है — slug कुछ भी) */
export type RoleSlug = 'owner' | 'admin' | 'manager' | 'agent' | (string & {})

export interface AuthSession {
  user: User
  tenant: Tenant | null
  role: RoleSlug | null
}

export interface RegisterPayload {
  name: string
  business_name: string
  email: string
  phone: string
  password: string
  password_confirmation: string
}

export interface RegisterResponse extends AuthSession {
  message: string
}

export interface LoginPayload {
  email: string
  password: string
  remember: boolean
}

export interface LoginResponse extends AuthSession {
  message: string
}

export interface WorkspaceMember {
  id: string
  name: string
  email: string
  role: RoleSlug
  status: 'invited' | 'active' | 'suspended'
}

export interface WorkspaceDetails extends AuthSession {
  members: WorkspaceMember[]
}

export interface ResetPasswordPayload {
  token: string
  email: string
  password: string
  password_confirmation: string
}

export interface MessageResponse {
  message: string
  verified?: boolean
}
