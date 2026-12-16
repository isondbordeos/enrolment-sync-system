import type { ImportStatus } from '../api/types.ts'

const LABELS: Record<ImportStatus, string> = {
  previewed: 'Preview',
  applying: 'Applying…',
  applied: 'Applied',
}

export function StatusBadge({ status }: { status: ImportStatus }) {
  return <span className={`badge status-${status}`}>{LABELS[status]}</span>
}
