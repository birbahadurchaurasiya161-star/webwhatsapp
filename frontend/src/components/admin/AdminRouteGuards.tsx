import type { ReactNode } from 'react'
import { Navigate, useLocation } from 'react-router'
import { SpinnerIcon } from '@/components/icons'
import { useAdminAuth } from '@/hooks/useAdminAuth'

function Loader() {
  return (
    <div className="grid min-h-screen place-items-center bg-slate-50" role="status" aria-label="Loading">
      <SpinnerIcon className="size-8 animate-spin text-brand-600" />
    </div>
  )
}

/** सिर्फ़ super admin — नहीं तो /admin/login (UI guard; असली जाँच API पर) */
export function AdminProtectedRoute({ children }: { children: ReactNode }) {
  const { admin, loading, sessionExpired } = useAdminAuth()
  const location = useLocation()

  if (loading) return <Loader />
  if (!admin) {
    return <Navigate to="/admin/login" replace state={{ from: location.pathname + location.search, expired: sessionExpired }} />
  }
  return <>{children}</>
}

/** Admin login page — पहले से admin login है तो dashboard */
export function AdminGuestRoute({ children }: { children: ReactNode }) {
  const { admin, loading } = useAdminAuth()

  if (loading) return <Loader />
  if (admin) return <Navigate to="/admin" replace />
  return <>{children}</>
}
