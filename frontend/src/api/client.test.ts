import { describe, expect, it } from 'vitest'
import { rowsQuery } from './client.ts'

describe('rowsQuery', () => {
  it('sends only the page when there are no filters', () => {
    expect(rowsQuery({ actions: [], reason: null }, 1, 100)).toBe('page=1&per_page=100')
  })

  it('joins several actions with commas and adds the reason', () => {
    expect(rowsQuery({ actions: ['skip', 'conflict'], reason: 'invalid_email' }, 2, 50)).toBe(
      'action=skip%2Cconflict&reason=invalid_email&page=2&per_page=50',
    )
  })
})
