/**
 * The classified rows of an import, one page at a time, with filters.
 *
 * Only one page (100 rows) is ever fetched and drawn, so the screen stays
 * fast even for a 200,000-row file. The backend does the filtering and
 * counting.
 */

import { getRows } from '../api/client.ts'
import { REASONS, type ImportRow, type Reason, type RowFilters } from '../api/types.ts'
import { useApi } from '../hooks/useApi.ts'
import { ACTION_LABELS, REASON_LABELS, formatCount } from '../lib/labels.ts'

/** Rows per page. The API allows up to 500. */
const PER_PAGE = 100

interface Props {
  importId: string
  filters: RowFilters
  page: number
  onChange: (filters: RowFilters, page: number) => void
}

export function RowsTable({ importId, filters, page, onChange }: Props) {
  // Arrays are compared by identity in dependency lists, so the actions are
  // turned into a string; otherwise every render would count as a change.
  const { state } = useApi(
    () => getRows(importId, filters, page, PER_PAGE),
    [importId, filters.actions.join(','), filters.reason, page],
  )

  const hasFilters = filters.actions.length > 0 || filters.reason !== null

  return (
    <section className="card">
      <div className="title-row">
        <h3>Rows</h3>

        {/* <select> for the reason filter. Its value is a string, so "" stands for "any". */}
        <label className="inline">
          Reason{' '}
          <select
            value={filters.reason ?? ''}
            onChange={(e) => {
              const value = e.target.value
              onChange({ ...filters, reason: value === '' ? null : (value as Reason) }, 1)
            }}
          >
            <option value="">Any</option>
            {REASONS.map((reason) => (
              <option key={reason} value={reason}>
                {REASON_LABELS[reason]}
              </option>
            ))}
          </select>
        </label>

        {hasFilters && (
          <button type="button" className="link" onClick={() => onChange({ actions: [], reason: null }, 1)}>
            Clear filters
          </button>
        )}
      </div>

      {state.status === 'loading' && <p className="muted">Loading rows…</p>}
      {state.status === 'error' && <p className="error">{state.error}</p>}

      {state.status === 'ok' && (
        <>
          {state.data.meta.total === 0 ? (
            <p className="muted">No rows match these filters.</p>
          ) : (
            // The wrapper scrolls sideways on narrow screens instead of squashing the table.
            <div className="table-wrap">
              <table>
                <thead>
                  <tr>
                    <th>Line</th>
                    <th>Action</th>
                    <th>Reason</th>
                    <th>Details</th>
                    <th>Email</th>
                    <th>Name</th>
                    <th>Course</th>
                    <th>Role</th>
                    <th>Status</th>
                  </tr>
                </thead>
                <tbody>
                  {state.data.data.map((row) => (
                    <Row key={row.line} row={row} />
                  ))}
                </tbody>
              </table>
            </div>
          )}

          <Pager
            page={state.data.meta.page}
            lastPage={state.data.meta.last_page}
            total={state.data.meta.total}
            onPage={(p) => onChange(filters, p)}
          />
        </>
      )}
    </section>
  )
}

/**
 * One table row. The values shown are the ORIGINAL values from the file
 * (before normalisation), so a user can find the row in their spreadsheet.
 * `?? ''` covers a column the file didn't have.
 */
function Row({ row }: { row: ImportRow }) {
  const raw = row.raw
  return (
    <tr>
      <td className="num">{row.line}</td>
      <td>
        <span className={`badge action-${row.action}`}>{ACTION_LABELS[row.action]}</span>
      </td>
      <td>{row.reason === 'ok' ? '' : REASON_LABELS[row.reason]}</td>
      <td className="message">{row.message}</td>
      <td>{raw.email ?? ''}</td>
      <td>{`${raw.first_name ?? ''} ${raw.last_name ?? ''}`.trim()}</td>
      <td>{raw.course_code ?? ''}</td>
      <td>{raw.role ?? ''}</td>
      <td>{raw.status ?? ''}</td>
    </tr>
  )
}

interface PagerProps {
  page: number
  lastPage: number
  total: number
  onPage: (page: number) => void
}

/** "Previous · Page 2 of 2,000 · Next", plus how many rows match. */
function Pager({ page, lastPage, total, onPage }: PagerProps) {
  return (
    <nav className="pager" aria-label="Pages">
      <button type="button" disabled={page <= 1} onClick={() => onPage(page - 1)}>
        ← Previous
      </button>
      <span>
        Page {formatCount(page)} of {formatCount(Math.max(lastPage, 1))} · {formatCount(total)} rows
      </span>
      <button type="button" disabled={page >= lastPage} onClick={() => onPage(page + 1)}>
        Next →
      </button>
    </nav>
  )
}
