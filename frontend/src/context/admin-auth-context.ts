import { createContext } from 'react'
import type { AdminUser } from '@/types/admin'

export interface AdminAuthContextValue {
  admin: AdminUser | null
  loading: boolean
  sessionExpired: boolean
  login: (email: string, password: string) => Promise<AdminUser>
  logout: () => Promise<void>
}

export const AdminAuthContext = createContext<AdminAuthContextValue | null>(null)
