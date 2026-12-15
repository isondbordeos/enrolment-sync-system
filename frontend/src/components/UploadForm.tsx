/**
 * The upload box: pick (or drop) a CSV file and send it for preview.
 *
 * When the upload succeeds, onUploaded receives the new import, and the
 * App navigates to its preview.
 */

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
  // True while a file is dragged over the box, to highlight it.
  const [dragging, setDragging] = useState(false)

  /** Remember the chosen file and clear any error from a previous attempt. */
  function choose(chosen: File | null) {
    setFile(chosen)
    setError(null)
  }

  async function submit(event: FormEvent) {
    // A form's default behaviour is to reload the page; we send it ourselves.
    event.preventDefault()
    if (file === null) return

    setBusy(true)
    setError(null)
    try {
      onUploaded(await uploadImport(file))
    } catch (e) {
      // The backend's messages are written for people ("Missing required
      // column(s): ..."), so they are shown as they are.
      setError(e instanceof Error ? e.message : 'Upload failed.')
    } finally {
      // finally runs whether it worked or failed.
      setBusy(false)
    }
  }

  /** Accept a file dropped onto the box. */
  function drop(event: DragEvent) {
    event.preventDefault() // Stop the browser from opening the file itself.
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

      {/* The <label> wraps the hidden file input, so clicking anywhere on
          the box opens the file picker. The drag handlers make it a drop
          target too. */}
      <label
        className={`dropzone${dragging ? ' dragging' : ''}`}
        onDragOver={(e) => {
          e.preventDefault() // Required, or the browser won't allow a drop here.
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

      {/* role="alert" makes screen readers announce the error when it appears. */}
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
