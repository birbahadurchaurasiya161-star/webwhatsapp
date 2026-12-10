// Super Admin API के types (backend/app/Http/Controllers/Api/V1/Admin/* से मेल खाते हैं)

export type TenantStatus = 'trialing' | 'active' | 'suspended' | 'canceled'
export type SubscriptionStatus = 'trialing' | 'active' | 'past_due' | 'canceled' | 'expired'
export type BillingCycle = 'monthly' | 'yearly'
export type UserStatus = 'active' | 'disabled'

export interface AdminUser {
  id: string
  name: string
  email: string
  is_super_admin: true
  last_login_at: string | null
  two_factor_enabled: boolean
  /** true = 2FA के बिना panel नहीं खुलता (production default) */
  two_factor_required: boolean
}

export interface Paginated<T> {
  data: T[]
  current_page?: number
  last_page?: number
  per_page?: number
  total?: number
  from?: number | null
  to?: number | null
  /** Laravel API Resource collections pagination को meta में देते हैं */
  meta?: { current_page: number; last_page: number; per_page: number; total: number; from: number | null; to: number | null }
}

export interface AdminTenant {
  id: string
  name: string
  slug: string
  email: string | null
  phone: string | null
  country_code: string
  timezone: string
  currency: string
  status: TenantStatus
  trial_ends_at: string | null
  created_at: string | null
  owner: { id: string; name: string; email: string } | null
  subscription: {
    plan: string | null
    plan_slug: string | null
    plan_id: number
    status: SubscriptionStatus
    billing_cycle: BillingCycle
    amount: number
    currency: string
    trial_ends_at: string | null
    current_period_end: string | null
  } | null
  counts: Partial<Record<'users' | 'contacts' | 'leads' | 'whatsapp_accounts' | 'conversations', number>>
}

export interface TenantMember {
  id: string
  name: string
  email: string
  role: string
  membership_status: string
  user_status: UserStatus
  email_verified: boolean
  last_login_at: string | null
}

export interface DashboardStats {
  businesses: { total: number; by_status: Record<TenantStatus, number>; new_this_month: number }
  users: { total: number; active: number; verified: number }
  subscriptions: {
    active: number
    trialing: number
    by_status: Record<SubscriptionStatus, number>
    mrr: number
    currency: string
    by_plan: { plan: string; slug: string; count: number }[]
  }
  leads: { total: number; last_30_days: number }
  whatsapp_accounts: { total: number; by_status: Record<string, number> }
  signups_trend: { date: string; businesses: number }[]
  recent_businesses: AdminTenant[]
  generated_at: string
}

export interface AdminCustomerUser {
  id: string
  name: string
  email: string
  phone: string | null
  status: UserStatus
  email_verified: boolean
  last_login_at: string | null
  created_at: string | null
  businesses: { id: string; name: string; status: TenantStatus; role: string }[]
}

export interface Plan {
  id: number
  name: string
  slug: string
  description: string | null
  price_monthly: number
  price_yearly: number
  currency: string
  trial_days: number
  max_users: number | null
  max_contacts: number | null
  max_whatsapp_numbers: number | null
  max_campaigns_per_month: number | null
  max_leads: number | null
  features: Record<string, boolean>
  is_active: boolean
  sort_order: number
  active_subscriptions: number
}

export type PlanPayload = Omit<Plan, 'id' | 'active_subscriptions'>

export interface SystemSettings {
  platform_name: string
  support_email: string | null
  registration_enabled: boolean
  default_plan: string
  /** Billing page पर payment request के साथ (bank / UPI details) */
  billing_instructions: string | null
  /** Invoice पर seller — खाली name = platform name; GSTIN optional */
  invoice_seller_name: string | null
  invoice_seller_address: string | null
  invoice_gstin: string | null
}

export interface SettingsResponse {
  data: SystemSettings
  plans: { name: string; slug: string }[]
  system: Record<string, string | boolean>
}

export interface AuditLogEntry {
  id: number
  event: string
  user: { name: string; email: string } | null
  business: { id: string; name: string } | null
  subject: string | null
  old_values: Record<string, unknown> | null
  new_values: Record<string, unknown> | null
  ip_address: string | null
  user_agent: string | null
  created_at: string | null
}
