import { useEffect, useRef, useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router'
import { AlertIcon, SpinnerIcon } from '@/components/icons'
import { Card } from '@/components/ui/panel'
import { getErrorMessage } from '@/lib/api'
import { buttonClass } from '@/lib/uiStyles'
import { instagramService } from '@/services/instagramService'

/**
 * /integrations/instagram/callback — Instagram Login के बाद ?code=…&state=… के साथ वापसी।
 * Server account type (Business / Creator) और permissions जाँचता है, फिर Integrations पर।
 */
export function InstagramCallbackPage() {
  const [params] = useSearchParams()
  const navigate = useNavigate()
  const [error, setError] = useState<string | null>(null)
  const started = useRef(false)

  const code = params.get('code')
  const state = params.get('state')
  const denied = params.get('error')

  useEffect(() => {
    if (started.current || denied || !code || !state) return
    started.current = true
    instagramService
      .completeConnect(code, state)
      .then((res) => navigate('/integrations', { replace: true, state: { notice: res.message } }))
      .catch((e) => setError(getErrorMessage(e)))
  }, [code, state, denied, navigate])

  const message = denied
    ? 'Instagram connection was cancelled. No access was given.'
    : !code || !state
      ? 'This link is incomplete. Please start the connection again.'
      : error

  return (
    <div className="mx-auto max-w-lg py-10">
      <Card className="p-8 text-center">
        {message ? (
          <>
            <AlertIcon className="mx-auto size-10 text-amber-500" />
            <h1 className="mt-4 text-lg font-semibold text-slate-900">Could not connect Instagram</h1>
            <p className="mt-2 text-sm text-slate-600">{message}</p>
            <Link to="/integrations" className={`${buttonClass('primary')} mt-6`}>
              Back to Integrations
            </Link>
          </>
        ) : (
          <>
            <SpinnerIcon className="mx-auto size-8 animate-spin text-brand-600" />
            <h1 className="mt-4 text-lg font-semibold text-slate-900">Connecting Instagram…</h1>
            <p className="mt-2 text-sm text-slate-600">Checking your account and turning on message notifications.</p>
          </>
        )}
      </Card>
    </div>
  )
}
