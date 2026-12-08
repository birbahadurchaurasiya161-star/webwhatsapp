import { useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from 'react'
import { AuthContext, type AuthContextValue } from '@/context/auth-context'
import { isUnauthenticated, onUnauthorized } from '@/lib/api'
import { authService } from '@/services/authService'
import type { AuthSession, LoginPayload } from '@/types/auth'

/**
 * पूरे app को बताता है कि कौन login है (Session management)।
 *
 * - Page खुलते ही /auth/me — session cookie (या remember-me cookie) हो तो user मिल जाता है
 * - Tab पर वापस आने पर फिर से जाँच — दूसरे tab में logout हुआ हो तो यहाँ भी logout
 * - कोई भी API 401 दे (session timeout) → user हटाओ; ProtectedRoute login page पर भेज देगा
 */
export function AuthProvider({ children }: { children: ReactNode }) {
  const [session, setSessionState] = useState<AuthSession | null>(null)
  const [loading, setLoading] = useState(true)
  const [sessionExpired, setSessionExpired] = useState(false)
  const sessionRef = useRef<AuthSession | null>(null)

  const setSession = useCallback((next: AuthSession | null) => {
    sessionRef.current = next
    setSessionState(next)
    if (next) setSessionExpired(false)
  }, [])

  const refresh = useCallback(async () => {
    try {
      setSession(await authService.me())
    } catch (error) {
      if (isUnauthenticated(error)) {
        if (sessionRef.current) setSessionExpired(true)
        setSession(null)
      }
      // Network error (backend बंद) पर user को logout नहीं करते
    }
  }, [setSession])

  // पहली बार: कौन login है?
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
  }, [setSession])

  // किसी भी protected API का 401 → session ख़त्म
  useEffect(() => {
    onUnauthorized(() => {
      if (sessionRef.current) setSessionExpired(true)
      setSession(null)
    })
    return () => onUnauthorized(null)
  }, [setSession])

  // Tab पर लौटने पर session फिर से जाँचो (सिर्फ़ login हो तब)
  useEffect(() => {
    const onVisible = () => {
      if (document.visibilityState === 'visible' && sessionRef.current) void refresh()
    }
    document.addEventListener('visibilitychange', onVisible)
    return () => document.removeEventListener('visibilitychange', onVisible)
  }, [refresh])

  const login = useCallback(
    async (payload: LoginPayload) => {
      const { user, tenant, role } = await authService.login(payload)
      const next = { user, tenant, role }
      setSession(next)
      return next
    },
    [setSession],
  )

  const logout = useCallback(async () => {
    try {
      await authService.logout()
    } finally {
      setSessionExpired(false)
      setSession(null)
    }
  }, [setSession])

  const value = useMemo<AuthContextValue>(
    () => ({ session, loading, sessionExpired, setSession, login, refresh, logout }),
    [session, loading, sessionExpired, setSession, login, refresh, logout],
  )

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>
}
