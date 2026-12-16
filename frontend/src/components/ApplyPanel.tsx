import { useState } from 'react'
import { ApiError, applyImport } from '../api/client.ts'
import type { ImportSummary } from '../api/types.ts'
import { plural } from '../lib/labels.ts'

interface Props {
  summary: ImportSummary
  onApplied: (summary: ImportSummary) => void
  onRefresh: () => void
}

export function ApplyPanel({ summary, onApplied, onRefresh }: Props) {
  const [confirming, setConfirming] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)

  const { create, update } = summary.preview.counts
  const deletes = summary.preview.deletions.delete
  const changes = create + update + deletes

  async function apply() {
    setBusy(true)
    setError(null)
    try {
      onApplied(await applyImport(summary.id))
    } catch (e) {
      if (e instanceof ApiError && e.status === 409 && e.message.includes('already been applied')) {
        onRefresh()
        return
      }
      setError(e instanceof Error ? e.message : 'Applying failed.')
    } finally {
      setBusy(false)
      setConfirming(false)
    }
  }

  if (summary.status === 'applying') {
    return (
      <div className="panel">
        <p>This import is being applied right now (perhaps in another tab).</p>
        <button type="button" onClick={onRefresh}>
          Check again
        </button>
      </div>
    )
  }

  return (
    <div className="panel">
      {changes === 0 ? (
        <p>Applying this file would change nothing in the database.</p>
      ) : (
        <p>
          Applying will create <strong>{plural(create, 'enrolment')}</strong>, update{' '}
          <strong>{plural(update, 'enrolment')}</strong>
          {deletes > 0 ? (
            <>
              {' '}
              and <strong className="error">delete {plural(deletes, 'enrolment')}</strong> not in this file
            </>
          ) : null}
          . Skipped and conflicting rows are not written.
        </p>
      )}

      {(error ?? summary.error) !== null && (
        <p className="error" role="alert">
          {error ?? summary.error}
        </p>
      )}

      <div className="buttons">
        {!confirming ? (
          <button type="button" className="primary" disabled={busy} onClick={() => setConfirming(true)}>
            Apply import…
          </button>
        ) : (
          <>
            <button type="button" className="primary" disabled={busy} onClick={apply}>
              {busy ? 'Applying… (large files can take a minute)' : 'Yes, apply now'}
            </button>
            <button type="button" disabled={busy} onClick={() => setConfirming(false)}>
              Cancel
            </button>
          </>
        )}
      </div>
    </div>
  )
}
