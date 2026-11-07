import { useEffect, useState } from 'react';
import { loadAccess, subscribeAccess, type AccessRequirement, type AccessSummary } from '../api/accessApi';

export { invalidateAccess, loadAccess } from '../api/accessApi';

/**
 * Access state for gating UI. `available(req)` is a UX hint only (grey out, show Connect):
 * the cloud still validates the token and decides every credit spend.
 */
export function useAccess() {
  const [access, setAccess] = useState<AccessSummary | null>(null);

  useEffect(() => {
    let alive = true;
    const onChange = (a: AccessSummary) => alive && setAccess(a);
    const unsubscribe = subscribeAccess(onChange);
    loadAccess().then(onChange, () => undefined);
    return () => {
      alive = false;
      unsubscribe();
    };
  }, []);

  const available = (req: AccessRequirement | string) => req === '' || (req === 'pro' ? !!access?.pro : !!access?.account);

  return { access, loading: access === null, available };
}
