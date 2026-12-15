/**
 * A list of the most recent imports, so a user can go back to a preview
 * (e.g. after closing the tab) or look at an earlier result.
 */

import { listImports } from '../api/client.ts'
import { useApi } from '../hooks/useApi.ts'
import { formatDateTime, plural } from '../lib/labels.ts'
import { StatusBadge } from './StatusBadge.tsx'

interface Props {
  onOpen: (id: string) => void
}

export function RecentImports({ onOpen }: Props) {
  // [] = no dependencies: load once when the component first appears.
  const { state } = useApi(listImports, [])

  return (
    <section className="card">
      <h2>Recent imports</h2>

      {state.status === 'loading' && <p className="muted">Loading…</p>}
      {state.status === 'error' && <p className="error">{state.error}</p>}
      {state.status === 'ok' && state.data.length === 0 && <p className="muted">No imports yet.</p>}

      {state.status === 'ok' && state.data.length > 0 && (
        <ul className="recent">
          {/* key tells React which list item is which, so it can update
              the list efficiently when it changes. */}
          {state.data.map((item) => (
            <li key={item.id}>
              <button type="button" className="link" onClick={() => onOpen(item.id)}>
                {item.filename}
              </button>
              <span className="muted">
                {plural(item.preview.total, 'row')} · {formatDateTime(item.created_at)}
              </span>
              <StatusBadge status={item.status} />
            </li>
          ))}
        </ul>
      )}
    </section>
  )
}
