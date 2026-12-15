/**
 * The stored enrolments this file leaves out.
 *
 * The file is the source of truth, so applying it deletes them, except
 * ones whose stored version is newer than anything in the file: those are
 * kept, and the message says why. This panel shows them all BEFORE Apply,
 * so nothing disappears without being seen first.
 *
 * Its page number is kept in this component (not the URL): it's a
 * secondary list, usually short.
 */

import { useState } from 'react'
import { getDeletions } from '../api/client.ts'
import type { DeletionCounts } from '../api/types.ts'
import { useApi } from '../hooks/useApi.ts'
import { formatCount, plural } from '../lib/labels.ts'

/** Rows per page. */
const PER_PAGE = 50

interface Props {
  importId: string
  counts: DeletionCounts
  /** True once applied: wording switches from "will" to "were". */
  applied: boolean
}

export function DeletionsTable({ importId, counts, applied }: Props) {
  const [page, setPage] = useState(1)
  const { state } = useApi(() => getDeletions(importId, page, PER_PAGE), [importId, page])

  return (
    <section className="card">
      <h3>Not in this file</h3>
      <p>
        {/* Two sentences, built from the counts; "will be" before apply, "were" after. */}
        {counts.delete > 0 && (
          <>
            <strong className="error">
              {plural(counts.delete, 'stored enrolment')} {applied ? 'deleted' : 'will be deleted'}
            </strong>
            {counts.people > 0 && <> (and {plural(counts.people, 'person')} with nothing left)</>}
            {'. '}
          </>
        )}
        {counts.kept > 0 && (
          <>
            {plural(counts.kept, 'enrolment')} {counts.kept === 1 ? 'is' : 'are'} kept because the stored version is
            newer than this file.
          </>
        )}
      </p>

      {state.status === 'loading' && <p className="muted">Loading…</p>}
      {state.status === 'error' && <p className="error">{state.error}</p>}

      {state.status === 'ok' && (
        <>
          <div className="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Action</th>
                  <th>Email</th>
                  <th>Name</th>
                  <th>Course</th>
                  <th>Role</th>
                  <th>Status</th>
                  <th>Details</th>
                </tr>
              </thead>
              <tbody>
                {state.data.data.map((d) => (
                  // Email + course identify an enrolment, so they make a unique key.
                  <tr key={`${d.email}|${d.course_code}`}>
                    <td>
                      <span className={`badge ${d.deleted ? 'action-conflict' : 'action-unchanged'}`}>
                        {d.deleted ? (applied ? 'Deleted' : 'Delete') : 'Keep'}
                      </span>
                    </td>
                    <td>{d.email}</td>
                    <td>{`${d.first_name} ${d.last_name}`}</td>
                    <td>{d.course_code}</td>
                    <td>{d.role}</td>
                    <td>{d.status}</td>
                    <td className="message">{d.message}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>

          {/* Only show paging when there's more than one page. */}
          {state.data.meta.last_page > 1 && (
            <nav className="pager" aria-label="Deletion pages">
              <button type="button" disabled={page <= 1} onClick={() => setPage(page - 1)}>
                ← Previous
              </button>
              <span>
                Page {formatCount(page)} of {formatCount(state.data.meta.last_page)}
              </span>
              <button type="button" disabled={page >= state.data.meta.last_page} onClick={() => setPage(page + 1)}>
                Next →
              </button>
            </nav>
          )}
        </>
      )}
    </section>
  )
}
