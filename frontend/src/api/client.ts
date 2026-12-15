/**
 * Thin wrapper around fetch() for the Enrolment Sync API.
 *
 * Every request to the backend goes through this file, so the base URL,
 * headers and error handling live in one place. Components never call
 * fetch() directly; they call the typed functions at the bottom.
 */

import type { DeletionsPage, ImportSummary, RowFilters, RowsPage, Wrapped } from './types.ts'

// Base URL of the backend, from the VITE_API_URL environment variable (set in
// docker-compose.yml). Vite replaces import.meta.env.* at build time.
//   ?? 'http://localhost:8000'   default when the variable isn't set
//   .replace(/\/+$/, '')        strip trailing slashes, so `${API_URL}/api/x`
//                               never produces "//api/x"
const API_URL = (import.meta.env.VITE_API_URL ?? 'http://localhost:8000').replace(/\/+$/, '')

/**
 * Error thrown for any failed API call.
 *
 * It extends the built-in Error with the HTTP status code, so callers can
 * tell "server said 422" apart from "network down" (status 0), and the UI
 * can show a different message for each.
 */
export class ApiError extends Error {
  /** HTTP status code, or 0 if the server couldn't be reached at all. */
  readonly status: number

  constructor(status: number, message: string) {
    super(message) // Error's constructor stores the message.
    this.name = 'ApiError' // Shown in stack traces and the console.
    this.status = status
  }
}

/**
 * Send a request and return the parsed JSON body.
 *
 * <T> is a "type parameter": the caller says what shape it expects back,
 * e.g. getJson<PingResponse>('/api/ping'), and TypeScript checks the code
 * that uses the result against that type.
 *
 * @param path  Path after the base URL, e.g. '/api/ping'.
 * @param init  Optional fetch options (method, body, extra headers...).
 * @throws ApiError when the server is unreachable or answers with an error status.
 */
export async function getJson<T>(path: string, init?: RequestInit): Promise<T> {
  let response: Response
  try {
    response = await fetch(`${API_URL}${path}`, {
      ...init, // Copy the caller's options...
      // ...but always ask for JSON. The caller's headers are spread last, so
      // they can override Accept if they need to. "?." gives undefined
      // (spreading nothing) when init is missing.
      headers: { Accept: 'application/json', ...init?.headers },
    })
  } catch {
    // fetch() only rejects when there's no HTTP response at all (server down,
    // DNS failure, CORS blocked). Error statuses like 404 or 500 don't reject.
    throw new ApiError(0, 'The API is not reachable.')
  }

  // Parse the body as JSON. If it isn't JSON (e.g. an HTML error page), use
  // null instead of crashing. "unknown" forces us to check the value's type
  // before using it.
  const body: unknown = await response.json().catch(() => null)

  // response.ok is true for status codes 200-299.
  if (!response.ok) {
    throw new ApiError(response.status, errorMessage(body) ?? `Request failed (${response.status}).`)
  }

  // The caller states the expected shape; the API is ours, so we trust it here.
  return body as T
}

/**
 * Pull a readable message out of an error response body.
 *
 * Laravel's JSON error responses look like { "message": "..." }. This checks
 * the shape step by step, because the body could be anything (null, an
 * array, a string...). After each check TypeScript knows more about the type
 * ("type narrowing"), so `body.message` is allowed at the end.
 *
 * @returns The message, or null if the body has none.
 */
function errorMessage(body: unknown): string | null {
  if (typeof body === 'object' && body !== null && 'message' in body && typeof body.message === 'string') {
    return body.message
  }
  return null
}

/** Shape of the JSON returned by GET /api/ping. */
export interface PingResponse {
  message: string
}

/** Check that the backend is up. Resolves with its greeting message. */
export function ping(): Promise<PingResponse> {
  return getJson<PingResponse>('/api/ping')
}

// --- Imports -------------------------------------------------------------------

/**
 * Upload a CSV file. The backend stores and previews it, and answers with
 * the preview totals.
 *
 * FormData builds a "multipart/form-data" body, the same as an HTML form
 * with a file input. We must NOT set Content-Type ourselves: the browser
 * adds it, including the "boundary" string that separates the parts.
 */
export async function uploadImport(file: File): Promise<ImportSummary> {
  const form = new FormData()
  form.append('file', file)

  const response = await getJson<Wrapped<ImportSummary>>('/api/imports', { method: 'POST', body: form })
  return response.data
}

/** The most recent imports, newest first. */
export async function listImports(): Promise<ImportSummary[]> {
  return (await getJson<Wrapped<ImportSummary[]>>('/api/imports')).data
}

/** One import by id. */
export async function getImport(id: string): Promise<ImportSummary> {
  return (await getJson<Wrapped<ImportSummary>>(`/api/imports/${encodeURIComponent(id)}`)).data
}

/** Apply a previewed import. Resolves with the updated import, including its result. */
export async function applyImport(id: string): Promise<ImportSummary> {
  return (await getJson<Wrapped<ImportSummary>>(`/api/imports/${encodeURIComponent(id)}/apply`, { method: 'POST' })).data
}

/** One page of an import's rows, filtered. */
export function getRows(id: string, filters: RowFilters, page: number, perPage: number): Promise<RowsPage> {
  return getJson<RowsPage>(`/api/imports/${encodeURIComponent(id)}/rows?${rowsQuery(filters, page, perPage)}`)
}

/** One page of the stored enrolments the file leaves out. */
export function getDeletions(id: string, page: number, perPage: number): Promise<DeletionsPage> {
  return getJson<DeletionsPage>(`/api/imports/${encodeURIComponent(id)}/deletions?page=${page}&per_page=${perPage}`)
}

/**
 * The query string for the rows endpoint, e.g.
 * "action=skip%2Cconflict&reason=invalid_email&page=2&per_page=50".
 * Exported so it can be unit-tested.
 *
 * URLSearchParams takes care of escaping each value (the comma becomes %2C).
 * Empty filters are left out entirely, which the API reads as "all".
 */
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

/**
 * The download URL of an import's rejects.csv. A plain link (not fetch) is
 * used for downloads: the browser then streams the file to disk and shows its
 * normal download UI.
 */
export function rejectsUrl(id: string): string {
  return `${API_URL}/api/imports/${encodeURIComponent(id)}/rejects.csv`
}
