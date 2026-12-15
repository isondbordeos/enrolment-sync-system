/**
 * Words shown to people for the API's codes.
 *
 * The API speaks in codes ("stale_source"); the screen should speak in
 * plain English. Keeping every label in one file keeps the wording
 * consistent, and Record<Action, string> makes the compiler insist that
 * every action (and every reason) has a label: add a new code to types.ts
 * and forget it here, and the build fails.
 */

import type { Action, Reason } from '../api/types.ts'

/** Short names for the five actions, used on buttons and badges. */
export const ACTION_LABELS: Record<Action, string> = {
  create: 'Create',
  update: 'Update',
  unchanged: 'Unchanged',
  skip: 'Skip',
  conflict: 'Conflict',
}

/** What each action means, for tooltips. */
export const ACTION_HINTS: Record<Action, string> = {
  create: 'New enrolment (and the person, if new) will be added.',
  update: 'An existing enrolment or name will change.',
  unchanged: 'Already stored exactly like this; nothing to do.',
  skip: 'Row is ignored: it is invalid, a duplicate, or older than stored data.',
  conflict: 'Rows disagree about this person and course; none of them is applied.',
}

/** Plain-English descriptions of the reason codes. */
export const REASON_LABELS: Record<Reason, string> = {
  ok: 'OK',
  invalid_email: 'Invalid email',
  missing_field: 'Missing or invalid field',
  bad_date: 'Bad date',
  ends_before_start: 'Ends before it starts',
  role_conflict_in_file: 'Different roles in file',
  stale_source: 'Older than stored data',
  duplicate_in_file: 'Duplicate in file',
}

/**
 * Format a number with thousands separators: 200000 -> "200,000".
 * Intl.NumberFormat is the browser's built-in number formatter; creating it
 * once and reusing it is cheaper than calling toLocaleString each time.
 */
const numberFormat = new Intl.NumberFormat('en-NZ')

export function formatCount(n: number): string {
  return numberFormat.format(n)
}

/**
 * "1 row" / "2 rows": pick the singular or plural form of a word.
 */
export function plural(n: number, word: string): string {
  return `${formatCount(n)} ${word}${n === 1 ? '' : 's'}`
}

/**
 * Format an ISO timestamp from the API as local date and time,
 * e.g. "15/12/2026, 10:10 pm" for someone in New Zealand.
 * undefined as the locale means "the browser's own language settings".
 */
export function formatDateTime(iso: string): string {
  return new Date(iso).toLocaleString(undefined, { dateStyle: 'short', timeStyle: 'short' })
}
