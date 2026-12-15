import { useEffect, useState } from 'react'
import { ApiError, ping } from './api/client.ts'

export default function App() {
  const [message, setMessage] = useState('Connecting to the API…')

  useEffect(() => {
    ping()
      .then((response) => setMessage(response.message))
      .catch((error: unknown) =>
        setMessage(error instanceof ApiError ? error.message : 'Unexpected error.'),
      )
  }, [])

  return (
    <main>
      <h1>Enrolment Sync</h1>
      <p>{message}</p>
    </main>
  )
}
