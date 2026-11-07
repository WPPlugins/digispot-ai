import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { HashRouter as Router } from 'react-router-dom';
import App from './App.tsx';
import { AppProvider } from './context/AppContext';
import { PeriodProvider } from './context/PeriodContext';
import { installAddonApi } from './sdk';
import { installTeasers } from './sdk/teasers';
import type { ProCatalogEntry } from './sdk/catalog';
import './index.css';

// Get the WordPress admin URL from localized data
declare global {
  interface Window {
    digispotAiData: {
      adminUrl: string;
      nonce: string;
      pluginUrl: string;
      root: string;
      restUrl?: string;
      woocommerce?: boolean;
      /** Elementor is active (Page Generator available). */
      elementor?: boolean;
      /** ai_agents module on (AI Agent section shown). */
      aiAgents?: boolean;
      /** auto_links module on (Technical SEO → Auto links tab shown). */
      autoLinks?: boolean;
      /** What this user can open (see src/lib/access.ts). */
      access?: { workspace: boolean; settings: boolean; admin: boolean };
      /** Show the one-time "what moved" notice (updated from a pre-1.0.3 menu, not yet dismissed). */
      menuNotice?: boolean;
      /** Plugin version and add-on API version (see src/sdk/). */
      version?: string;
      addonApi?: number;
      /** Registered add-ons: slug → version. */
      addons?: Record<string, string>;
      proUrl?: string;
      /** Account page where a signed-in owner downloads the Pro zip. */
      proDownloadUrl?: string;
      /** WordPress's Upload Plugin screen; '' when this user may not install plugins. */
      pluginUploadUrl?: string;
      /** The Pro zip is uploaded (active or not). */
      proInstalled?: boolean;
      proDormant?: boolean;
      /** Locked Pro teasers are on (option digispot_pro_teasers, default on). */
      proTeasers?: boolean;
      proCatalog?: ProCatalogEntry[];
    };
  }
}

installAddonApi();
installTeasers();

createRoot(document.getElementById('digispot-ai-app')!).render(
  <StrictMode>
    <AppProvider>
      <Router>
        <PeriodProvider>
          <App />
        </PeriodProvider>
      </Router>
    </AppProvider>
  </StrictMode>
);
