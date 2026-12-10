import { createContext } from 'react'
import type { AdminUser } from '@/types/admin'

export interface AdminAuthContextValue {
  admin: AdminUser | null
  loading: boolean
  sessionExpired: boolean
  login: (email: string, password: string) => Promise<AdminUser | 'two_factor'>
  verifyTwoFactor: (input: { code?: string; recovery_code?: string }) => Promise<AdminUser>
  /** Security page से 2FA बदलने के बाद */
  refresh: () => Promise<void>
  logout: () => Promise<void>
}

export const AdminAuthContext = createContext<AdminAuthContextValue | null>(null)
