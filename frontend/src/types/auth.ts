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
  status: 'trialing' | 'active' | 'past_due' | 'suspended' | 'cancelled'
  trial_ends_at: string | null
  timezone: string
  currency: string
}

export type RoleSlug = 'owner' | 'admin' | 'manager' | 'agent'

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

export interface MessageResponse {
  message: string
  verified?: boolean
}
