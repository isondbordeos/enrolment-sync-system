/**
 * A tiny router that keeps the current screen in the URL's "hash"
 * (the part after #).
 *
 *   #/                                  home: upload + recent imports
 *   #/imports/<id>                      one import's preview/result
 *   #/imports/<id>?action=skip,conflict&reason=bad_date&page=2
 *                                       ...with filters and a page
 *
 * Why put it in the URL? Reloading the page, the Back button and sharing a
 * link all keep you on the same import with the same filters.
 *
 * Why the hash and not a normal path like /imports/<id>? Changing the hash
 * never asks the server for a new page, so no server configuration is
 * needed, and no router library either. These two pure functions (no
 * side effects, easy to unit-test) do the translating; App.tsx listens for
 * the browser's "hashchange" event.
 */

import { ACTIONS, REASONS, type Action, type Reason, type RowFilters } from '../api/types.ts'

/** Which screen to show. A "discriminated union": the `name` field says which shape it is. */
export type Route =
  | { name: 'home' }
  | { name: 'import'; id: string; filters: RowFilters; page: number }

/** Matches "/imports/<id>"; the id is captured by the ( ) group. */
const IMPORT_PATH = /^\/imports\/([0-9a-fA-F-]{36})$/

/**
 * Turn a hash like "#/imports/abc?page=2" into a Route.
 * Anything unrecognised (or junk in the filters) falls back to something
 * sensible instead of crashing: an unknown path shows the home screen, an
 * unknown action is ignored, a bad page number becomes 1.
 */
export function parseHash(hash: string): Route {
  // Drop the leading "#", then split "path?query" into its two halves.
  const withoutHash = hash.startsWith('#') ? hash.slice(1) : hash
  const [path = '', query = ''] = withoutHash.split('?', 2)

  const match = IMPORT_PATH.exec(path)
  const id = match?.[1]
  if (id === undefined) {
    return { name: 'home' }
  }

  const params = new URLSearchParams(query)

  // Keep only real actions. The type guard "a is Action" tells TypeScript
  // that the filtered array contains Actions, not just strings.
  const actions = (params.get('action') ?? '')
    .split(',')
    .filter((a): a is Action => (ACTIONS as readonly string[]).includes(a))

  const reasonParam = params.get('reason')
  const reason = (REASONS as readonly string[]).includes(reasonParam ?? '') ? (reasonParam as Reason) : null

  const page = Number.parseInt(params.get('page') ?? '1', 10)

  return {
    name: 'import',
    id,
    filters: { actions, reason },
    page: Number.isInteger(page) && page > 0 ? page : 1,
  }
}

/**
 * The opposite of parseHash: build the hash for a Route.
 * Default values (no filters, page 1) are left out to keep URLs short.
 */
export function buildHash(route: Route): string {
  if (route.name === 'home') {
    return '#/'
  }

  const params = new URLSearchParams()
  if (route.filters.actions.length > 0) {
    params.set('action', route.filters.actions.join(','))
  }
  if (route.filters.reason !== null) {
    params.set('reason', route.filters.reason)
  }
  if (route.page > 1) {
    params.set('page', String(route.page))
  }

  // URLSearchParams escapes commas as %2C; put them back for readable URLs
  // (a comma is allowed in a URL fragment).
  const query = params.toString().replaceAll('%2C', ',')
  return `#/imports/${route.id}${query === '' ? '' : `?${query}`}`
}
