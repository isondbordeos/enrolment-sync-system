/// <reference types="vite/client" />

interface ImportMetaEnv {
  /** Base URL of the backend, e.g. http://localhost:8000 (no trailing slash). */
  readonly VITE_API_URL?: string
}

interface ImportMeta {
  readonly env: ImportMetaEnv
}
