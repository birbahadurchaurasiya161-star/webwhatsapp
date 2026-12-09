import {
  useCallback,
  useEffect,
  useRef,
  useState,
  type FormEvent,
} from "react";
import { Link, useSearchParams } from "react-router";
import {
  AlertIcon,
  ArrowLeftIcon,
  ChatBubbleIcon,
  CheckIcon,
  ClockIcon,
  CloseIcon,
  DoubleCheckIcon,
  PaperclipIcon,
  SearchIcon,
  SpinnerIcon,
} from "@/components/icons";
import {
  EmptyBlock,
  ErrorBlock,
  LoadingBlock,
  Modal,
  Notice,
  PageHeader,
} from "@/components/ui/panel";
import { getErrorMessage } from "@/lib/api";
import { formatDateTime } from "@/lib/format";
import { inputClass } from "@/lib/formStyles";
import { buttonClass, selectClass } from "@/lib/uiStyles";
import { SendTemplateModal } from "@/components/whatsapp/TemplateParts";
import { contactService } from "@/services/contactService";
import { whatsappInboxService } from "@/services/whatsappInboxService";
import { whatsappTemplateService } from "@/services/whatsappTemplateService";
import type { Contact } from "@/types/contact";
import type {
  WhatsAppConversation,
  WhatsAppInboxAbilities,
  WhatsAppInboxNumber,
  WhatsAppMessage,
} from "@/types/whatsapp";

/** Realtime (websocket) अभी नहीं — हर 8 सेकंड हल्का refresh (statuses Meta webhooks से आते हैं) */
const POLL_MS = 8_000;

/** WhatsApp Cloud API की supported files (backend असली bytes से फिर जाँचता है) */
const ACCEPT =
  "image/jpeg,image/png,image/webp,video/mp4,video/3gpp,audio/aac,audio/amr,audio/mpeg,audio/mp4,audio/ogg,.m4a,application/pdf,text/plain,.doc,.docx,.xls,.xlsx,.ppt,.pptx";

const TYPE_LABELS: Record<string, string> = {
  image: "Photo",
  video: "Video",
  audio: "Audio",
  document: "Document",
  sticker: "Sticker",
  location: "Location",
  contacts: "Contact card",
  interactive: "Button reply",
  reaction: "Reaction",
  template: "Template",
};

/**
 * /inbox — WhatsApp conversations (official Cloud API)।
 * Free-form reply सिर्फ़ customer के आख़िरी message से 24 घंटे तक; उसी business number से जिस पर customer ने लिखा।
 */
export function WhatsAppInboxPage() {
  const [params, setParams] = useSearchParams();
  const selected = params.get("c");
  const [status, setStatus] = useState<"open" | "resolved" | "">("open");
  const [number, setNumber] = useState<number | "">("");
  const [search, setSearch] = useState("");
  const [list, setList] = useState<WhatsAppConversation[] | null>(null);
  const [numbers, setNumbers] = useState<WhatsAppInboxNumber[]>([]);
  const [abilities, setAbilities] = useState<WhatsAppInboxAbilities | null>(
    null,
  );
  const [error, setError] = useState<string | null>(null);
  const [startOpen, setStartOpen] = useState(false);

  const loadList = useCallback(async () => {
    try {
      const res = await whatsappInboxService.conversations({
        status: status || undefined,
        number: number || undefined,
        search: search || undefined,
      });
      setList(res.data);
      setNumbers(res.meta.numbers);
      setAbilities(res.meta.abilities);
      setError(null);
    } catch (e) {
      setError(getErrorMessage(e));
    }
  }, [status, number, search]);

  useEffect(() => {
    const t = setTimeout(loadList, search ? 300 : 0);
    const poll = setInterval(loadList, POLL_MS);
    return () => {
      clearTimeout(t);
      clearInterval(poll);
    };
  }, [loadList, search]);

  const select = (id: string | null) =>
    setParams(id ? { c: id } : {}, { replace: !id });

  return (
    <div className="space-y-6">
      <PageHeader
        title="WhatsApp Inbox"
        description="Chats from your connected WhatsApp Business numbers. Replies go through the official Cloud API."
        actions={
          <>
            <Link to="/integrations" className={buttonClass("secondary")}>
              Manage numbers
            </Link>
            {abilities?.reply && numbers.length > 0 && (
              <button
                type="button"
                className={buttonClass("primary")}
                onClick={() => setStartOpen(true)}
              >
                New chat
              </button>
            )}
          </>
        }
      />

      {startOpen && (
        <NewChatModal
          numbers={numbers}
          onClose={() => setStartOpen(false)}
          onStarted={(id) => {
            setStartOpen(false);
            select(id);
            loadList();
          }}
        />
      )}

      {error && !list ? (
        <ErrorBlock message={error} onRetry={loadList} />
      ) : list && numbers.length === 0 ? (
        <EmptyBlock
          title="No WhatsApp number connected"
          description="Connect your WhatsApp Business Account in Integrations to start receiving and replying to chats."
        />
      ) : (
        <div className="grid min-h-[60vh] overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200 lg:grid-cols-[21rem_1fr]">
          <aside
            className={`flex min-h-0 flex-col border-slate-200 lg:border-r ${selected ? "hidden lg:flex" : "flex"}`}
          >
            <div className="space-y-3 border-b border-slate-100 p-3">
              <div className="relative">
                <SearchIcon className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-slate-400" />
                <input
                  className={`${inputClass(false)} pl-9`}
                  placeholder="Search name or phone"
                  value={search}
                  onChange={(e) => setSearch(e.target.value)}
                  aria-label="Search conversations"
                />
              </div>
              {numbers.length > 1 && (
                <select
                  className={selectClass}
                  value={number}
                  onChange={(e) =>
                    setNumber(e.target.value ? Number(e.target.value) : "")
                  }
                  aria-label="Filter by WhatsApp number"
                >
                  <option value="">All numbers</option>
                  {numbers.map((n) => (
                    <option key={n.id} value={n.id}>
                      {n.display_phone_number}
                      {n.verified_name ? ` · ${n.verified_name}` : ""}
                      {n.is_default ? " (default)" : ""}
                    </option>
                  ))}
                </select>
              )}
              <div className="flex gap-1 text-sm" role="tablist">
                {(["open", "resolved", ""] as const).map((s) => (
                  <button
                    key={s || "all"}
                    type="button"
                    role="tab"
                    aria-selected={status === s}
                    onClick={() => setStatus(s)}
                    className={`rounded-md px-3 py-1 font-medium ${status === s ? "bg-brand-50 text-brand-700" : "text-slate-600 hover:bg-slate-100"}`}
                  >
                    {s === "open"
                      ? "Open"
                      : s === "resolved"
                        ? "Resolved"
                        : "All"}
                  </button>
                ))}
              </div>
            </div>
            <div className="min-h-0 flex-1 overflow-y-auto">
              {!list ? (
                <LoadingBlock />
              ) : list.length === 0 ? (
                <EmptyBlock
                  title="No conversations"
                  description={
                    abilities?.view_all
                      ? "When a customer messages your WhatsApp number, the chat appears here."
                      : "Conversations assigned to you will appear here."
                  }
                />
              ) : (
                <ul className="divide-y divide-slate-100">
                  {list.map((c) => (
                    <li key={c.id}>
                      <button
                        type="button"
                        onClick={() => select(c.id)}
                        className={`flex w-full gap-3 px-3 py-3 text-left hover:bg-slate-50 ${selected === c.id ? "bg-brand-50/60" : ""}`}
                      >
                        <Avatar name={c.name ?? "?"} />
                        <span className="min-w-0 flex-1">
                          <span className="flex items-baseline justify-between gap-2">
                            <span
                              className={`truncate text-sm ${c.unread_count ? "font-semibold text-slate-900" : "font-medium text-slate-800"}`}
                            >
                              {c.name ?? c.phone}
                            </span>
                            <span className="shrink-0 text-[11px] text-slate-400">
                              {c.last_message_at
                                ? formatDateTime(c.last_message_at)
                                : ""}
                            </span>
                          </span>
                          <span className="mt-0.5 flex items-center justify-between gap-2">
                            <span className="truncate text-xs text-slate-500">
                              {c.last_message_preview ?? "—"}
                            </span>
                            {c.unread_count > 0 && (
                              <span className="shrink-0 rounded-full bg-emerald-600 px-1.5 text-[11px] font-semibold text-white">
                                {c.unread_count}
                              </span>
                            )}
                          </span>
                          <span className="mt-0.5 flex gap-2 text-[11px] text-slate-400">
                            {numbers.length > 1 && c.number && (
                              <span>to {c.number.display_phone_number}</span>
                            )}
                            {c.window_open ? (
                              <span className="text-emerald-600">
                                Reply window open
                              </span>
                            ) : (
                              <span>Window closed</span>
                            )}
                          </span>
                        </span>
                      </button>
                    </li>
                  ))}
                </ul>
              )}
            </div>
          </aside>

          <section
            className={`min-h-0 flex-col ${selected ? "flex" : "hidden lg:flex"}`}
          >
            {selected ? (
              <Thread
                key={selected}
                id={selected}
                onBack={() => select(null)}
                onChanged={loadList}
              />
            ) : (
              <div className="flex flex-1 flex-col items-center justify-center gap-2 p-10 text-center text-sm text-slate-500">
                <ChatBubbleIcon className="size-8 text-emerald-500" />
                Select a conversation to read and reply.
              </div>
            )}
          </section>
        </div>
      )}
    </div>
  );
}

function Thread({
  id,
  onBack,
  onChanged,
}: {
  id: string;
  onBack: () => void;
  onChanged: () => void;
}) {
  const [conversation, setConversation] = useState<WhatsAppConversation | null>(
    null,
  );
  const [messages, setMessages] = useState<WhatsAppMessage[]>([]);
  const [hasMore, setHasMore] = useState(false);
  const [abilities, setAbilities] = useState<WhatsAppInboxAbilities | null>(
    null,
  );
  const [error, setError] = useState<string | null>(null);
  const [text, setText] = useState("");
  const [file, setFile] = useState<File | null>(null);
  const [replyTo, setReplyTo] = useState<WhatsAppMessage | null>(null);
  const [sending, setSending] = useState(false);
  const [sendError, setSendError] = useState<string | null>(null);
  const [loadingOlder, setLoadingOlder] = useState(false);
  const [templateOpen, setTemplateOpen] = useState(false);
  const bottomRef = useRef<HTMLDivElement>(null);
  const fileRef = useRef<HTMLInputElement>(null);
  const lastId = useRef<number | null>(null);

  const load = useCallback(async () => {
    try {
      const res = await whatsappInboxService.thread(id);
      const { messages: latest, has_more, ...conv } = res.data;
      setConversation(conv);
      setAbilities(res.meta.abilities);
      // पुराने (load older) messages रखो; नए / बदले status वाले server से
      setMessages((prev) => {
        const firstLatest = latest[0]?.id ?? Infinity;
        return [...prev.filter((m) => m.id < firstLatest), ...latest];
      });
      setHasMore((prev) => (lastId.current === null ? has_more : prev));
      setError(null);
    } catch (e) {
      setError(getErrorMessage(e));
    }
  }, [id]);

  useEffect(() => {
    // API से data लाना (external system) — पहली बार + polling
    // oxlint-disable-next-line react/set-state-in-effect
    load().then(onChanged);
    const poll = setInterval(load, POLL_MS);
    return () => clearInterval(poll);
  }, [load, onChanged]);

  useEffect(() => {
    const newest = messages.at(-1)?.id ?? null;
    if (newest !== lastId.current) {
      bottomRef.current?.scrollIntoView({ block: "end" });
      lastId.current = newest;
    }
  }, [messages]);

  async function loadOlder() {
    if (!messages[0]) return;
    setLoadingOlder(true);
    try {
      const res = await whatsappInboxService.thread(id, messages[0].id);
      setMessages((prev) => [...res.data.messages, ...prev]);
      setHasMore(res.data.has_more);
    } catch (e) {
      setError(getErrorMessage(e));
    } finally {
      setLoadingOlder(false);
    }
  }

  async function send(e: FormEvent) {
    e.preventDefault();
    const body = text.trim();
    if (!body && !file) return;
    setSending(true);
    setSendError(null);
    try {
      const message = await whatsappInboxService.send(id, {
        text: body || undefined,
        file: file ?? undefined,
        reply_to: replyTo?.id,
      });
      setMessages((prev) => [...prev, message]);
      setText("");
      setFile(null);
      setReplyTo(null);
      if (fileRef.current) fileRef.current.value = "";
      setTimeout(load, 1500); // queue → Cloud API → "accepted"; बाकी status webhooks से
      onChanged();
    } catch (err) {
      setSendError(getErrorMessage(err));
    } finally {
      setSending(false);
    }
  }

  async function toggleStatus() {
    if (!conversation) return;
    try {
      setConversation(
        await whatsappInboxService.update(
          id,
          conversation.status === "resolved" ? "open" : "resolved",
        ),
      );
      onChanged();
    } catch (e) {
      setSendError(getErrorMessage(e));
    }
  }

  if (error && !conversation)
    return <ErrorBlock message={error} onRetry={load} />;
  if (!conversation) return <LoadingBlock />;

  return (
    <>
      <header className="flex flex-wrap items-center gap-3 border-b border-slate-100 p-3">
        <button
          type="button"
          onClick={onBack}
          className="rounded-md p-1 text-slate-500 hover:bg-slate-100 lg:hidden"
          aria-label="Back to conversations"
        >
          <ArrowLeftIcon className="size-5" />
        </button>
        <Avatar name={conversation.name ?? "?"} />
        <div className="min-w-0 flex-1">
          <div className="truncate text-sm font-semibold text-slate-900">
            {conversation.name}
          </div>
          <div className="flex flex-wrap gap-x-3 text-xs text-slate-500">
            {conversation.phone && <span>{conversation.phone}</span>}
            {conversation.number && (
              <span>via {conversation.number.display_phone_number}</span>
            )}
            {conversation.contact_id && (
              <Link
                to={`/contacts/${conversation.contact_id}`}
                className="font-medium text-brand-700 hover:underline"
              >
                Open contact
              </Link>
            )}
          </div>
        </div>
        {abilities?.reply && (
          <button
            type="button"
            className={buttonClass("secondary")}
            onClick={toggleStatus}
          >
            {conversation.status === "resolved" ? "Reopen" : "Resolve"}
          </button>
        )}
      </header>

      <div
        className="min-h-0 flex-1 space-y-2 overflow-y-auto bg-[#efeae2]/60 p-4"
        style={{ maxHeight: "60vh" }}
      >
        {hasMore && (
          <div className="text-center">
            <button
              type="button"
              className="text-xs font-medium text-brand-700 hover:underline"
              onClick={loadOlder}
              disabled={loadingOlder}
            >
              {loadingOlder ? "Loading…" : "Load older messages"}
            </button>
          </div>
        )}
        {messages.map((m) => (
          <Bubble
            key={m.id}
            m={m}
            onReply={
              abilities?.reply &&
              !conversation.blocked_reason &&
              m.status !== "queued"
                ? () => setReplyTo(m)
                : undefined
            }
          />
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
          <p className="text-sm text-slate-500">
            You can read this conversation but do not have permission to reply.
          </p>
        ) : conversation.blocked_reason ? (
          <div className="flex flex-col gap-2 rounded-lg bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200 sm:flex-row sm:items-center sm:justify-between">
            <p className="flex gap-2">
              <AlertIcon className="mt-0.5 size-4 shrink-0" />
              {conversation.template_blocked_reason ??
                conversation.blocked_reason}
            </p>
            {!conversation.template_blocked_reason && (
              <button
                type="button"
                className={buttonClass("primary")}
                onClick={() => setTemplateOpen(true)}
              >
                Send template
              </button>
            )}
          </div>
        ) : (
          <form onSubmit={send} className="space-y-2">
            {replyTo && (
              <div className="flex items-center justify-between gap-2 rounded-lg bg-slate-50 px-3 py-1.5 text-xs text-slate-600 ring-1 ring-slate-200">
                <span className="truncate">
                  Replying to:{" "}
                  {replyTo.body ?? TYPE_LABELS[replyTo.type] ?? replyTo.type}
                </span>
                <button
                  type="button"
                  onClick={() => setReplyTo(null)}
                  aria-label="Cancel reply"
                  className="text-slate-400 hover:text-slate-600"
                >
                  <CloseIcon className="size-4" />
                </button>
              </div>
            )}
            {file && (
              <div className="flex items-center justify-between gap-2 rounded-lg bg-slate-50 px-3 py-1.5 text-xs text-slate-700 ring-1 ring-slate-200">
                <span className="truncate">
                  <PaperclipIcon className="mr-1 inline size-3.5" />
                  {file.name} · {formatSize(file.size)}
                </span>
                <button
                  type="button"
                  aria-label="Remove file"
                  className="text-slate-400 hover:text-slate-600"
                  onClick={() => {
                    setFile(null);
                    if (fileRef.current) fileRef.current.value = "";
                  }}
                >
                  <CloseIcon className="size-4" />
                </button>
              </div>
            )}
            <div className="flex items-end gap-2">
              <input
                ref={fileRef}
                type="file"
                accept={ACCEPT}
                className="hidden"
                onChange={(e) => setFile(e.target.files?.[0] ?? null)}
                aria-label="Attach file"
              />
              <button
                type="button"
                className={buttonClass("secondary")}
                onClick={() => setTemplateOpen(true)}
                title="Send an approved template"
              >
                Template
              </button>
              <button
                type="button"
                className={buttonClass("secondary")}
                onClick={() => fileRef.current?.click()}
                aria-label="Attach a file"
                title="Image, video, audio or document"
              >
                <PaperclipIcon className="size-4" />
              </button>
              <label className="flex-1">
                <span className="sr-only">Message</span>
                <textarea
                  rows={2}
                  maxLength={file ? 1024 : 4096}
                  value={text}
                  onChange={(e) => setText(e.target.value)}
                  onKeyDown={(e) => {
                    if (e.key === "Enter" && !e.shiftKey) {
                      e.preventDefault();
                      e.currentTarget.form?.requestSubmit();
                    }
                  }}
                  className={`${inputClass(false)} resize-none`}
                  placeholder={
                    file ? "Add a caption (optional)…" : "Write a message…"
                  }
                />
              </label>
              <button
                type="submit"
                className={buttonClass("primary")}
                disabled={sending || (!text.trim() && !file)}
              >
                {sending && <SpinnerIcon className="size-4 animate-spin" />}
                Send
              </button>
            </div>
            <p className="text-[11px] text-slate-400">
              Free-form replies allowed until{" "}
              {formatDateTime(conversation.window_expires_at)} (24 hours after
              the customer’s last message). Images up to 5 MB, video/audio 16
              MB.
            </p>
          </form>
        )}
      </footer>
      <SendTemplateModal
        open={templateOpen}
        onClose={() => setTemplateOpen(false)}
        numberId={conversation.number?.id ?? null}
        conversationId={id}
        intro={
          conversation.window_open
            ? undefined
            : "The 24-hour window is closed, so WhatsApp only allows a Meta-approved template. The customer can reply to reopen the chat."
        }
        onSent={(m) => {
          setMessages((prev) => [...prev, m as WhatsAppMessage]);
          setTimeout(load, 1500);
          onChanged();
        }}
      />
    </>
  );
}

function Bubble({ m, onReply }: { m: WhatsAppMessage; onReply?: () => void }) {
  const out = m.direction === "out";
  const label = m.type !== "text" && !m.media ? TYPE_LABELS[m.type] : null;

  return (
    <div className={`group flex ${out ? "justify-end" : "justify-start"}`}>
      <div
        className={`relative max-w-[80%] rounded-2xl px-3 py-2 text-sm shadow-sm ${out ? "rounded-br-md bg-emerald-50 text-slate-800 ring-1 ring-emerald-200" : "rounded-bl-md bg-white text-slate-800 ring-1 ring-slate-200"}`}
      >
        {m.reply_to && (
          <div className="mb-1 rounded-md border-l-2 border-emerald-500 bg-slate-50 px-2 py-1 text-xs text-slate-500">
            {m.reply_to.body}
          </div>
        )}
        {label && (
          <div className="text-xs font-medium text-slate-500">{label}</div>
        )}
        {m.template && (
          <div className="mb-0.5 text-[10px] font-medium tracking-wide text-emerald-700 uppercase">
            Template · {m.template.name}
          </div>
        )}
        {m.media && <Media m={m} />}
        {m.template?.header && (
          <p className="font-semibold">{m.template.header}</p>
        )}
        {m.body && <p className="break-words whitespace-pre-wrap">{m.body}</p>}
        {m.template?.footer && (
          <p className="mt-0.5 text-xs text-slate-400">{m.template.footer}</p>
        )}
        {m.template && m.template.buttons.length > 0 && (
          <div className="mt-1 flex flex-wrap gap-1">
            {m.template.buttons.map((b) => (
              <span
                key={b}
                className="rounded-md bg-white px-2 py-0.5 text-xs text-sky-700 ring-1 ring-slate-200"
              >
                {b}
              </span>
            ))}
          </div>
        )}
        <div className="mt-1 flex items-center justify-end gap-1 text-[10px] text-slate-400">
          {out && m.sent_by && <span>{m.sent_by} ·</span>}
          <span>{m.created_at ? formatDateTime(m.created_at) : ""}</span>
          {out && <StatusTick m={m} />}
        </div>
        {m.status === "failed" && (
          <div className="mt-1 text-[11px] text-rose-700">
            {m.error_message ?? "Not delivered."}
            {m.error_code && (
              <span className="text-rose-400"> (#{m.error_code})</span>
            )}
          </div>
        )}
        {onReply && (
          <button
            type="button"
            onClick={onReply}
            className="absolute -top-2 right-2 hidden rounded bg-white px-1.5 text-[10px] font-medium text-slate-500 shadow ring-1 ring-slate-200 group-hover:block"
          >
            Reply
          </button>
        )}
      </div>
    </div>
  );
}

/** Status सिर्फ़ Meta से: queued (हमारे पास) → accepted (API ने लिया) → sent ✓ → delivered ✓✓ → read (नीले ✓✓) / failed */
function StatusTick({ m }: { m: WhatsAppMessage }) {
  const title = [
    m.sent_at && `Sent ${formatDateTime(m.sent_at)}`,
    m.delivered_at && `Delivered ${formatDateTime(m.delivered_at)}`,
    m.read_at && `Read ${formatDateTime(m.read_at)}`,
    m.failed_at && `Failed ${formatDateTime(m.failed_at)}`,
  ]
    .filter(Boolean)
    .join(" · ");

  switch (m.status) {
    case "queued":
      return (
        <span
          title="Waiting to be sent"
          className="inline-flex items-center gap-0.5"
        >
          <ClockIcon className="size-3" /> Sending…
        </span>
      );
    case "accepted":
      return (
        <span
          title="Accepted by WhatsApp — waiting for the sent confirmation"
          className="inline-flex items-center gap-0.5"
        >
          <ClockIcon className="size-3" /> Accepted
        </span>
      );
    case "sent":
      return (
        <span title={title} aria-label="Sent">
          <CheckIcon className="size-3.5" />
        </span>
      );
    case "delivered":
      return (
        <span title={title} aria-label="Delivered">
          <DoubleCheckIcon className="size-3.5" />
        </span>
      );
    case "read":
      return (
        <span title={title} aria-label="Read" className="text-sky-500">
          <DoubleCheckIcon className="size-3.5" />
        </span>
      );
    case "failed":
      return (
        <span
          title={title}
          className="inline-flex items-center gap-0.5 text-rose-600"
        >
          <AlertIcon className="size-3" /> Failed
        </span>
      );
    default:
      return null;
  }
}

function Media({ m }: { m: WhatsAppMessage }) {
  const media = m.media!;
  if (media.state === "downloading") {
    return (
      <div className="mb-1 flex items-center gap-1.5 text-xs text-slate-500">
        <SpinnerIcon className="size-3.5 animate-spin" /> Loading{" "}
        {TYPE_LABELS[m.type]?.toLowerCase() ?? "file"}…
      </div>
    );
  }
  if (media.state === "unavailable" || !media.url) {
    return (
      <div className="mb-1 text-xs text-slate-500 italic">
        {TYPE_LABELS[m.type] ?? "File"} unavailable
        {media.error ? `: ${media.error}` : ""}
      </div>
    );
  }

  if (m.type === "image" || m.type === "sticker") {
    return (
      <a
        href={media.url}
        target="_blank"
        rel="noopener noreferrer"
        className="mb-1 block"
      >
        <img
          src={media.url}
          alt={m.body ?? "Image"}
          className={`rounded-lg ${m.type === "sticker" ? "size-32 object-contain" : "max-h-72 max-w-full object-cover"}`}
          loading="lazy"
        />
      </a>
    );
  }
  if (m.type === "video") {
    return (
      <video
        src={media.url}
        controls
        preload="metadata"
        className="mb-1 max-h-72 max-w-full rounded-lg"
      />
    );
  }
  if (m.type === "audio") {
    return (
      <audio
        src={media.url}
        controls
        preload="none"
        className="mb-1 max-w-full"
      />
    );
  }

  return (
    <a
      href={media.url}
      target="_blank"
      rel="noopener noreferrer"
      className="mb-1 flex items-center gap-2 rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-700 ring-1 ring-slate-200 hover:bg-slate-100"
    >
      <PaperclipIcon className="size-4 shrink-0" />
      <span className="min-w-0 flex-1 truncate font-medium">
        {media.filename ?? "Document"}
      </span>
      {media.size ? (
        <span className="shrink-0 text-slate-400">
          {formatSize(media.size)}
        </span>
      ) : null}
    </a>
  );
}

function formatSize(bytes: number): string {
  return bytes >= 1024 * 1024
    ? `${(bytes / 1024 / 1024).toFixed(1)} MB`
    : `${Math.max(1, Math.round(bytes / 1024))} KB`;
}

function Avatar({ name }: { name: string }) {
  const letter = name.replace("+", "").slice(0, 1).toUpperCase() || "?";
  return (
    <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-emerald-100 text-sm font-semibold text-emerald-800">
      {letter}
    </span>
  );
}

/** नई chat: contact + business number → approved template (Meta नियम: पहला message template ही) */
function NewChatModal({
  numbers,
  onClose,
  onStarted,
}: {
  numbers: WhatsAppInboxNumber[];
  onClose: () => void;
  onStarted: (conversationId: string) => void;
}) {
  const [query, setQuery] = useState("");
  const [results, setResults] = useState<Contact[]>([]);
  const [contact, setContact] = useState<Contact | null>(null);
  const [numberId, setNumberId] = useState<number>(
    numbers.find((n) => n.is_default)?.id ?? numbers[0]?.id ?? 0,
  );
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (contact || query.trim().length < 2) return;
    const t = setTimeout(() => {
      contactService
        .list({ search: query.trim() })
        .then((r) => setResults(r.data.slice(0, 8)))
        .catch((e) => setError(getErrorMessage(e)));
    }, 300);
    return () => clearTimeout(t);
  }, [query, contact]);

  if (contact) {
    return (
      <SendTemplateModal
        open
        title={`New chat with ${contact.name ?? contact.phone}`}
        intro={`WhatsApp requires the first message to a customer to be a Meta-approved template. It will be sent from ${numbers.find((n) => n.id === numberId)?.display_phone_number ?? "your number"} to ${contact.phone}.`}
        onClose={onClose}
        numberId={numberId}
        submit={(templateId, values) =>
          whatsappTemplateService.startChat(
            contact.id,
            numberId,
            templateId,
            values,
          )
        }
        onSent={(conversationId) => onStarted(conversationId as string)}
      />
    );
  }

  return (
    <Modal title="Start a new WhatsApp chat" open onClose={onClose}>
      <div className="space-y-4">
        {numbers.length > 1 && (
          <label className="block text-sm">
            <span className="mb-1 block font-medium text-slate-700">
              Send from
            </span>
            <select
              className={`${selectClass} w-full`}
              value={numberId}
              onChange={(e) => setNumberId(Number(e.target.value))}
            >
              {numbers.map((n) => (
                <option key={n.id} value={n.id}>
                  {n.display_phone_number}
                  {n.verified_name ? ` · ${n.verified_name}` : ""}
                  {n.is_default ? " (default)" : ""}
                </option>
              ))}
            </select>
          </label>
        )}
        <label className="block text-sm">
          <span className="mb-1 block font-medium text-slate-700">Contact</span>
          <input
            className={inputClass(false)}
            placeholder="Search contacts by name or phone"
            value={query}
            onChange={(e) => setQuery(e.target.value)}
          />
        </label>
        {error && <Notice tone="error">{error}</Notice>}
        <ul className="divide-y divide-slate-100">
          {query.trim().length >= 2 &&
            results.map((c) => (
              <li key={c.id}>
                <button
                  type="button"
                  disabled={c.opt_in_status === "opted_out"}
                  onClick={() => setContact(c)}
                  className="flex w-full items-center justify-between px-2 py-2 text-left text-sm hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50"
                >
                  <span>
                    <span className="font-medium text-slate-900">
                      {c.name ?? c.phone}
                    </span>
                    <span className="ml-2 text-slate-500">{c.phone}</span>
                  </span>
                  {c.opt_in_status === "opted_out" && (
                    <span className="text-xs text-rose-600">Opted out</span>
                  )}
                </button>
              </li>
            ))}
        </ul>
        <p className="text-xs text-slate-400">
          Only message people who agreed to hear from you on WhatsApp.
        </p>
      </div>
    </Modal>
  );
}
