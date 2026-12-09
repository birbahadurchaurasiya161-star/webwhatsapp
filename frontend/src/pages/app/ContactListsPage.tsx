import { useCallback, useEffect, useState, type FormEvent } from "react";
import { Link } from "react-router";
import { SpinnerIcon } from "@/components/icons";
import {
  Card,
  EmptyBlock,
  ErrorBlock,
  LoadingBlock,
  Modal,
  Notice,
  PageHeader,
} from "@/components/ui/panel";
import { Field } from "@/components/whatsapp/TemplateParts";
import { getErrorMessage } from "@/lib/api";
import { inputClass } from "@/lib/formStyles";
import { buttonClass } from "@/lib/uiStyles";
import { contactListService } from "@/services/campaignService";
import { contactService } from "@/services/contactService";
import type { SavedContactList, SavedListMember } from "@/types/campaign";
import type { Contact } from "@/types/contact";

const OPT_TONE: Record<string, string> = {
  opted_in: "text-emerald-700",
  opted_out: "text-rose-600",
  unknown: "text-slate-400",
};

/** Contact lists — campaign audiences + WhatsApp opt-in management */
export function ContactListsPage() {
  const [lists, setLists] = useState<SavedContactList[] | null>(null);
  const [manage, setManage] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<{
    tone: "success" | "error";
    text: string;
  } | null>(null);
  const [selected, setSelected] = useState<SavedContactList | null>(null);
  const [creating, setCreating] = useState(false);

  const load = useCallback(async () => {
    try {
      const res = await contactListService.list();
      setLists(res.data);
      setManage(res.meta.abilities.manage);
      setSelected((s) =>
        s ? (res.data.find((l) => l.id === s.id) ?? null) : null,
      );
      setError(null);
    } catch (e) {
      setError(getErrorMessage(e));
    }
  }, []);

  useEffect(() => {
    const t = setTimeout(load, 0);
    return () => clearTimeout(t);
  }, [load]);

  // Stable callbacks — inline arrow हर render पर नया होता और ListPanel का load effect बार-बार चलता
  const showError = useCallback(
    (text: string) => setNotice({ tone: "error", text }),
    [],
  );
  const changed = useCallback(
    async (msg: string | null) => {
      setNotice(msg ? { tone: "success", text: msg } : null);
      await load();
    },
    [load],
  );

  return (
    <div className="space-y-6">
      <PageHeader
        title="Contact lists"
        description="Group contacts for campaigns and record their WhatsApp opt-in."
        actions={
          <>
            <Link to="/campaigns" className={buttonClass("secondary")}>
              Campaigns
            </Link>
            {manage && (
              <button
                type="button"
                className={buttonClass("primary")}
                onClick={() => setCreating(true)}
              >
                New list
              </button>
            )}
          </>
        }
      />
      {notice && <Notice tone={notice.tone}>{notice.text}</Notice>}

      {error ? (
        <ErrorBlock message={error} onRetry={load} />
      ) : !lists ? (
        <LoadingBlock />
      ) : lists.length === 0 ? (
        <Card className="p-6">
          <EmptyBlock
            title="No lists yet"
            description="Create a list, add contacts and use it as a campaign audience."
          />
        </Card>
      ) : (
        <div className="grid gap-6 lg:grid-cols-[18rem_1fr]">
          <Card className="divide-y divide-slate-100 self-start">
            {lists.map((l) => (
              <button
                key={l.id}
                type="button"
                onClick={() => setSelected(l)}
                className={`block w-full px-4 py-3 text-left text-sm ${selected?.id === l.id ? "bg-brand-50" : "hover:bg-slate-50"}`}
              >
                <p className="font-medium text-slate-900">{l.name}</p>
                <p className="text-xs text-slate-500">
                  {l.members_count} contacts · {l.opted_in_count} opted in
                  {l.opted_out_count > 0 &&
                    ` · ${l.opted_out_count} unsubscribed`}
                </p>
              </button>
            ))}
          </Card>
          {selected ? (
            <ListPanel
              key={selected.id}
              list={selected}
              manage={manage}
              onChanged={changed}
              onError={showError}
            />
          ) : (
            <Card className="p-6 text-center text-sm text-slate-500">
              Choose a list to see its contacts.
            </Card>
          )}
        </div>
      )}

      {creating && (
        <CreateListModal
          onClose={() => setCreating(false)}
          onCreated={async (l) => {
            setCreating(false);
            await load();
            setSelected(l);
          }}
        />
      )}
    </div>
  );
}

function CreateListModal({
  onClose,
  onCreated,
}: {
  onClose: () => void;
  onCreated: (l: SavedContactList) => void;
}) {
  const [name, setName] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  async function submit(e: FormEvent) {
    e.preventDefault();
    setSaving(true);
    try {
      onCreated(await contactListService.create(name, null));
    } catch (err) {
      setError(getErrorMessage(err));
    } finally {
      setSaving(false);
    }
  }

  return (
    <Modal title="New contact list" open onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        <Field label="Name" error={error ?? undefined}>
          <input
            className={inputClass(!!error)}
            maxLength={120}
            value={name}
            onChange={(e) => setName(e.target.value)}
          />
        </Field>
        <div className="flex justify-end gap-2">
          <button
            type="button"
            className={buttonClass("secondary")}
            onClick={onClose}
          >
            Cancel
          </button>
          <button
            type="submit"
            className={buttonClass("primary")}
            disabled={saving || !name.trim()}
          >
            Create
          </button>
        </div>
      </form>
    </Modal>
  );
}

function ListPanel({
  list,
  manage,
  onChanged,
  onError,
}: {
  list: SavedContactList;
  manage: boolean;
  onChanged: (message: string | null) => Promise<void>;
  onError: (text: string) => void;
}) {
  const [search, setSearch] = useState("");
  const [page, setPage] = useState(1);
  const [members, setMembers] = useState<{
    data: SavedListMember[];
    meta: { last_page: number; total: number };
  } | null>(null);
  const [adding, setAdding] = useState(false);
  const [optIn, setOptIn] = useState(false);

  const load = useCallback(async () => {
    try {
      setMembers(
        await contactListService.members(list.id, {
          search: search || undefined,
          page,
        }),
      );
    } catch (e) {
      onError(getErrorMessage(e));
    }
  }, [list.id, search, page, onError]);

  useEffect(() => {
    const t = setTimeout(load, search ? 300 : 0);
    return () => clearTimeout(t);
  }, [load, search]);

  async function run(fn: () => Promise<string>) {
    try {
      const msg = await fn();
      await onChanged(msg);
      await load();
    } catch (e) {
      onError(getErrorMessage(e));
    }
  }

  return (
    <Card>
      <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 p-4">
        <div>
          <h2 className="font-semibold text-slate-900">{list.name}</h2>
          <p className="text-xs text-slate-500">
            {list.members_count} contacts · {list.opted_in_count} opted in
          </p>
        </div>
        {manage && (
          <div className="flex flex-wrap gap-2">
            <button
              type="button"
              className={buttonClass("primary")}
              onClick={() => setAdding(true)}
            >
              Add contacts
            </button>
            <button
              type="button"
              className={buttonClass("secondary")}
              onClick={() => setOptIn(true)}
            >
              WhatsApp opt-in
            </button>
            <button
              type="button"
              className="rounded-lg px-3 py-2 text-sm text-rose-600 hover:bg-rose-50"
              onClick={() => {
                if (
                  window.confirm(
                    `Delete list “${list.name}”? Contacts are kept.`,
                  )
                ) {
                  void run(() => contactListService.remove(list.id));
                }
              }}
            >
              Delete list
            </button>
          </div>
        )}
      </div>
      <div className="border-b border-slate-100 p-4">
        <input
          className={inputClass(false)}
          placeholder="Search name or phone"
          value={search}
          onChange={(e) => {
            setSearch(e.target.value);
            setPage(1);
          }}
        />
      </div>
      {!members ? (
        <LoadingBlock />
      ) : members.data.length === 0 ? (
        <p className="p-6 text-center text-sm text-slate-500">
          No contacts in this list{search ? " match" : " yet"}.
        </p>
      ) : (
        <ul className="divide-y divide-slate-100">
          {members.data.map((m) => (
            <li
              key={m.id}
              className="flex items-center justify-between gap-2 px-4 py-2 text-sm"
            >
              <div>
                <Link
                  to={`/contacts/${m.id}`}
                  className="font-medium text-slate-800 hover:text-brand-700"
                >
                  {m.name || m.phone}
                </Link>
                <p className="text-xs text-slate-500">{m.phone}</p>
              </div>
              <div className="flex items-center gap-3">
                <span
                  className={`text-xs ${OPT_TONE[m.opt_in_status] ?? OPT_TONE.unknown}`}
                >
                  {m.opt_in_status === "opted_in"
                    ? "Opted in"
                    : m.opt_in_status === "opted_out"
                      ? "Unsubscribed"
                      : "No opt-in"}
                  {m.stopped_marketing && " · no marketing"}
                </span>
                {manage && (
                  <button
                    type="button"
                    className="text-xs text-slate-400 hover:text-rose-600"
                    onClick={() =>
                      void run(() =>
                        contactListService.removeMembers(list.id, [m.id]),
                      )
                    }
                  >
                    Remove
                  </button>
                )}
              </div>
            </li>
          ))}
        </ul>
      )}
      {members && members.meta.last_page > 1 && (
        <div className="flex justify-end gap-2 border-t border-slate-100 p-4">
          <button
            type="button"
            className={buttonClass("secondary")}
            disabled={page <= 1}
            onClick={() => setPage((p) => p - 1)}
          >
            Previous
          </button>
          <button
            type="button"
            className={buttonClass("secondary")}
            disabled={page >= members.meta.last_page}
            onClick={() => setPage((p) => p + 1)}
          >
            Next
          </button>
        </div>
      )}

      {adding && (
        <AddContactsModal
          onClose={() => setAdding(false)}
          onAdd={async (ids) => {
            setAdding(false);
            await run(() => contactListService.addMembers(list.id, ids));
          }}
        />
      )}
      {optIn && (
        <OptInModal
          list={list}
          onClose={() => setOptIn(false)}
          onSubmit={async (status, consent) => {
            setOptIn(false);
            await run(() =>
              contactListService.setOptIn(list.id, status, consent),
            );
          }}
        />
      )}
    </Card>
  );
}

function AddContactsModal({
  onClose,
  onAdd,
}: {
  onClose: () => void;
  onAdd: (ids: string[]) => void;
}) {
  const [search, setSearch] = useState("");
  const [results, setResults] = useState<Contact[] | null>(null);
  const [picked, setPicked] = useState<Record<string, Contact>>({});

  useEffect(() => {
    const t = setTimeout(async () => {
      try {
        const res = await contactService.list({
          search: search || undefined,
          per_page: 20,
        });
        setResults(res.data);
      } catch {
        setResults([]);
      }
    }, 300);
    return () => clearTimeout(t);
  }, [search]);

  const ids = Object.keys(picked);

  return (
    <Modal title="Add contacts" open onClose={onClose}>
      <div className="space-y-3">
        <input
          className={inputClass(false)}
          placeholder="Search contacts by name, phone or email"
          value={search}
          onChange={(e) => setSearch(e.target.value)}
        />
        <div className="max-h-72 divide-y divide-slate-100 overflow-y-auto rounded-lg ring-1 ring-slate-200">
          {!results ? (
            <p className="flex items-center gap-2 p-3 text-sm text-slate-500">
              <SpinnerIcon className="size-4 animate-spin" /> Searching…
            </p>
          ) : results.length === 0 ? (
            <p className="p-3 text-sm text-slate-500">No contacts found.</p>
          ) : (
            results.map((c) => (
              <label
                key={c.id}
                className="flex cursor-pointer items-center gap-3 px-3 py-2 text-sm hover:bg-slate-50"
              >
                <input
                  type="checkbox"
                  checked={!!picked[c.id]}
                  onChange={(e) =>
                    setPicked((p) => {
                      const next = { ...p };
                      if (e.target.checked) next[c.id] = c;
                      else delete next[c.id];
                      return next;
                    })
                  }
                />
                <span className="flex-1">
                  <span className="font-medium text-slate-800">
                    {c.name || c.phone}
                  </span>
                  <span className="block text-xs text-slate-500">
                    {c.phone}
                  </span>
                </span>
                <span
                  className={`text-xs ${OPT_TONE[c.opt_in_status] ?? OPT_TONE.unknown}`}
                >
                  {c.opt_in_status.replace("_", " ")}
                </span>
              </label>
            ))
          )}
        </div>
        <div className="flex justify-end gap-2">
          <button
            type="button"
            className={buttonClass("secondary")}
            onClick={onClose}
          >
            Cancel
          </button>
          <button
            type="button"
            className={buttonClass("primary")}
            disabled={ids.length === 0}
            onClick={() => onAdd(ids)}
          >
            Add {ids.length || ""} contact{ids.length === 1 ? "" : "s"}
          </button>
        </div>
      </div>
    </Modal>
  );
}

function OptInModal({
  list,
  onClose,
  onSubmit,
}: {
  list: SavedContactList;
  onClose: () => void;
  onSubmit: (status: "opted_in" | "opted_out", consent: boolean) => void;
}) {
  const [status, setStatus] = useState<"opted_in" | "opted_out">("opted_in");
  const [consent, setConsent] = useState(false);

  return (
    <Modal title={`WhatsApp opt-in — ${list.name}`} open onClose={onClose}>
      <div className="space-y-4 text-sm">
        <label className="flex items-start gap-2">
          <input
            type="radio"
            className="mt-1"
            checked={status === "opted_in"}
            onChange={() => setStatus("opted_in")}
          />
          <span>
            Record opt-in for everyone in this list
            <span className="block text-xs text-slate-500">
              Contacts who unsubscribed are not changed — they must send START
              themselves.
            </span>
          </span>
        </label>
        <label className="flex items-start gap-2">
          <input
            type="radio"
            className="mt-1"
            checked={status === "opted_out"}
            onChange={() => setStatus("opted_out")}
          />
          <span>
            Opt everyone out
            <span className="block text-xs text-slate-500">
              They will no longer receive campaigns or automated messages.
            </span>
          </span>
        </label>
        {status === "opted_in" && (
          <label className="flex items-start gap-2 rounded-lg bg-amber-50 p-3 text-amber-900 ring-1 ring-amber-200">
            <input
              type="checkbox"
              className="mt-1"
              checked={consent}
              onChange={(e) => setConsent(e.target.checked)}
            />
            <span>
              I confirm these customers agreed to receive WhatsApp messages from
              my business (for example via a form, checkout checkbox or in a
              chat), as WhatsApp’s Business Messaging Policy requires.
            </span>
          </label>
        )}
        <div className="flex justify-end gap-2">
          <button
            type="button"
            className={buttonClass("secondary")}
            onClick={onClose}
          >
            Cancel
          </button>
          <button
            type="button"
            className={buttonClass(
              status === "opted_out" ? "danger" : "primary",
            )}
            disabled={status === "opted_in" && !consent}
            onClick={() => onSubmit(status, consent)}
          >
            {status === "opted_in" ? "Record opt-in" : "Opt out"}
          </button>
        </div>
      </div>
    </Modal>
  );
}
