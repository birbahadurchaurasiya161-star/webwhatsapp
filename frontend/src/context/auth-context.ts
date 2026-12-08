import { createContext } from 'react'
import type { AuthSession, LoginPayload } from '@/types/auth'

export interface AuthContextValue {
  session: AuthSession | null
  /** पहली बार /auth/me check हो रहा है */
  loading: boolean
  /** Session अपने-आप ख़त्म हुई (timeout / दूसरे device से logout) — login page पर message */
  sessionExpired: boolean
  setSession: (session: AuthSession | null) => void
  login: (payload: LoginPayload) => Promise<AuthSession>
  refresh: () => Promise<void>
  logout: () => Promise<void>
}

export const AuthContext = createContext<AuthContextValue | null>(null)
