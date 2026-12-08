import { useRef, useState, type DragEvent, type FormEvent } from 'react'
import { DownloadIcon, SpinnerIcon, UploadIcon } from '@/components/icons'
import { Modal, Notice } from '@/components/ui/panel'
import { getErrorMessage, getValidationErrors } from '@/lib/api'
import { SAMPLE_CSV } from '@/lib/contacts'
import { formatNumber } from '@/lib/format'
import { inputClass } from '@/lib/formStyles'
import { buttonClass } from '@/lib/uiStyles'
import { contactService } from '@/services/contactService'
import type { ImportResult } from '@/types/contact'

const MAX_BYTES = 2 * 1024 * 1024

function downloadSample() {
  const url = URL.createObjectURL(new Blob([SAMPLE_CSV], { type: 'text/csv;charset=utf-8' }))
  const link = document.createElement('a')
  link.href = url
  link.download = 'contacts-sample.csv'
  link.click()
  URL.revokeObjectURL(url)
}

/**
 * CSV import: file चुनो → duplicate पर skip/update → upload → summary + row-wise errors।
 * Backend हर row को validate करता है; गलत rows छोड़कर बाकी import होती हैं।
 */
export function ImportContactsModal({ onClose, onImported }: { onClose: () => void; onImported: () => void }) {
  const inputRef = useRef<HTMLInputElement>(null)
  const [file, setFile] = useState<File | null>(null)
  const [duplicateAction, setDuplicateAction] = useState<'skip' | 'update'>('skip')
  const [countryCode, setCountryCode] = useState('91')
  const [error, setError] = useState<string | null>(null)
  const [uploading, setUploading] = useState(false)
  const [result, setResult] = useState<ImportResult | null>(null)
  const [dragging, setDragging] = useState(false)

  function choose(selected: File | undefined | null) {
    setError(null)
    if (!selected) return
    if (!/\.(csv|txt)$/i.test(selected.name)) {
      setError('Please choose a .csv file.')
      return
    }
    if (selected.size > MAX_BYTES) {
      setError('The CSV file may not be larger than 2 MB.')
      return
    }
    setFile(selected)
  }

  function onDrop(event: DragEvent) {
    event.preventDefault()
    setDragging(false)
    choose(event.dataTransfer.files[0])
  }

  async function submit(event: FormEvent) {
    event.preventDefault()
    if (!file) {
      setError('Choose a CSV file to import.')
      return
    }
    setUploading(true)
    setError(null)
    try {
      const res = await contactService.importCsv(file, duplicateAction, countryCode.replace(/\D/g, ''))
      setResult(res)
      if (res.summary.created + res.summary.updated > 0) onImported()
    } catch (e) {
      const fields = getValidationErrors(e)
      setError(fields ? Object.values(fields)[0] : getErrorMessage(e))
    } finally {
      setUploading(false)
    }
  }

  if (result) {
    const s = result.summary
    return (
      <Modal title="Import finished" open onClose={onClose} wide>
        <div className="space-y-5">
          <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
            <ResultStat label="Added" value={s.created} tone="text-emerald-700" />
            <ResultStat label="Updated" value={s.updated} tone="text-sky-700" />
            <ResultStat label="Skipped" value={s.skipped} tone="text-slate-700" />
            <ResultStat label="Failed" value={s.failed} tone="text-rose-700" />
          </div>
          <p className="text-sm text-slate-600">
            {formatNumber(s.total_rows)} rows read.{' '}
            {s.skipped > 0 && duplicateAction === 'skip' && 'Skipped rows are contacts that already exist or appear twice in the file.'}
          </p>

          {result.errors.length > 0 && (
            <div>
              <h3 className="text-sm font-semibold text-slate-900">Rows that need attention</h3>
              <div className="mt-2 max-h-64 overflow-y-auto rounded-lg border border-slate-200">
                <table className="min-w-full divide-y divide-slate-100 text-sm">
                  <thead className="sticky top-0 bg-slate-50 text-left text-xs font-medium text-slate-500 uppercase">
                    <tr>
                      <th className="w-20 px-4 py-2">Row</th>
                      <th className="px-4 py-2">Problem</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {result.errors.map((e) => (
                      <tr key={`${e.row}-${e.message}`}>
                        <td className="px-4 py-2 text-slate-500 tabular-nums">{e.row}</td>
                        <td className="px-4 py-2 text-slate-700">{e.message}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              {result.errors.length >= 100 && (
                <p className="mt-2 text-xs text-slate-500">Showing the first {result.errors.length} problems.</p>
              )}
            </div>
          )}

          <div className="flex justify-end gap-2 border-t border-slate-100 pt-4">
            <button
              type="button"
              onClick={() => {
                setResult(null)
                setFile(null)
              }}
              className={buttonClass('secondary')}
            >
              Import another file
            </button>
            <button type="button" onClick={onClose} className={buttonClass('primary')}>
              Done
            </button>
          </div>
        </div>
      </Modal>
    )
  }

  return (
    <Modal title="Import contacts from CSV" open onClose={onClose} wide>
      <form onSubmit={submit} className="space-y-5">
        {error && <Notice tone="error">{error}</Notice>}

        <div
          onDragOver={(e) => {
            e.preventDefault()
            setDragging(true)
          }}
          onDragLeave={() => setDragging(false)}
          onDrop={onDrop}
          className={`rounded-xl border-2 border-dashed px-6 py-8 text-center transition ${
            dragging ? 'border-brand-500 bg-brand-50' : 'border-slate-300 bg-slate-50'
          }`}
        >
          <UploadIcon className="mx-auto size-8 text-slate-400" />
          {file ? (
            <p className="mt-3 text-sm text-slate-900">
              <span className="font-medium">{file.name}</span> <span className="text-slate-500">({Math.ceil(file.size / 1024)} KB)</span>
            </p>
          ) : (
            <p className="mt-3 text-sm text-slate-600">Drag and drop a CSV file here, or</p>
          )}
          <button type="button" onClick={() => inputRef.current?.click()} className={`${buttonClass('secondary')} mt-3`}>
            {file ? 'Choose a different file' : 'Choose file'}
          </button>
          <input
            ref={inputRef}
            type="file"
            accept=".csv,text/csv"
            className="sr-only"
            aria-label="CSV file"
            onChange={(e) => {
              choose(e.target.files?.[0])
              e.target.value = ''
            }}
          />
          <p className="mt-3 text-xs text-slate-500">Up to 5,000 contacts · max 2 MB</p>
        </div>

        <div className="rounded-lg bg-slate-50 px-4 py-3 text-sm text-slate-600">
          <p>
            The first row must be a header. Columns: <strong>Name</strong>, <strong>Mobile</strong> (required), <strong>Email</strong>,{' '}
            <strong>Company</strong>, <strong>Address</strong>.
          </p>
          <button type="button" onClick={downloadSample} className="mt-2 inline-flex items-center gap-1 font-medium text-brand-700 hover:text-brand-800">
            <DownloadIcon className="size-4" /> Download sample CSV
          </button>
        </div>

        <div className="grid gap-5 sm:grid-cols-2">
          <fieldset>
            <legend className="text-sm font-medium text-slate-700">If a mobile number already exists</legend>
            <div className="mt-2 space-y-2 text-sm">
              <label className="flex items-start gap-2">
                <input type="radio" name="duplicate" checked={duplicateAction === 'skip'} onChange={() => setDuplicateAction('skip')} className="mt-0.5" />
                <span>
                  <span className="font-medium text-slate-900">Skip it</span>
                  <span className="block text-xs text-slate-500">Keep the existing contact unchanged.</span>
                </span>
              </label>
              <label className="flex items-start gap-2">
                <input type="radio" name="duplicate" checked={duplicateAction === 'update'} onChange={() => setDuplicateAction('update')} className="mt-0.5" />
                <span>
                  <span className="font-medium text-slate-900">Update it</span>
                  <span className="block text-xs text-slate-500">Fill in details from the file (empty cells are ignored).</span>
                </span>
              </label>
            </div>
          </fieldset>
          <div>
            <label htmlFor="import-country" className="block text-sm font-medium text-slate-700">
              Default country code
            </label>
            <div className="relative mt-2">
              <span className="pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-sm text-slate-500">+</span>
              <input
                id="import-country"
                value={countryCode}
                onChange={(e) => setCountryCode(e.target.value.replace(/\D/g, '').slice(0, 4))}
                inputMode="numeric"
                className={`${inputClass(false)} pl-7`}
              />
            </div>
            <p className="mt-1.5 text-xs text-slate-500">Added to numbers written without a country code, e.g. 98765 43210.</p>
          </div>
        </div>

        <div className="flex justify-end gap-2 border-t border-slate-100 pt-4">
          <button type="button" onClick={onClose} className={buttonClass('secondary')}>
            Cancel
          </button>
          <button type="submit" disabled={uploading || !file} className={buttonClass('primary')}>
            {uploading ? <SpinnerIcon className="size-4 animate-spin" /> : <UploadIcon className="size-4" />}
            {uploading ? 'Importing…' : 'Import contacts'}
          </button>
        </div>
      </form>
    </Modal>
  )
}

function ResultStat({ label, value, tone }: { label: string; value: number; tone: string }) {
  return (
    <div className="rounded-lg border border-slate-200 px-4 py-3">
      <p className="text-xs font-medium text-slate-500">{label}</p>
      <p className={`mt-1 text-2xl font-semibold tabular-nums ${tone}`}>{formatNumber(value)}</p>
    </div>
  )
}
