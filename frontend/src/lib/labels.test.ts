/** Unit tests for the display helpers. */

import { describe, expect, it } from 'vitest'
import { formatCount, plural } from './labels.ts'

describe('formatCount', () => {
  it('adds thousands separators', () => {
    expect(formatCount(200000)).toBe('200,000')
    expect(formatCount(0)).toBe('0')
  })
})

describe('plural', () => {
  it('uses the singular only for exactly one', () => {
    expect(plural(1, 'row')).toBe('1 row')
    expect(plural(0, 'row')).toBe('0 rows')
    expect(plural(1500, 'row')).toBe('1,500 rows')
  })
})
