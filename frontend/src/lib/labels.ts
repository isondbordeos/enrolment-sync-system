import type { Action, Reason } from '../api/types.ts'

export const ACTION_LABELS: Record<Action, string> = {
  create: 'Create',
  update: 'Update',
  unchanged: 'Unchanged',
  skip: 'Skip',
  conflict: 'Conflict',
}

export const ACTION_HINTS: Record<Action, string> = {
  create: 'New enrolment (and the person, if new) will be added.',
  update: 'An existing enrolment or name will change.',
  unchanged: 'Already stored exactly like this; nothing to do.',
  skip: 'Row is ignored: it is invalid, a duplicate, or older than stored data.',
  conflict: 'Rows disagree about this person and course; none of them is applied.',
}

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

const numberFormat = new Intl.NumberFormat('en-NZ')

export function formatCount(n: number): string {
  return numberFormat.format(n)
}

export function plural(n: number, word: string): string {
  return `${formatCount(n)} ${word}${n === 1 ? '' : 's'}`
}

export function formatDateTime(iso: string): string {
  return new Date(iso).toLocaleString(undefined, { dateStyle: 'short', timeStyle: 'short' })
}
