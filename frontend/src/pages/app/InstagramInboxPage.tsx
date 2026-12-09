import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react'
import { Link, useSearchParams } from 'react-router'
import { ArrowLeftIcon, InstagramIcon, SearchIcon, SpinnerIcon } from '@/components/icons'
import { EmptyBlock, ErrorBlock, LoadingBlock, Notice, PageHeader } from '@/components/ui/panel'
import { useWorkspaceMembers } from '@/hooks/useWorkspaceMembers'
import { getErrorMessage } from '@/lib/api'
import { formatDateTime } from '@/lib/format'
import { inputClass } from '@/lib/formStyles'
import { buttonClass, selectClass } from '@/lib/uiStyles'
import { instagramService } from '@/services/instagramService'
import type { InstagramAbilities, InstagramConversation, InstagramMessage } from '@/types/instagram'

/** Realtime (websocket) अभी नहीं — हर 10 सेकंड हल्का refresh */
const POLL_MS = 10_000

const TYPE_LABELS: Record<string, string> = {
  image: 'Photo',
  video: 'Video',
  audio: 'Voice message',
  file: 'File',
  share: 'Shared a post',
  reel: 'Shared a reel',
  story_mention: 'Mentioned you in their story',
  story_reply: 'Replied to your story',
  postback: 'Tapped a button',
  unsupported: 'Message type not supported by Instagram’s API',
}

/**
 * /instagram — Instagram DMs (official Messaging API)।
 * inbox.view_all → सब, नहीं तो सिर्फ़ मुझे assigned। Reply सिर्फ़ customer के आख़िरी message से 24 घंटे तक (Meta नियम)।
 */
export function InstagramInboxPage() {
  const [params, setParams] = useSearchParams()
  const selected = params.get('c')
  const [status, setStatus] = useState<'open' | 'closed' | ''>('open')
  const [search, setSearch] = useState('')
  const [list, setList] = useState<InstagramConversation[] | null>(null)
  const [abilities, setAbilities] = useState<InstagramAbilities | null>(null)
  const [error, setError] = useState<string | null>(null)

  const loadList = useCallback(async () => {
    try {
      const res = await instagramService.conversations({ status: status || undefined, search: search || undefined })
      setList(res.data)
      setAbilities(res.meta.abilities)
      setError(null)
    } catch (e) {
      setError(getErrorMessage(e))
    }
  }, [status, search])

  useEffect(() => {
    const t = setTimeout(loadList, search ? 300 : 0)
    const poll = setInterval(loadList, POLL_MS)
    return () => {
      clearTimeout(t)
      clearInterval(poll)
    }
  }, [loadList, search])

  const select = (id: string | null) => setParams(id ? { c: id } : {}, { replace: !id })

  return (
    <div className="space-y-6">
      <PageHeader
        title="Instagram DMs"
        description="Direct messages to your connected Instagram accounts. New people are added to Leads automatically."
        actions={
          <Link to="/integrations" className={buttonClass('secondary')}>
            Manage accounts
          </Link>
        }
      />

      {error && !list ? (
        <ErrorBlock message={error} onRetry={loadList} />
      ) : (
        <div className="grid min-h-[60vh] overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200 lg:grid-cols-[20rem_1fr]">
          <aside className={`flex min-h-0 flex-col border-slate-200 lg:border-r ${selected ? 'hidden lg:flex' : 'flex'}`}>
            <div className="space-y-3 border-b border-slate-100 p-3">
              <div className="relative">
                <SearchIcon className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-slate-400" />
                <input className={`${inputClass(false)} pl-9`} placeholder="Search name or @username" value={search} onChange={(e) => setSearch(e.target.value)} aria-label="Search conversations" />
              </div>
              <div className="flex gap-1 text-sm" role="tablist">
                {(['open', 'closed', ''] as const).map((s) => (
                  <button
                    key={s || 'all'}
                    type="button"
                    role="tab"
                    aria-selected={status === s}
                    onClick={() => setStatus(s)}
                    className={`rounded-md px-3 py-1 font-medium ${status === s ? 'bg-brand-50 text-brand-700' : 'text-slate-600 hover:bg-slate-100'}`}
                  >
                    {s === 'open' ? 'Open' : s === 'closed' ? 'Closed' : 'All'}
                  </button>
                ))}
              </div>
            </div>
            <div className="min-h-0 flex-1 overflow-y-auto">
              {!list ? (
                <LoadingBlock />
              ) : list.length === 0 ? (
                <EmptyBlock
                  title="No conversations yet"
                  description={abilities?.view_all ? 'When someone messages your Instagram account, the chat appears here.' : 'Conversations assigned to you will appear here.'}
                />
              ) : (
                <ul className="divide-y divide-slate-100">
                  {list.map((c) => (
                    <li key={c.id}>
                      <button
                        type="button"
                        onClick={() => select(c.id)}
                        className={`flex w-full gap-3 px-3 py-3 text-left hover:bg-slate-50 ${selected === c.id ? 'bg-brand-50/60' : ''}`}
                      >
                        <Avatar name={c.name} />
                        <span className="min-w-0 flex-1">
                          <span className="flex items-baseline justify-between gap-2">
                            <span className={`truncate text-sm ${c.unread_count ? 'font-semibold text-slate-900' : 'font-medium text-slate-800'}`}>{c.name}</span>
                            <span className="shrink-0 text-[11px] text-slate-400">{c.last_message_at ? formatDateTime(c.last_message_at) : ''}</span>
                          </span>
                          <span className="mt-0.5 flex items-center justify-between gap-2">
                            <span className="truncate text-xs text-slate-500">{c.last_message_preview ?? '—'}</span>
                            {c.unread_count > 0 && (
                              <span className="shrink-0 rounded-full bg-pink-600 px-1.5 text-[11px] font-semibold text-white">{c.unread_count}</span>
                            )}
                          </span>
                          {c.account && <span className="mt-0.5 block text-[11px] text-slate-400">to @{c.account.username}</span>}
                        </span>
                      </button>
                    </li>
                  ))}
                </ul>
              )}
            </div>
          </aside>

          <section className={`min-h-0 flex-col ${selected ? 'flex' : 'hidden lg:flex'}`}>
            {selected ? (
              <Thread key={selected} id={selected} onBack={() => select(null)} onChanged={loadList} />
            ) : (
              <div className="flex flex-1 flex-col items-center justify-center gap-2 p-10 text-center text-sm text-slate-500">
                <InstagramIcon className="size-8 text-pink-500" />
                Select a conversation to read and reply.
              </div>
            )}
          </section>
        </div>
      )}
    </div>
  )
}

function Thread({ id, onBack, onChanged }: { id: string; onBack: () => void; onChanged: () => void }) {
  const members = useWorkspaceMembers()
  const [conversation, setConversation] = useState<InstagramConversation | null>(null)
  const [messages, setMessages] = useState<InstagramMessage[]>([])
  const [hasMore, setHasMore] = useState(false)
  const [abilities, setAbilities] = useState<InstagramAbilities | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [text, setText] = useState('')
  const [sending, setSending] = useState(false)
  const [sendError, setSendError] = useState<string | null>(null)
  const [loadingOlder, setLoadingOlder] = useState(false)
  const bottomRef = useRef<HTMLDivElement>(null)
  const lastId = useRef<number | null>(null)

  const load = useCallback(async () => {
    try {
      const res = await instagramService.thread(id)
      const { messages: latest, has_more, ...conv } = res.data
      setConversation(conv)
      setAbilities(res.meta.abilities)
      // पुराने (load older से आए) messages बनाए रखो
      setMessages((prev) => {
        const firstLatest = latest[0]?.id ?? Infinity
        return [...prev.filter((m) => m.id < firstLatest), ...latest]
      })
      setHasMore((prev) => (lastId.current === null ? has_more : prev))
      setError(null)
    } catch (e) {
      setError(getErrorMessage(e))
    }
  }, [id])

  useEffect(() => {
    // API से data लाना (external system) — पहली बार + polling
    // oxlint-disable-next-line react/set-state-in-effect
    load().then(onChanged)
    const poll = setInterval(load, POLL_MS)
    return () => clearInterval(poll)
  }, [load, onChanged])

  // नया message आए तो नीचे scroll
  useEffect(() => {
    const newest = messages.at(-1)?.id ?? null
    if (newest !== lastId.current) {
      bottomRef.current?.scrollIntoView({ block: 'end' })
      lastId.current = newest
    }
  }, [messages])

  async function loadOlder() {
    if (!messages[0]) return
    setLoadingOlder(true)
    try {
      const res = await instagramService.thread(id, messages[0].id)
      setMessages((prev) => [...res.data.messages, ...prev])
      setHasMore(res.data.has_more)
    } catch (e) {
      setError(getErrorMessage(e))
    } finally {
      setLoadingOlder(false)
    }
  }

  async function send(e: FormEvent) {
    e.preventDefault()
    const body = text.trim()
    if (!body) return
    setSending(true)
    setSendError(null)
    try {
      const message = await instagramService.reply(id, body)
      setMessages((prev) => [...prev, message])
      setText('')
      setTimeout(load, 2000)   // queue से भेजे जाने के बाद status
    } catch (err) {
      setSendError(getErrorMessage(err))
    } finally {
      setSending(false)
    }
  }

  async function update(input: { status?: 'open' | 'closed'; assigned_user_id?: string | null }) {
    try {
      setConversation(await instagramService.updateConversation(id, input))
      onChanged()
    } catch (e) {
      setSendError(getErrorMessage(e))
    }
  }

  if (error && !conversation) return <ErrorBlock message={error} onRetry={load} />
  if (!conversation) return <LoadingBlock />

  return (
    <>
      <header className="flex flex-wrap items-center gap-3 border-b border-slate-100 p-3">
        <button type="button" onClick={onBack} className="rounded-md p-1 text-slate-500 hover:bg-slate-100 lg:hidden" aria-label="Back to conversations">
          <ArrowLeftIcon className="size-5" />
        </button>
        <Avatar name={conversation.name} />
        <div className="min-w-0 flex-1">
          <div className="truncate text-sm font-semibold text-slate-900">{conversation.name}</div>
          <div className="flex flex-wrap gap-x-3 text-xs text-slate-500">
            {conversation.username && <span>@{conversation.username}</span>}
            {conversation.lead && (
              <Link to={`/leads/${conversation.lead.id}`} className="font-medium text-brand-700 hover:underline">
                Lead: {conversation.lead.name ?? 'Open lead'}
              </Link>
            )}
            {conversation.contact && (
              <Link to={`/contacts/${conversation.contact.id}`} className="font-medium text-brand-700 hover:underline">
                Contact: {conversation.contact.name ?? 'Open contact'}
              </Link>
            )}
            {conversation.referral?.ad_title && <span>From ad: {conversation.referral.ad_title}</span>}
          </div>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          {abilities?.assign && (
            <select
              className={`${selectClass} w-40`}
              value={conversation.assigned_user?.id ?? ''}
              onChange={(e) => update({ assigned_user_id: e.target.value || null })}
              aria-label="Assign conversation"
            >
              <option value="">Unassigned</option>
              {members.map((m) => (
                <option key={m.id} value={m.id}>
                  {m.name}
                </option>
              ))}
            </select>
          )}
          {abilities?.reply && (
            <button type="button" className={buttonClass('secondary')} onClick={() => update({ status: conversation.status === 'open' ? 'closed' : 'open' })}>
              {conversation.status === 'open' ? 'Close' : 'Reopen'}
            </button>
          )}
        </div>
      </header>

      <div className="min-h-0 flex-1 space-y-2 overflow-y-auto bg-slate-50/60 p-4" style={{ maxHeight: '60vh' }}>
        {hasMore && (
          <div className="text-center">
            <button type="button" className="text-xs font-medium text-brand-700 hover:underline" onClick={loadOlder} disabled={loadingOlder}>
              {loadingOlder ? 'Loading…' : 'Load older messages'}
            </button>
          </div>
        )}
        {messages.map((m) => (
          <Bubble key={m.id} m={m} />
        ))}
        <div ref={bottomRef} />
      </div>

      <footer className="border-t border-slate-100 p-3">
        {sendError && (
          <div className="mb-2">
            <Notice tone="error">{sendError}</Notice>
          </div>
        )}
        {!abilities?.reply ? (
          <p className="text-sm text-slate-500">You can read this conversation but do not have permission to reply.</p>
        ) : !conversation.can_reply ? (
          <p className="rounded-lg bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200">
            The 24-hour reply window has closed. Instagram lets you reply only within 24 hours of the customer’s last message — you can reply again when they message you.
          </p>
        ) : (
          <form onSubmit={send} className="flex items-end gap-2">
            <label className="flex-1">
              <span className="sr-only">Message</span>
              <textarea
                rows={2}
                maxLength={1000}
                value={text}
                onChange={(e) => setText(e.target.value)}
                onKeyDown={(e) => {
                  if (e.key === 'Enter' && !e.shiftKey) {
                    e.preventDefault()
                    e.currentTarget.form?.requestSubmit()
                  }
                }}
                className={`${inputClass(false)} resize-none`}
                placeholder="Write a reply…"
              />
              <span className="mt-1 block text-[11px] text-slate-400">
                You can reply until {formatDateTime(conversation.window_expires_at)} (24 hours after their last message).
              </span>
            </label>
            <button type="submit" className={buttonClass('primary')} disabled={sending || !text.trim()}>
              {sending && <SpinnerIcon className="size-4 animate-spin" />}
              Send
            </button>
          </form>
        )}
      </footer>
    </>
  )
}

function Bubble({ m }: { m: InstagramMessage }) {
  const out = m.direction === 'out'
  const label = m.type !== 'text' ? TYPE_LABELS[m.type] : null

  return (
    <div className={`flex ${out ? 'justify-end' : 'justify-start'}`}>
      <div
        className={`relative max-w-[80%] rounded-2xl px-3 py-2 text-sm shadow-sm ${
          out ? 'rounded-br-md bg-brand-600 text-white' : 'rounded-bl-md bg-white text-slate-800 ring-1 ring-slate-200'
        }`}
      >
        {m.is_deleted ? (
          <em className={out ? 'text-white/80' : 'text-slate-400'}>This message was deleted</em>
        ) : (
          <>
            {label && <div className={`text-xs font-medium ${out ? 'text-white/80' : 'text-slate-500'}`}>{label}</div>}
            {m.body && <p className="break-words whitespace-pre-wrap">{m.body}</p>}
            {m.attachments.map((a, i) =>
              a.url ? (
                <a key={i} href={a.url} target="_blank" rel="noopener noreferrer nofollow" className={`block text-xs underline ${out ? 'text-white' : 'text-brand-700'}`}>
                  View {a.type.replace(/_/g, ' ')}
                </a>
              ) : null,
            )}
          </>
        )}
        <div className={`mt-1 flex items-center justify-end gap-1 text-[10px] ${out ? 'text-white/70' : 'text-slate-400'}`}>
          {out && m.sent_by && <span>{m.sent_by} ·</span>}
          <span>{m.sent_at ? formatDateTime(m.sent_at) : ''}</span>
          {out && <span>· {m.status === 'queued' ? 'Sending…' : m.status === 'read' ? 'Seen' : m.status === 'failed' ? 'Failed' : 'Sent'}</span>}
        </div>
        {m.status === 'failed' && m.error && <div className="mt-1 text-[11px] text-rose-100">{m.error}</div>}
        {m.reactions?.customer && (
          <span className="absolute -bottom-2 left-2 rounded-full bg-white px-1 text-xs shadow ring-1 ring-slate-200">{m.reactions.customer}</span>
        )}
      </div>
    </div>
  )
}

function Avatar({ name }: { name: string }) {
  const letter = name.replace('@', '').slice(0, 1).toUpperCase() || '?'
  return (
    <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-gradient-to-br from-amber-200 via-pink-200 to-violet-200 text-sm font-semibold text-pink-800">
      {letter}
    </span>
  )
}
