// A ".d.ts" file contains only type declarations, no runnable code. It
// teaches TypeScript about values that exist at runtime but that it can't
// see in our source.

// Pull in Vite's built-in types (import.meta.env, importing CSS/images, ...).
/// <reference types="vite/client" />

// Declare our own environment variables, so that import.meta.env.VITE_API_URL
// is type-checked: a typo like VITE_API_ULR becomes a compile error.
// TypeScript merges this with Vite's own ImportMetaEnv declaration.
interface ImportMetaEnv {
  /** Base URL of the backend, e.g. http://localhost:8000 (no trailing slash). */
  // "?" = may be missing (when the variable isn't set). "readonly" = can't be assigned to.
  readonly VITE_API_URL?: string
}

interface ImportMeta {
  readonly env: ImportMetaEnv
}
