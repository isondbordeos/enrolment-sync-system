/** A small coloured label for an import's status. */

import type { ImportStatus } from '../api/types.ts'

const LABELS: Record<ImportStatus, string> = {
  previewed: 'Preview',
  applying: 'Applying…',
  applied: 'Applied',
}

export function StatusBadge({ status }: { status: ImportStatus }) {
  // The CSS class (status-previewed, ...) picks the colour.
  return <span className={`badge status-${status}`}>{LABELS[status]}</span>
}
