import type { ReactNode } from 'react'
import { Navigate, useLocation } from 'react-router'
import { SpinnerIcon } from '@/components/icons'
import { useAuth } from '@/hooks/useAuth'

export interface LoginRedirectState {
  from?: string
  reason?: 'expired' | 'password-reset'
  /** Login page पर दिखने वाला success message (जैसे password reset के बाद) */
  message?: string
  email?: string
}

function FullPageLoader() {
  return (
    <div className="grid min-h-[50vh] place-items-center" role="status" aria-label="Loading">
      <SpinnerIcon className="size-8 animate-spin text-brand-600" />
    </div>
  )
}

/**
 * Protected React route — login ज़रूरी।
 *  - Login नहीं → /login (और login के बाद वापस इसी page पर)
 *  - Email verify नहीं → /verify-email/notice   (allowUnverified से छूट)
 *
 * ध्यान दें: यह सिर्फ़ UI की सुरक्षा है। असली सुरक्षा API पर है (auth:sanctum, verified, tenant)।
 */
export function ProtectedRoute({ children, allowUnverified = false }: { children: ReactNode; allowUnverified?: boolean }) {
  const { session, loading, sessionExpired } = useAuth()
  const location = useLocation()

  if (loading) return <FullPageLoader />

  if (!session) {
    const state: LoginRedirectState = {
      from: location.pathname + location.search,
      reason: sessionExpired ? 'expired' : undefined,
    }
    return <Navigate to="/login" replace state={state} />
  }

  if (!allowUnverified && !session.user.email_verified) {
    return <Navigate to="/verify-email/notice" replace />
  }

  return <>{children}</>
}

/** Guest-only route (login / register) — पहले से login है तो dashboard पर */
export function GuestRoute({ children }: { children: ReactNode }) {
  const { session, loading } = useAuth()

  if (loading) return <FullPageLoader />
  if (session) return <Navigate to={session.user.email_verified ? '/dashboard' : '/verify-email/notice'} replace />

  return <>{children}</>
}
