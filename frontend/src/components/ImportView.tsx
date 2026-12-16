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
  const counts = summary.result?.counts ?? summary.preview.counts
  const deletions = summary.result?.deletions ?? summary.preview.deletions
  const rejects = counts.skip + counts.conflict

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
          <ApplyPanel summary={summary} onApplied={replace} onRefresh={reload} />
        )}

        {rejects > 0 && (
          <p>
            <a className="button" href={rejectsUrl(summary.id)} download>
              Download rejects.csv
            </a>{' '}
            <span className="muted">rows that need fixing, with the problem and original values</span>
          </p>
        )}
      </section>

      {deletions.delete + deletions.kept > 0 && (
        <DeletionsTable key={`d-${summary.status}`} importId={summary.id} counts={deletions} applied={applied} />
      )}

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
