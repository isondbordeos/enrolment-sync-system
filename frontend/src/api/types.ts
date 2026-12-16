export const ACTIONS = ['create', 'update', 'unchanged', 'skip', 'conflict'] as const

export type Action = (typeof ACTIONS)[number]

export const REASONS = [
  'ok',
  'invalid_email',
  'missing_field',
  'bad_date',
  'ends_before_start',
  'role_conflict_in_file',
  'stale_source',
  'duplicate_in_file',
] as const

export type Reason = (typeof REASONS)[number]

export type ImportStatus = 'previewed' | 'applying' | 'applied'

export type ActionCounts = Record<Action, number>

export interface DeletionCounts {
  delete: number
  kept: number
  people: number
}

export interface ImportSummary {
  id: string
  filename: string
  status: ImportStatus
  columns: string[]
  preview: { total: number; counts: ActionCounts; deletions: DeletionCounts }
  result: { total: number; counts: ActionCounts; deletions: DeletionCounts } | null
  error: string | null
  created_at: string
  applied_at: string | null
  links: { self: string; rows: string; deletions: string; apply: string; rejects: string }
}

export interface ImportDeletion {
  email: string
  first_name: string
  last_name: string
  course_code: string
  role: string
  status: string
  deleted: boolean
  removes_person: boolean
  message: string
}

export interface ImportRow {
  line: number
  action: Action
  reason: Reason
  message: string
  raw: Record<string, string>
}

export interface PageMeta {
  page: number
  per_page: number
  total: number
  last_page: number
}

export interface RowsPage {
  data: ImportRow[]
  meta: PageMeta
}

export interface DeletionsPage {
  data: ImportDeletion[]
  meta: PageMeta
}

export interface Wrapped<T> {
  data: T
}

export interface RowFilters {
  actions: Action[]
  reason: Reason | null
}
