import { useEffect, useState } from 'react'

export default function App() {
  const [msg, setMsg] = useState('loading...')

  useEffect(() => {
    fetch(`${import.meta.env.VITE_API_URL}/api/ping`)
      .then(r => r.json())
      .then(d => setMsg(d.message))
      .catch(() => setMsg('API not reachable'))
  }, [])

  return <h1>{msg}</h1>
}