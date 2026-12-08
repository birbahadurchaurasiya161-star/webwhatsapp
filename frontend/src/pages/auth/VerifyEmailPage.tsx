import { useEffect, useRef, useState } from 'react'
import { Link, useLocation, useParams } from 'react-router'
import { AlertIcon, CheckIcon, SpinnerIcon } from '@/components/icons'
import { useAuth } from '@/hooks/useAuth'
import { getErrorMessage } from '@/lib/api'
import { authService } from '@/services/authService'

type State = { status: 'verifying' } | { status: 'success'; message: string } | { status: 'error'; message: string }

/**
 * /verify-email/:user/:hash?expires=…&signature=…  (email वाला link यहीं खुलता है)
 * यह page backend से पूछता है कि link असली है या नहीं, फिर email verified कर देता है।
 * /verify-email/success — पहले से verified user के लिए।
 */
export function VerifyEmailPage() {
  const { user, hash } = useParams()
  const { search } = useLocation()
  const { session, refresh } = useAuth()
  const alreadyVerified = !user && !!session?.user.email_verified
  const [state, setState] = useState<State>(() =>
    alreadyVerified ? { status: 'success', message: 'Your email is already verified.' } : { status: 'verifying' },
  )
  const started = useRef(false)

  useEffect(() => {
    if (!user || !hash || started.current) return
    started.current = true // React StrictMode में effect दो बार चलता है — API एक ही बार

    authService
      .verifyEmail(user, hash, search)
      .then(async (data) => {
        setState({ status: 'success', message: data.message })
        await refresh()
      })
      .catch((error) => {
        const message =
          (error as { response?: { status?: number } }).response?.status === 403
            ? 'This verification link is invalid or has expired. Please request a new one.'
            : getErrorMessage(error)
        setState({ status: 'error', message })
      })
  }, [user, hash, search, refresh])

  if (!user && !alreadyVerified) {
    return <ErrorView message="This verification link is incomplete." loggedIn={!!session} />
  }

  if (state.status === 'verifying') {
    return (
      <div className="text-center" role="status">
        <SpinnerIcon className="mx-auto size-10 animate-spin text-brand-600" />
        <h1 className="mt-6 text-xl font-semibold text-slate-900">Verifying your email…</h1>
      </div>
    )
  }

  if (state.status === 'error') {
    return <ErrorView message={state.message} loggedIn={!!session} />
  }

  return (
    <div className="text-center">
      <span className="mx-auto grid size-14 place-items-center rounded-full bg-brand-100 text-brand-700">
        <CheckIcon className="size-7" />
      </span>
      <h1 className="mt-6 text-2xl font-semibold tracking-tight text-slate-900">Email verified!</h1>
      <p className="mt-3 text-sm text-slate-600">{state.message} Your workspace is ready.</p>
      <Link
        to="/dashboard"
        className="mt-8 inline-flex items-center rounded-lg bg-brand-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-brand-700"
      >
        Continue
      </Link>
    </div>
  )
}

function ErrorView({ message, loggedIn }: { message: string; loggedIn: boolean }) {
  return (
    <div className="text-center">
      <span className="mx-auto grid size-14 place-items-center rounded-full bg-red-50 text-red-600">
        <AlertIcon className="size-7" />
      </span>
      <h1 className="mt-6 text-2xl font-semibold tracking-tight text-slate-900">Verification failed</h1>
      <p className="mt-3 text-sm text-slate-600">{message}</p>
      <Link
        to={loggedIn ? '/verify-email/notice' : '/'}
        className="mt-8 inline-flex items-center rounded-lg bg-brand-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-brand-700"
      >
        {loggedIn ? 'Send a new link' : 'Back to home'}
      </Link>
    </div>
  )
}
