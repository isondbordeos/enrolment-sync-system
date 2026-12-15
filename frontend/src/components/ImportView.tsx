/**
 * The page for one import: its totals, the Apply step (or its result), the
 * rejects.csv download, and the table of rows.
 *
 * Filters and page number come from the URL (see lib/route.ts) and are
 * changed through onNavigate, so Back/Forward and reloading keep them.
 */

import { getImport, rejectsUrl } from '../api/client.ts'
import type { Action, RowFilters } from '../api/types.ts'
import { useApi } from '../hooks/useApi.ts'
import { formatDateTime, plural } from '../lib/labels.ts'
import { ActionCounts } from './ActionCounts.tsx'
import { ApplyPanel } from './ApplyPanel.tsx'
import { DeletionsTable } from './DeletionsTable.tsx'
import { RowsTable } from './RowsTable.tsx'
import { StatusBadge } from './StatusBadge.tsx'

interface Props {
  id: string
  filters: RowFilters
  page: number
  /** Change the filters and/or page (updates the URL). */
  onNavigate: (filters: RowFilters, page: number) => void
  onBack: () => void
}

export function ImportView({ id, filters, page, onNavigate, onBack }: Props) {
  const { state, reload, replace } = useApi(() => getImport(id), [id])

  if (state.status === 'loading') {
    return <p className="muted">Loading import…</p>
  }
  if (state.status === 'error') {
    return (
      <div className="card">
        <p className="error">{state.httpStatus === 404 ? 'This import does not exist.' : state.error}</p>
        <button type="button" onClick={onBack}>
          Back to uploads
        </button>
      </div>
    )
  }

  const summary = state.data
  const applied = summary.result !== null
  // Show the actual result once applied, otherwise the preview.
  const counts = summary.result?.counts ?? summary.preview.counts
  const deletions = summary.result?.deletions ?? summary.preview.deletions
  const rejects = counts.skip + counts.conflict

  /** Turn an action tile on or off; filtering always restarts at page 1. */
  function toggleAction(action: Action) {
    const actions = filters.actions.includes(action)
      ? filters.actions.filter((a) => a !== action)
      : [...filters.actions, action]
    onNavigate({ ...filters, actions }, 1)
  }

  return (
    <>
      <section className="card">
        <div className="title-row">
          <h2>{summary.filename}</h2>
          <StatusBadge status={summary.status} />
        </div>
        <p className="muted">
          {plural(summary.preview.total, 'row')} · uploaded {formatDateTime(summary.created_at)}
          {summary.applied_at !== null && <> · applied {formatDateTime(summary.applied_at)}</>}
        </p>

        <h3>{applied ? 'Result' : 'Preview'}</h3>
        <ActionCounts counts={counts} selected={filters.actions} onToggle={toggleAction} />

        {applied ? (
          <p className="success" role="status">
            Import applied: {plural(counts.create, 'enrolment')} created, {plural(counts.update, 'enrolment')} updated,{' '}
            {plural(deletions.delete, 'enrolment')} deleted.
          </p>
        ) : (
          // replace() swaps in the applied import the API returned, without another request.
          <ApplyPanel summary={summary} onApplied={replace} onRefresh={reload} />
        )}

        {/* A normal link (with the download attribute) lets the browser
            stream the file to disk with its usual download UI. */}
        {rejects > 0 && (
          <p>
            <a className="button" href={rejectsUrl(summary.id)} download>
              Download rejects.csv
            </a>{' '}
            <span className="muted">rows that need fixing, with the problem and original values</span>
          </p>
        )}
      </section>

      {/* Only when the file leaves stored enrolments out. key: rebuilt
          after apply, to fetch what actually happened. */}
      {deletions.delete + deletions.kept > 0 && (
        <DeletionsTable key={`d-${summary.status}`} importId={summary.id} counts={deletions} applied={applied} />
      )}

      {/* key: when the import changes from preview to applied, the rows
          table is rebuilt so it fetches the actual results. */}
      <RowsTable
        key={summary.status}
        importId={summary.id}
        filters={filters}
        page={page}
        onChange={onNavigate}
      />
    </>
  )
}
