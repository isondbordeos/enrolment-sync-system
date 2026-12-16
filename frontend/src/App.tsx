import { useEffect, useState } from 'react'
import { ping } from './api/client.ts'
import type { RowFilters } from './api/types.ts'
import { ImportView } from './components/ImportView.tsx'
import { RecentImports } from './components/RecentImports.tsx'
import { UploadForm } from './components/UploadForm.tsx'
import { useApi } from './hooks/useApi.ts'
import { buildHash, parseHash, type Route } from './lib/route.ts'

function navigate(route: Route) {
  window.location.hash = buildHash(route)
}

export default function App() {
  const [route, setRoute] = useState<Route>(() => parseHash(window.location.hash))

  useEffect(() => {
    const onHashChange = () => setRoute(parseHash(window.location.hash))
    window.addEventListener('hashchange', onHashChange)
    return () => window.removeEventListener('hashchange', onHashChange)
  }, [])

  return (
    <>
      <header className="site-header">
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

function BackendStatus() {
  const { state } = useApi(ping, [])

  if (state.status === 'loading') return <span className="api-status muted">Connecting…</span>
  if (state.status === 'error') return <span className="api-status down">● {state.error}</span>
  return <span className="api-status up">● API connected</span>
}
