/**
 * TypeScript descriptions of the JSON the backend API sends.
 *
 * These mirror app/Http/Resources/ImportResource.php and
 * ImportController::rows() in the backend. Describing them once here lets
 * the compiler check every component that reads API data: a typo like
 * `row.acton` is a compile error, not a blank cell on screen.
 */

/**
 * Every action, in the order the UI shows them. "as const" makes TypeScript
 * keep the exact strings ('create', 'update', ...) instead of widening them
 * to string[], so the Action type below can be derived from this one list.
 */
export const ACTIONS = ['create', 'update', 'unchanged', 'skip', 'conflict'] as const

/** One of the five actions. `(typeof ACTIONS)[number]` means "any element of ACTIONS". */
export type Action = (typeof ACTIONS)[number]

/** Every reason code, as in the brief and App\Import\Reason. */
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

/** Where an import is in its life. */
export type ImportStatus = 'previewed' | 'applying' | 'applied'

/** Totals per action, e.g. { create: 32, update: 0, ... }. */
export type ActionCounts = Record<Action, number>

/** An uploaded file and what happened to it (GET /api/imports/{id}). */
export interface ImportSummary {
  id: string
  filename: string
  status: ImportStatus
  /** The file's header columns, in file order. */
  columns: string[]
  /** What the preview said would happen. */
  preview: { total: number; counts: ActionCounts }
  /** What actually happened, once applied (null until then). */
  result: { total: number; counts: ActionCounts } | null
  /** Why the last apply attempt failed, if it did. */
  error: string | null
  /** ISO-8601 timestamps. */
  created_at: string
  applied_at: string | null
  links: { self: string; rows: string; apply: string; rejects: string }
}

/** One classified CSV row (an element of GET /api/imports/{id}/rows). */
export interface ImportRow {
  line: number
  action: Action
  reason: Reason
  message: string
  /** The row's original values, column name => value. */
  raw: Record<string, string>
}

/** One page of rows, plus where it sits in the whole list. */
export interface RowsPage {
  data: ImportRow[]
  meta: { page: number; per_page: number; total: number; last_page: number }
}

/** Laravel wraps single resources and collections in { data: ... }. */
export interface Wrapped<T> {
  data: T
}

/** The filters the rows endpoint accepts. Empty actions = all actions. */
export interface RowFilters {
  actions: Action[]
  reason: Reason | null
}
