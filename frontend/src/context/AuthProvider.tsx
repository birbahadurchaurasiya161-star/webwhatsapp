import { useCallback, useEffect, useMemo, useState, type ReactNode } from 'react'
import { AuthContext, type AuthContextValue } from '@/context/auth-context'
import { isUnauthenticated } from '@/lib/api'
import { authService } from '@/services/authService'
import type { AuthSession } from '@/types/auth'

/**
 * पूरे app को बताता है कि कौन login है।
 * Page खुलते ही /auth/me पूछता है — session cookie हो तो user मिल जाता है।
 */
export function AuthProvider({ children }: { children: ReactNode }) {
  const [session, setSession] = useState<AuthSession | null>(null)
  const [loading, setLoading] = useState(true)

  const refresh = useCallback(async () => {
    try {
      setSession(await authService.me())
    } catch (error) {
      // 401 = login नहीं है (सामान्य बात); बाकी errors (backend बंद) पर भी guest मानते हैं
      if (!isUnauthenticated(error)) console.warn('Could not load session', error)
      setSession(null)
    }
  }, [])

  useEffect(() => {
    let active = true
    authService
      .me()
      .then((data) => active && setSession(data))
      .catch(() => active && setSession(null))
      .finally(() => active && setLoading(false))
    return () => {
      active = false
    }
  }, [])

  const logout = useCallback(async () => {
    try {
      await authService.logout()
    } finally {
      setSession(null)
    }
  }, [])

  const value = useMemo<AuthContextValue>(
    () => ({ session, loading, setSession, refresh, logout }),
    [session, loading, refresh, logout],
  )

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>
}
