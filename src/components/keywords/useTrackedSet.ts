import { useEffect, useState } from 'react'
import { getTrackedKeywordNames } from '../../api/trackedKeywordsApi'

/**
 * Shared "which keywords are tracked" set: one request per screen load, however
 * many Track buttons render. Unavailable (module off, no read or write access,
 * request failed) hides every button rather than showing an error on a row; a
 * failed request is asked again on the next screen that uses the set.
 */
type TrackedStore = { status: 'loading' | 'ready' | 'unavailable'; set: Set<string> }

let store: TrackedStore = { status: 'loading', set: new Set() }
let pending: Promise<void> | null = null
const listeners = new Set<() => void>()

function emit(next: TrackedStore) {
  store = next
  listeners.forEach((fn) => fn())
}

function loadStore() {
  if (!pending) {
    pending = getTrackedKeywordNames()
      .then((res) => emit({ status: res.available && res.can_edit !== false ? 'ready' : 'unavailable', set: new Set(res.items.map((i) => i.keyword)) }))
      .catch(() => {
        pending = null
        emit({ status: 'unavailable', set: new Set() })
      })
  }
  return pending
}

/** Forget the cached set (after adds/removes on the Tracked view). */
export function refreshTrackedSet() {
  pending = null
  void loadStore()
}

export function useTrackedSet(): TrackedStore {
  const [, force] = useState(0)
  useEffect(() => {
    const fn = () => force((n) => n + 1)
    listeners.add(fn)
    void loadStore()
    return () => {
      listeners.delete(fn)
    }
  }, [])
  return store
}

/** Record a keyword as tracked without a reload. */
export function markTracked(key: string) {
  emit({ status: 'ready', set: new Set([...store.set, key]) })
}
