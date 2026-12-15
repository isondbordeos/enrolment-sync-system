// Configuration for Vite, the dev server and build tool for the web UI.
// Docs: https://vite.dev/config/

import { defineConfig } from 'vite'
// Adds React support: JSX compilation and fast refresh (edits appear in the
// browser without losing component state).
import react from '@vitejs/plugin-react'

// defineConfig only gives the object type-checking and editor autocompletion.
export default defineConfig({
  plugins: [react()],
  server: {
    // Listen on all network interfaces, not just localhost, so the dev server
    // is reachable from outside the Docker container.
    host: '0.0.0.0',
    port: 5173,
    // File-change events from your machine don't reliably reach a container
    // through a bind mount (especially on WSL/Windows), so check files for
    // changes on a timer instead.
    watch: { usePolling: true },
  },
})
