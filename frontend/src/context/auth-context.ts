import { createContext } from 'react'
import type { AuthSession } from '@/types/auth'

export interface AuthContextValue {
  session: AuthSession | null
  /** पहली बार /auth/me check हो रहा है */
  loading: boolean
  setSession: (session: AuthSession | null) => void
  refresh: () => Promise<void>
  logout: () => Promise<void>
}

export const AuthContext = createContext<AuthContextValue | null>(null)
