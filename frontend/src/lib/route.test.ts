/**
 * Unit tests for the hash router. Run with `npm test`.
 *
 * Vitest's describe() groups related tests, it() is one test, and
 * expect(x).toEqual(y) compares values deeply (field by field).
 */

import { describe, expect, it } from 'vitest'
import { buildHash, parseHash, type Route } from './route.ts'

const ID = '01a278f7-44d7-7272-b86b-6f7c2429ffeb'

describe('parseHash', () => {
  it('shows the home screen for an empty or unknown hash', () => {
    expect(parseHash('')).toEqual({ name: 'home' })
    expect(parseHash('#/')).toEqual({ name: 'home' })
    expect(parseHash('#/nowhere')).toEqual({ name: 'home' })
    expect(parseHash('#/imports/not-a-uuid')).toEqual({ name: 'home' })
  })

  it('reads an import id with no filters', () => {
    expect(parseHash(`#/imports/${ID}`)).toEqual({
      name: 'import',
      id: ID,
      filters: { actions: [], reason: null },
      page: 1,
    })
  })

  it('reads filters and page', () => {
    expect(parseHash(`#/imports/${ID}?action=skip,conflict&reason=bad_date&page=3`)).toEqual({
      name: 'import',
      id: ID,
      filters: { actions: ['skip', 'conflict'], reason: 'bad_date' },
      page: 3,
    })
  })

  it('ignores unknown filter values and bad page numbers', () => {
    const route = parseHash(`#/imports/${ID}?action=skip,delete&reason=nonsense&page=-2`)
    expect(route).toEqual({
      name: 'import',
      id: ID,
      filters: { actions: ['skip'], reason: null },
      page: 1,
    })
  })
})

describe('buildHash', () => {
  it('leaves defaults out of the URL', () => {
    expect(buildHash({ name: 'home' })).toBe('#/')
    expect(buildHash({ name: 'import', id: ID, filters: { actions: [], reason: null }, page: 1 })).toBe(`#/imports/${ID}`)
  })

  it('keeps commas readable', () => {
    const route: Route = { name: 'import', id: ID, filters: { actions: ['skip', 'conflict'], reason: 'stale_source' }, page: 2 }
    expect(buildHash(route)).toBe(`#/imports/${ID}?action=skip,conflict&reason=stale_source&page=2`)
  })

  // A "round trip": building a hash and parsing it back must give the same route.
  it.each<Route>([
    { name: 'home' },
    { name: 'import', id: ID, filters: { actions: [], reason: null }, page: 1 },
    { name: 'import', id: ID, filters: { actions: ['create', 'update'], reason: 'ok' }, page: 7 },
  ])('round-trips %j', (route) => {
    expect(parseHash(buildHash(route))).toEqual(route)
  })
})
