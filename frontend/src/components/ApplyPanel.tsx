/**
 * The "Apply" step: says what applying will do, asks for confirmation, then
 * calls the API and reports back.
 *
 * Applying re-checks the file against the database as it is now, so the
 * result may differ from the preview (e.g. if someone else imported in the
 * meantime). The result totals shown afterwards are what really happened.
 */

import { useState } from 'react'
import { ApiError, applyImport } from '../api/client.ts'
import type { ImportSummary } from '../api/types.ts'
import { plural } from '../lib/labels.ts'

interface Props {
  summary: ImportSummary
  /** Called with the updated import once it's applied. */
  onApplied: (summary: ImportSummary) => void
  /** Ask the parent to fetch the import again (e.g. it's busy elsewhere). */
  onRefresh: () => void
}

export function ApplyPanel({ summary, onApplied, onRefresh }: Props) {
  // Two-step button: first click asks "are you sure?", second click applies.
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
      // 409 "already applied" means another tab or person got there first:
      // reload to show the real state rather than an error.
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
          {/* Deletions are the risky part, so they get a colour of their own. */}
          {deletes > 0 ? (
            <>
              {' '}
              and <strong className="error">delete {plural(deletes, 'enrolment')}</strong> not in this file
            </>
          ) : null}
          . Skipped and conflicting rows are not written.
        </p>
      )}

      {/* An earlier failed attempt (saved by the backend) or this one. */}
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
            {/* <>...</> is a "fragment": groups elements without adding a wrapper element. */}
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
