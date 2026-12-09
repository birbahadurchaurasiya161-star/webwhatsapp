import { useEffect, useRef, useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router'
import { AlertIcon, SpinnerIcon } from '@/components/icons'
import { Card } from '@/components/ui/panel'
import { getErrorMessage } from '@/lib/api'
import { buttonClass } from '@/lib/uiStyles'
import { facebookService } from '@/services/facebookService'

/**
 * /integrations/facebook/callback — Facebook Login के बाद Meta यहाँ ?code=…&state=… के साथ लौटाता है।
 * code + state server को (state server पर इसी user + workspace से मिलाया जाता है), फिर Integrations page।
 */
export function FacebookCallbackPage() {
  const [params] = useSearchParams()
  const navigate = useNavigate()
  const [error, setError] = useState<string | null>(null)
  const started = useRef(false)   // StrictMode में दो बार न चले (code एक बार ही चलता है)

  const code = params.get('code')
  const state = params.get('state')
  const denied = params.get('error')

  useEffect(() => {
    if (started.current || denied || !code || !state) return
    started.current = true
    facebookService
      .completeConnect(code, state)
      .then((res) => navigate('/integrations', { replace: true, state: { notice: res.message } }))
      .catch((e) => setError(getErrorMessage(e)))
  }, [code, state, denied, navigate])

  const message = denied
    ? 'Facebook connection was cancelled. No access was given.'
    : !code || !state
      ? 'This link is incomplete. Please start the connection again.'
      : error

  return (
    <div className="mx-auto max-w-lg py-10">
      <Card className="p-8 text-center">
        {message ? (
          <>
            <AlertIcon className="mx-auto size-10 text-amber-500" />
            <h1 className="mt-4 text-lg font-semibold text-slate-900">Could not connect Facebook</h1>
            <p className="mt-2 text-sm text-slate-600">{message}</p>
            <Link to="/integrations" className={`${buttonClass('primary')} mt-6`}>
              Back to Integrations
            </Link>
          </>
        ) : (
          <>
            <SpinnerIcon className="mx-auto size-8 animate-spin text-brand-600" />
            <h1 className="mt-4 text-lg font-semibold text-slate-900">Connecting Facebook…</h1>
            <p className="mt-2 text-sm text-slate-600">Fetching your pages. This takes a few seconds.</p>
          </>
        )}
      </Card>
    </div>
  )
}
