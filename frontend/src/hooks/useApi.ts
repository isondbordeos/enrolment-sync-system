import { useCallback, useEffect, useState, type DependencyList } from 'react'
import { ApiError } from '../api/client.ts'

export type ApiState<T> =
  | { status: 'loading' }
  | { status: 'error'; error: string; httpStatus: number }
  | { status: 'ok'; data: T }

export function useApi<T>(load: () => Promise<T>, deps: DependencyList) {
  const [attempt, setAttempt] = useState(0)

  const key = `${JSON.stringify(deps)}#${attempt}`

  const [result, setResult] = useState<{ key: string; state: ApiState<T> } | null>(null)

  useEffect(() => {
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
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [key])

  const state: ApiState<T> = result !== null && result.key === key ? result.state : { status: 'loading' }

  const reload = useCallback(() => setAttempt((n) => n + 1), [])
  const replace = useCallback((data: T) => setResult({ key, state: { status: 'ok', data } }), [key])

  return { state, reload, replace }
}
