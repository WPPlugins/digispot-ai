import { useState } from 'react'
import { Power } from 'lucide-react'
import { Button } from '../ui/button'
import { AppNotice } from '../ui/app-notice'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../ui/dialog'
import { deactivateSourcePlugin, type LeftBehindCount, type MigrationSource } from '../../api/migrationApi'
import { __, _x, _nx, sprintf } from '@wordpress/i18n';

/**
 * Copy for the confirm dialog's left-behind warning: redirect rules and
 * everything else (schema, primary categories…) read differently, since
 * only redirects stop *working* — the rest stops *applying*.
 */
function leftBehindMessage({ redirects, other }: LeftBehindCount, label: string): string | null {
  if (redirects > 0 && other > 0) {
    return sprintf(
      _x('%1$s and %2$s weren’t imported and will stop working once %3$s is off.', '%1$s: "N redirect rules", %2$s: "N other items", %3$s: plugin name', 'digispot-ai'),
      sprintf(_nx('%s redirect rule', '%s redirect rules', redirects, '%s: number of redirect rules', 'digispot-ai'), redirects.toLocaleString()),
      sprintf(_nx('%s other item', '%s other items', other, '%s: number of other items', 'digispot-ai'), other.toLocaleString()),
      label,
    )
  }
  if (redirects > 0) {
    return sprintf(_nx('%1$s redirect rule wasn’t imported and will stop working once %2$s is off.', '%1$s redirect rules weren’t imported and will stop working once %2$s is off.', redirects, '%1$s: number of redirect rules, %2$s: plugin name', 'digispot-ai'), redirects.toLocaleString(), label)
  }
  if (other > 0) {
    return sprintf(_nx('%1$s item — like schema blocks or primary categories — wasn’t imported and will stop applying once %2$s is off.', '%1$s items — like schema blocks or primary categories — weren’t imported and will stop applying once %2$s is off.', other, '%1$s: number of items, %2$s: plugin name', 'digispot-ai'), other.toLocaleString(), label)
  }
  return null
}

/**
 * "Switch off {plugin}" with a confirm step that says the plugin's data is
 * kept and it can be reactivated. Deactivates only; never deletes.
 */
export function SwitchOffButton({
  source,
  onDone,
  primary = false,
  leftBehind = { redirects: 0, other: 0 },
}: {
  source: MigrationSource
  onDone?: (row: MigrationSource | null) => void
  primary?: boolean
  /** Rules/fields the import couldn't bring over — these stop applying once the source is off. */
  leftBehind?: LeftBehindCount
}) {
  const [confirming, setConfirming] = useState(false)
  const [deactivating, setDeactivating] = useState(false)
  const [error, setError] = useState<string | null>(null)

  const deactivate = async () => {
    setDeactivating(true)
    setError(null)
    try {
      const row = await deactivateSourcePlugin(source.id)
      setConfirming(false)
      onDone?.(row)
    } catch (e) {
      setConfirming(false)
      setError(e instanceof Error ? e.message : sprintf(_x('Couldn\'t switch off %s.', '%s: label', 'digispot-ai'), source.label))
    } finally {
      setDeactivating(false)
    }
  }

  const message = leftBehindMessage(leftBehind, source.label)

  return (
    <>
      <Button size="sm" variant={primary ? 'default' : 'outline'} onClick={() => setConfirming(true)} className="shrink-0">
        <Power /> {sprintf(_x('Switch off %s', '%s: label', 'digispot-ai'), source.label)}
      </Button>
      {error && (
        <AppNotice
          variant="error"
          message={error}
          action={{ label: __('Open Plugins', 'digispot-ai'), onClick: () => window.location.assign('plugins.php') }}
          onDismiss={() => setError(null)}
          className="basis-full"
        />
      )}
      <Dialog open={confirming} onOpenChange={(o) => !deactivating && setConfirming(o)}>
        <DialogContent className="max-w-md bg-white">
          <DialogHeader>
            <DialogTitle className="text-base">{sprintf(_x('Switch off %s?', '%s: label', 'digispot-ai'), source.label)}</DialogTitle>
            <DialogDescription className="text-sm text-gray-600">
              {sprintf(_x('%s is deactivated, not deleted: its data stays in your database, untouched, and you can reactivate it anytime from the Plugins screen.', '%s: label', 'digispot-ai'), source.label)}
            </DialogDescription>
          </DialogHeader>
          {message && <AppNotice variant="warning" message={message} />}
          <DialogFooter className="gap-2">
            <Button variant="outline" size="sm" onClick={() => setConfirming(false)} disabled={deactivating}>
              {__('Cancel', 'digispot-ai')}
            </Button>
            <Button size="sm" onClick={deactivate} disabled={deactivating}>
              <Power /> {deactivating ? __('Switching off…', 'digispot-ai') : sprintf(_x('Switch off %s', '%s: label', 'digispot-ai'), source.label)}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </>
  )
}
