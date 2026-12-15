// The root React component: the page header, and which screen to show.
//
// The current screen lives in the URL hash (see lib/route.ts):
//   #/              upload + recent imports
//   #/imports/<id>  one import's preview or result
// Navigating means changing location.hash; the "hashchange" listener below
// then updates `route`, and React re-renders with the new screen.

import { useEffect, useState } from 'react'
// The ".ts" extension is allowed (and required) by our tsconfig's
// "allowImportingTsExtensions" setting, so imports name the real file.
import { ping } from './api/client.ts'
import type { RowFilters } from './api/types.ts'
import { ImportView } from './components/ImportView.tsx'
import { RecentImports } from './components/RecentImports.tsx'
import { UploadForm } from './components/UploadForm.tsx'
import { useApi } from './hooks/useApi.ts'
import { buildHash, parseHash, type Route } from './lib/route.ts'

/** Go to a screen by changing the URL hash (this also adds a Back-button entry). */
function navigate(route: Route) {
  window.location.hash = buildHash(route)
}

/**
 * A React component is a function that returns what to render (JSX, the
 * HTML-like syntax below). React calls it again whenever its state changes.
 */
export default function App() {
  // useState creates a value React remembers between renders. The function
  // form `() => ...` computes the starting value only once.
  const [route, setRoute] = useState<Route>(() => parseHash(window.location.hash))

  // Follow the URL: whenever the hash changes (our navigate(), the Back
  // button, an edited address bar), parse it again.
  useEffect(() => {
    const onHashChange = () => setRoute(parseHash(window.location.hash))
    window.addEventListener('hashchange', onHashChange)
    // The cleanup function removes the listener if App is ever unmounted.
    return () => window.removeEventListener('hashchange', onHashChange)
  }, [])

  return (
    <>
      <header className="site-header">
        {/* href="#/" goes back to the home screen. */}
        <a href="#/" className="brand">
          Enrolment Sync
        </a>
        <BackendStatus />
      </header>

      <main>
        {route.name === 'home' ? (
          <>
            <UploadForm
              onUploaded={(summary) =>
                navigate({ name: 'import', id: summary.id, filters: { actions: [], reason: null }, page: 1 })
              }
            />
            <RecentImports
              onOpen={(id) => navigate({ name: 'import', id, filters: { actions: [], reason: null }, page: 1 })}
            />
          </>
        ) : (
          <ImportView
            // A different import -> a brand-new ImportView with fresh state.
            key={route.id}
            id={route.id}
            filters={route.filters}
            page={route.page}
            onNavigate={(filters: RowFilters, page: number) => navigate({ ...route, filters, page })}
            onBack={() => navigate({ name: 'home' })}
          />
        )}
      </main>
    </>
  )
}

/**
 * A dot in the header: green when the backend answers, red with the error
 * when it doesn't. Makes "is the API down?" obvious at a glance.
 */
function BackendStatus() {
  const { state } = useApi(ping, [])

  if (state.status === 'loading') return <span className="api-status muted">Connecting…</span>
  if (state.status === 'error') return <span className="api-status down">● {state.error}</span>
  return <span className="api-status up">● API connected</span>
}
