import { useState, type DragEvent, type FormEvent } from 'react'
import { uploadImport } from '../api/client.ts'
import type { ImportSummary } from '../api/types.ts'

interface Props {
  onUploaded: (summary: ImportSummary) => void
}

export function UploadForm({ onUploaded }: Props) {
  const [file, setFile] = useState<File | null>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [dragging, setDragging] = useState(false)

  function choose(chosen: File | null) {
    setFile(chosen)
    setError(null)
  }

  async function submit(event: FormEvent) {
    event.preventDefault()
    if (file === null) return

    setBusy(true)
    setError(null)
    try {
      onUploaded(await uploadImport(file))
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Upload failed.')
    } finally {
      setBusy(false)
    }
  }

  function drop(event: DragEvent) {
    event.preventDefault()
    setDragging(false)
    choose(event.dataTransfer.files[0] ?? null)
  }

  return (
    <form className="card" onSubmit={submit}>
      <h2>Upload an enrolment file</h2>
      <p className="muted">
        A CSV export from the student information system. You'll see exactly what will change before anything is
        written.
      </p>

      <label
        className={`dropzone${dragging ? ' dragging' : ''}`}
        onDragOver={(e) => {
          e.preventDefault()
          setDragging(true)
        }}
        onDragLeave={() => setDragging(false)}
        onDrop={drop}
      >
        <input
          type="file"
          accept=".csv,text/csv"
          className="visually-hidden"
          onChange={(e) => choose(e.target.files?.[0] ?? null)}
        />
        {file === null ? (
          <span>
            <strong>Choose a CSV file</strong> or drop it here
          </span>
        ) : (
          <span>
            <strong>{file.name}</strong> ({(file.size / 1024).toFixed(1)} KB)
          </span>
        )}
      </label>

      {error !== null && (
        <p className="error" role="alert">
          {error}
        </p>
      )}

      <button type="submit" className="primary" disabled={file === null || busy}>
        {busy ? 'Checking file…' : 'Preview import'}
      </button>
    </form>
  )
}
