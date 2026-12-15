/**
 * useApi: load data from the API inside a component, and keep track of
 * whether it is loading, loaded or failed.
 *
 *   const rows = useApi(() => getRows(id, filters, page, 100), [id, filters, page])
 *   if (rows.status === 'loading') ...
 *
 * A "hook" is a function whose name starts with "use" and which calls
 * React's built-in hooks (useState, useEffect...). It lets several
 * components share the same stateful logic.
 */

import { useCallback, useEffect, useState, type DependencyList } from 'react'
import { ApiError } from '../api/client.ts'

/** The three states a request can be in. `data` exists only once loaded. */
export type ApiState<T> =
  | { status: 'loading' }
  | { status: 'error'; error: string; httpStatus: number }
  | { status: 'ok'; data: T }

/**
 * @param load  Starts the request. Called again whenever a value in `deps` changes.
 * @param deps  The values `load` depends on (like useEffect's dependency list).
 * @returns The current state, plus `reload()` to fetch again on demand and
 *          `replace()` to swap in fresh data we already have (e.g. the
 *          import returned by "apply").
 */
export function useApi<T>(load: () => Promise<T>, deps: DependencyList) {
  // Bumping this number makes a new request: that's how reload() works.
  const [attempt, setAttempt] = useState(0)

  // A text "key" naming the request we want right now, e.g. '["abc",2]#0'.
  // (Our deps are simple values: strings, numbers, null.)
  const key = `${JSON.stringify(deps)}#${attempt}`

  // The latest answer, labelled with the key of the request it answers.
  const [result, setResult] = useState<{ key: string; state: ApiState<T> } | null>(null)

  useEffect(() => {
    // If deps change while a request is still running (the user clicks
    // another filter quickly), the old answer could arrive AFTER the new
    // one and overwrite it. This flag, flipped by the cleanup function
    // React runs before the next effect, makes us ignore stale answers.
    let current = true

    load().then(
      (data) => {
        if (current) setResult({ key, state: { status: 'ok', data } })
      },
      (error: unknown) => {
        if (!current) return
        setResult({
          key,
          state: {
            status: 'error',
            error: error instanceof Error ? error.message : 'Something went wrong.',
            httpStatus: error instanceof ApiError ? error.status : 0,
          },
        })
      },
    )

    return () => {
      current = false
    }
    // `load` is a new function on every render, so it can't be a
    // dependency; `key` (built from the caller's deps) says when to reload.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [key])

  // "Loading" isn't stored: it's worked out here. If the answer we hold is
  // for a different request (or there's none yet), we're still loading.
  // This avoids an extra render that setting "loading" in the effect costs.
  const state: ApiState<T> = result !== null && result.key === key ? result.state : { status: 'loading' }

  // useCallback keeps these functions the same object between renders, so
  // passing them to child components doesn't cause needless re-renders.
  const reload = useCallback(() => setAttempt((n) => n + 1), [])
  const replace = useCallback((data: T) => setResult({ key, state: { status: 'ok', data } }), [key])

  return { state, reload, replace }
}
