// The root React component. For now it only checks the backend is reachable.
// The upload / preview / apply screens will be built from here in step 7.

import { useEffect, useState } from 'react'
// The ".ts" extension is allowed (and required) by our tsconfig's
// "allowImportingTsExtensions" setting, so imports name the real file.
import { ApiError, ping } from './api/client.ts'

/**
 * A React component is a function that returns what to render (JSX, the
 * HTML-like syntax below). React calls it again whenever its state changes.
 */
export default function App() {
  // useState creates a value React remembers between renders.
  //   message:    the current value
  //   setMessage: function to change it, which makes React re-render
  // The argument is the initial value.
  const [message, setMessage] = useState('Connecting to the API…')

  // useEffect runs code after the component appears on screen. It's the
  // place for side effects such as network requests. The empty array [] at
  // the end means "run once, after the first render" (not on every render).
  useEffect(() => {
    ping()
      // On success, show the server's message.
      .then((response) => setMessage(response.message))
      // On failure, show our ApiError message if it is one. Anything else
      // would be a bug, so show a generic message. In a catch handler the
      // error type is "unknown" because anything can be thrown in JavaScript.
      .catch((error: unknown) =>
        setMessage(error instanceof ApiError ? error.message : 'Unexpected error.'),
      )
  }, [])

  // JSX: looks like HTML but compiles to JavaScript. {message} inserts the
  // value of the variable, and React escapes it, so it can't inject HTML.
  return (
    <main>
      <h1>Enrolment Sync</h1>
      <p>{message}</p>
    </main>
  )
}
