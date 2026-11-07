/**
 * UI kit handed to add-ons on `window.digispotAi.ui.kit`: the app's own primitives, so an
 * add-on looks native and ships no second copy of them. Names are the components' own;
 * nothing is renamed. Documented in AGENTS.md › Add-on API.
 */
export * from '../components/ui/access-badge';
export * from '../components/ui/app-notice';
export * from '../components/ui/app-select';
export * from '../components/ui/badge';
export * from '../components/ui/button';
export * from '../components/ui/card';
export * from '../components/ui/collapsible-section';
export * from '../components/ui/dialog';
export * from '../components/ui/empty-state';
export * from '../components/ui/info-tooltip';
export * from '../components/ui/input';
export * from '../components/ui/label';
export * from '../components/ui/metric-card';
export * from '../components/ui/page-header';
export * from '../components/ui/premium-mark';
export * from '../components/ui/ScoreGauge';
export * from '../components/ui/search-input';
export * from '../components/ui/search-select';
export * from '../components/ui/select';
export * from '../components/ui/skeleton';
export * from '../components/ui/switch';
export * from '../components/ui/tabs';
export * from '../components/ui/textarea';
export * from '../components/ui/toggle-switch';
export * from '../components/ui/tooltip';
export { default as ErrorBoundary } from '../components/ErrorBoundary';
export { default as SectionShell } from '../components/SectionShell';
export { default as RequireAccess } from '../components/RequireAccess';
export { SearchAiSteps } from '../components/keywords/SearchAiSteps';
export { LocalisePanel } from '../components/keywords/LocalisePanel';
