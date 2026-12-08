import { Link } from 'react-router'
import { ChatBubbleIcon } from '@/components/icons'
import { config } from '@/lib/config'

export function Logo() {
  return (
    <Link to="/" className="flex items-center gap-2.5 rounded-lg focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-brand-600">
      <span className="grid size-9 place-items-center rounded-xl bg-brand-600 text-white shadow-sm shadow-brand-600/30">
        <ChatBubbleIcon className="size-5" />
      </span>
      <span className="text-lg font-semibold tracking-tight text-slate-900">{config.appName}</span>
    </Link>
  )
}
