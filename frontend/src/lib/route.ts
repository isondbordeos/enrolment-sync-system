import { ACTIONS, REASONS, type Action, type Reason, type RowFilters } from '../api/types.ts'

export type Route =
  | { name: 'home' }
  | { name: 'import'; id: string; filters: RowFilters; page: number }

const IMPORT_PATH = /^\/imports\/([0-9a-fA-F-]{36})$/

export function parseHash(hash: string): Route {
  const withoutHash = hash.startsWith('#') ? hash.slice(1) : hash
  const [path = '', query = ''] = withoutHash.split('?', 2)

  const match = IMPORT_PATH.exec(path)
  const id = match?.[1]
  if (id === undefined) {
    return { name: 'home' }
  }

  const params = new URLSearchParams(query)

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

  const query = params.toString().replaceAll('%2C', ',')
  return `#/imports/${route.id}${query === '' ? '' : `?${query}`}`
}
