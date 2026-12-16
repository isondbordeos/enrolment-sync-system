import type { DeletionsPage, ImportSummary, RowFilters, RowsPage, Wrapped } from './types.ts'

const API_URL = (import.meta.env.VITE_API_URL ?? 'http://localhost:8000').replace(/\/+$/, '')

export class ApiError extends Error {
  readonly status: number

  constructor(status: number, message: string) {
    super(message)
    this.name = 'ApiError'
    this.status = status
  }
}

export async function getJson<T>(path: string, init?: RequestInit): Promise<T> {
  let response: Response
  try {
    response = await fetch(`${API_URL}${path}`, {
      ...init,
      headers: { Accept: 'application/json', ...init?.headers },
    })
  } catch {
    throw new ApiError(0, 'The API is not reachable.')
  }

  const body: unknown = await response.json().catch(() => null)

  if (!response.ok) {
    throw new ApiError(response.status, errorMessage(body) ?? `Request failed (${response.status}).`)
  }

  return body as T
}

function errorMessage(body: unknown): string | null {
  if (typeof body === 'object' && body !== null && 'message' in body && typeof body.message === 'string') {
    return body.message
  }
  return null
}

export interface PingResponse {
  message: string
}

export function ping(): Promise<PingResponse> {
  return getJson<PingResponse>('/api/ping')
}

export async function uploadImport(file: File): Promise<ImportSummary> {
  const form = new FormData()
  form.append('file', file)

  const response = await getJson<Wrapped<ImportSummary>>('/api/imports', { method: 'POST', body: form })
  return response.data
}

export async function listImports(): Promise<ImportSummary[]> {
  return (await getJson<Wrapped<ImportSummary[]>>('/api/imports')).data
}

export async function getImport(id: string): Promise<ImportSummary> {
  return (await getJson<Wrapped<ImportSummary>>(`/api/imports/${encodeURIComponent(id)}`)).data
}

export async function applyImport(id: string): Promise<ImportSummary> {
  return (await getJson<Wrapped<ImportSummary>>(`/api/imports/${encodeURIComponent(id)}/apply`, { method: 'POST' })).data
}

export function getRows(id: string, filters: RowFilters, page: number, perPage: number): Promise<RowsPage> {
  return getJson<RowsPage>(`/api/imports/${encodeURIComponent(id)}/rows?${rowsQuery(filters, page, perPage)}`)
}

export function getDeletions(id: string, page: number, perPage: number): Promise<DeletionsPage> {
  return getJson<DeletionsPage>(`/api/imports/${encodeURIComponent(id)}/deletions?page=${page}&per_page=${perPage}`)
}

export function rowsQuery(filters: RowFilters, page: number, perPage: number): string {
  const params = new URLSearchParams()
  if (filters.actions.length > 0) {
    params.set('action', filters.actions.join(','))
  }
  if (filters.reason !== null) {
    params.set('reason', filters.reason)
  }
  params.set('page', String(page))
  params.set('per_page', String(perPage))
  return params.toString()
}

export function rejectsUrl(id: string): string {
  return `${API_URL}/api/imports/${encodeURIComponent(id)}/rejects.csv`
}
