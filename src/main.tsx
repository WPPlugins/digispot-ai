import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { HashRouter as Router } from 'react-router-dom';
import App from './App.tsx';
import { AppProvider } from './context/AppContext';
import { PeriodProvider } from './context/PeriodContext';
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
    };
  }
}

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
