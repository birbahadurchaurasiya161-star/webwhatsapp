import { useState } from 'react'
import { Link, Navigate, useLocation } from 'react-router'
import { MailIcon, SpinnerIcon } from '@/components/icons'
import { useAuth } from '@/hooks/useAuth'
import { getErrorMessage } from '@/lib/api'
import { authService } from '@/services/authService'

/** /verify-email/notice — registration के बाद: "अपना email देखें" + link दोबारा भेजें */
export function CheckEmailPage() {
  const { session, loading, refresh } = useAuth()
  const location = useLocation()
  const [status, setStatus] = useState<{ type: 'success' | 'error'; text: string } | null>(null)
  const [sending, setSending] = useState(false)

  if (loading) return null
  if (!session) return <Navigate to="/register" replace />
  if (session.user.email_verified) return <Navigate to="/verify-email/success" replace />

  const email = (location.state as { email?: string } | null)?.email ?? session.user.email

  async function resend() {
    setSending(true)
    setStatus(null)
    try {
      const data = await authService.resendVerification()
      if (data.verified) {
        await refresh()
      }
      setStatus({ type: 'success', text: data.message })
    } catch (error) {
      setStatus({ type: 'error', text: getErrorMessage(error) })
    } finally {
      setSending(false)
    }
  }

  return (
    <div className="text-center">
      <span className="mx-auto grid size-14 place-items-center rounded-2xl bg-brand-50 text-brand-600">
        <MailIcon className="size-7" />
      </span>
      <h1 className="mt-6 text-2xl font-semibold tracking-tight text-slate-900">Check your email</h1>
      <p className="mt-3 text-sm text-slate-600">
        We sent a verification link to <span className="font-medium text-slate-900">{email}</span>.
        <br />
        Click the link to activate your <span className="font-medium text-slate-900">{session.tenant?.name}</span> workspace.
      </p>
      <p className="mt-2 text-xs text-slate-500">The link expires in 60 minutes. Check your spam folder if you don’t see it.</p>

      {status && (
        <p
          role="status"
          className={`mt-6 rounded-lg p-3 text-sm ${status.type === 'success' ? 'bg-brand-50 text-brand-800' : 'bg-red-50 text-red-700'}`}
        >
          {status.text}
        </p>
      )}

      <button
        type="button"
        onClick={resend}
        disabled={sending}
        className="mt-8 inline-flex items-center gap-2 rounded-lg border border-slate-300 bg-white px-5 py-2.5 text-sm font-semibold text-slate-700 shadow-sm transition hover:bg-slate-50 disabled:opacity-60"
      >
        {sending && <SpinnerIcon className="size-4 animate-spin" />}
        Resend verification email
      </button>

      <p className="mt-8 text-sm text-slate-600">
        <Link to="/" className="font-medium text-brand-700 hover:text-brand-800">
          Back to home
        </Link>
      </p>
    </div>
  )
}
