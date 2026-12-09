import { useState } from "react";
import { SpinnerIcon } from "@/components/icons";
import { Modal } from "@/components/ui/panel";
import { getErrorMessage } from "@/lib/api";
import { buttonClass, selectClass } from "@/lib/uiStyles";

/** Disable करते समय कारण (audit log में दर्ज होता है) */
export function ReasonModal({
  title,
  onClose,
  onSubmit,
}: {
  title: string;
  onClose: () => void;
  onSubmit: (reason: string) => Promise<void>;
}) {
  const [reason, setReason] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  return (
    <Modal title={title} open onClose={onClose}>
      <form
        className="space-y-4"
        onSubmit={async (e) => {
          e.preventDefault();
          setBusy(true);
          setError(null);
          try {
            await onSubmit(reason.trim());
          } catch (err) {
            setError(getErrorMessage(err));
          } finally {
            setBusy(false);
          }
        }}
      >
        <label className="block text-sm">
          <span className="font-medium text-slate-700">Reason</span>
          <textarea
            className={`${selectClass} mt-1 w-full`}
            rows={3}
            required
            minLength={3}
            maxLength={500}
            value={reason}
            onChange={(e) => setReason(e.target.value)}
            placeholder="e.g. copyright complaint, license unclear, outdated"
          />
        </label>
        {error && <p className="text-sm text-rose-700">{error}</p>}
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
            className={buttonClass("danger")}
            disabled={busy || reason.trim().length < 3}
          >
            {busy && <SpinnerIcon className="size-4 animate-spin" />} Disable
          </button>
        </div>
      </form>
    </Modal>
  );
}
