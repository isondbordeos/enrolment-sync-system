import { ACTIONS, type Action, type ActionCounts as Counts } from '../api/types.ts'
import { ACTION_HINTS, ACTION_LABELS, formatCount } from '../lib/labels.ts'

interface Props {
  counts: Counts
  selected: Action[]
  onToggle: (action: Action) => void
}

export function ActionCounts({ counts, selected, onToggle }: Props) {
  return (
    <div className="counts">
      {ACTIONS.map((action) => (
        <button
          key={action}
          type="button"
          className={`count action-${action}${selected.includes(action) ? ' selected' : ''}`}
          aria-pressed={selected.includes(action)}
          title={ACTION_HINTS[action]}
          onClick={() => onToggle(action)}
        >
          <span className="count-number">{formatCount(counts[action])}</span>
          <span className="count-label">{ACTION_LABELS[action]}</span>
        </button>
      ))}
    </div>
  )
}
