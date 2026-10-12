import { useCallback, useEffect, useRef, useState } from 'react'
import { getMigrationSources, type MigrationSource } from '../api/migrationApi'
import { __ } from '@wordpress/i18n';

interface Options {
  /** Skip the request (the caller already has the list, e.g. from /onboarding). */
  skip?: boolean
}

/**
 * Other SEO plugins with data we can import, plus the plugin (if any) that
 * currently prints the SEO tags. One GET /migration/sources.
 */
export function useMigrationSources({ skip = false }: Options = {}) {
  const [sources, setSources] = useState<MigrationSource[]>([])
  const [headOwner, setHeadOwner] = useState<string | null>(null)
  const [headOwnerSource, setHeadOwnerSource] = useState<string | null>(null)
  const [loading, setLoading] = useState(!skip)
  const [error, setError] = useState<string | null>(null)
  const alive = useRef(true)

  const refresh = useCallback(async (fresh = false) => {
    setLoading(true)
    setError(null)
    try {
      const data = await getMigrationSources(fresh)
      if (!alive.current) return
      setSources(data.sources)
      setHeadOwner(data.head_owner)
      setHeadOwnerSource(data.head_owner_source)
    } catch (e) {
      if (!alive.current) return
      setError(e instanceof Error ? e.message : __('Couldn\'t check for other SEO plugins.', 'digispot-ai'))
    } finally {
      if (alive.current) setLoading(false)
    }
  }, [])

  useEffect(() => {
    alive.current = true
    if (!skip) void refresh()
    return () => {
      alive.current = false
    }
  }, [refresh, skip])

  /** Replace one row (after a run or a deactivate) without refetching. */
  const updateSource = useCallback((row: MigrationSource) => {
    setSources((prev) => prev.map((s) => (s.id === row.id ? row : s)))
  }, [])

  return { sources, setSources, headOwner, headOwnerSource, loading, error, refresh, updateSource }
}
