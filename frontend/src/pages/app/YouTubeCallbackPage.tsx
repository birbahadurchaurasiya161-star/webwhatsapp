import { useEffect, useRef, useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router'
import { AlertIcon, SpinnerIcon } from '@/components/icons'
import { Card } from '@/components/ui/panel'
import { getErrorMessage } from '@/lib/api'
import { buttonClass } from '@/lib/uiStyles'
import { youtubeService } from '@/services/youtubeService'

/**
 * /integrations/youtube/callback — Google sign-in के बाद ?code=…&state=… के साथ वापसी।
 * Server PKCE / state, दोनों read-only permissions और channel जाँचता है, फिर /youtube पर।
 */
export function YouTubeCallbackPage() {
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
    youtubeService
      .completeConnect(code, state)
      .then((res) => navigate('/youtube', { replace: true, state: { notice: res.message } }))
      .catch((e) => setError(getErrorMessage(e)))
  }, [code, state, denied, navigate])

  const message = denied
    ? 'YouTube connection was cancelled. No access was given.'
    : !code || !state
      ? 'This link is incomplete. Please start the connection again.'
      : error

  return (
    <div className="mx-auto max-w-lg py-10">
      <Card className="p-8 text-center">
        {message ? (
          <>
            <AlertIcon className="mx-auto size-10 text-amber-500" />
            <h1 className="mt-4 text-lg font-semibold text-slate-900">Could not connect YouTube</h1>
            <p className="mt-2 text-sm text-slate-600">{message}</p>
            <Link to="/youtube" className={`${buttonClass('primary')} mt-6`}>
              Back to YouTube
            </Link>
          </>
        ) : (
          <>
            <SpinnerIcon className="mx-auto size-8 animate-spin text-brand-600" />
            <h1 className="mt-4 text-lg font-semibold text-slate-900">Connecting YouTube…</h1>
            <p className="mt-2 text-sm text-slate-600">Checking permissions and loading your channel.</p>
          </>
        )}
      </Card>
    </div>
  )
}
