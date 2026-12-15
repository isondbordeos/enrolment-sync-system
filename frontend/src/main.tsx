// Entry point of the web app. index.html loads this file with
// <script type="module" src="/src/main.tsx">, and it mounts React into the page.

import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
// Importing a CSS file makes Vite add it to the page.
import './index.css'
import App from './App.tsx'

// Find the empty <div id="root"></div> in index.html that React renders into.
const root = document.getElementById('root')

// getElementById returns null if the element doesn't exist. TypeScript's
// strict mode makes us handle that case. Failing loudly here gives a clear
// error instead of a confusing one later.
if (root === null) {
  throw new Error('Missing #root element in index.html')
}

// createRoot(...).render(...) tells React to manage everything inside #root.
// StrictMode is a development-only helper: it runs some code twice on
// purpose to surface bugs such as effects that don't clean up after
// themselves. It has no effect in a production build.
createRoot(root).render(
  <StrictMode>
    <App />
  </StrictMode>,
)
