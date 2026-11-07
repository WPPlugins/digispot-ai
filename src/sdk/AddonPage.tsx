import ErrorBoundary from '../components/ErrorBoundary';
import RequireAccess from '../components/RequireAccess';
import type { AddonRoute } from './registry';

/** One add-on page: its own error boundary (a crash stays on that page) and its access level. */
export function AddonPage({ route }: { route: AddonRoute }) {
  const Page = route.component;
  const page = (
    <ErrorBoundary resetKey={route.path}>
      <Page />
    </ErrorBoundary>
  );
  return route.need ? <RequireAccess level={route.need}>{page}</RequireAccess> : page;
}

export default AddonPage;
