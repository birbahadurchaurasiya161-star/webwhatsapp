import { useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from 'react'
import { AdminAuthContext, type AdminAuthContextValue } from '@/context/admin-auth-context'
import { onAdminUnauthorized } from '@/lib/api'
import { adminService } from '@/services/adminService'
import type { AdminUser } from '@/types/admin'

/**
 * Super Admin session — business users वाले AuthProvider से अलग।
 * /admin/me सिर्फ़ super admin को 200 देता है; बाकी सबको 401/403 → admin = null।
 * असली सुरक्षा API पर है (super.admin middleware); यह सिर्फ़ UI के लिए।
 */
export function AdminAuthProvider({ children }: { children: ReactNode }) {
  const [admin, setAdminState] = useState<AdminUser | null>(null)
  const [loading, setLoading] = useState(true)
  const [sessionExpired, setSessionExpired] = useState(false)
  const adminRef = useRef<AdminUser | null>(null)

  const setAdmin = useCallback((next: AdminUser | null) => {
    adminRef.current = next
    setAdminState(next)
    if (next) setSessionExpired(false)
  }, [])

  useEffect(() => {
    let active = true
    adminService
      .me()
      .then((user) => active && setAdmin(user))
      .catch(() => active && setAdmin(null))
      .finally(() => active && setLoading(false))
    return () => {
      active = false
    }
  }, [setAdmin])

  // किसी admin API का 401 → session ख़त्म → AdminProtectedRoute login पर भेजेगा
  useEffect(() => {
    onAdminUnauthorized(() => {
      if (adminRef.current) setSessionExpired(true)
      setAdmin(null)
    })
    return () => onAdminUnauthorized(null)
  }, [setAdmin])

  const login = useCallback(
    async (email: string, password: string) => {
      const user = await adminService.login(email, password)
      if (user !== 'two_factor') setAdmin(user)
      return user
    },
    [setAdmin],
  )

  const verifyTwoFactor = useCallback(
    async (input: { code?: string; recovery_code?: string }) => {
      const user = await adminService.verifyTwoFactor(input)
      setAdmin(user)
      return user
    },
    [setAdmin],
  )

  const refresh = useCallback(async () => {
    setAdmin(await adminService.me())
  }, [setAdmin])

  const logout = useCallback(async () => {
    try {
      await adminService.logout()
    } finally {
      setSessionExpired(false)
      setAdmin(null)
    }
  }, [setAdmin])

  const value = useMemo<AdminAuthContextValue>(
    () => ({ admin, loading, sessionExpired, login, verifyTwoFactor, refresh, logout }),
    [admin, loading, sessionExpired, login, verifyTwoFactor, refresh, logout],
  )

  return <AdminAuthContext.Provider value={value}>{children}</AdminAuthContext.Provider>
}
