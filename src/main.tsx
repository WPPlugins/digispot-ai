import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { HashRouter as Router } from 'react-router-dom';
import App from './App.tsx';
import { AppProvider } from './context/AppContext';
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
    };
  }
}

createRoot(document.getElementById('digispot-ai-app')!).render(
  <StrictMode>
    <AppProvider>
      <Router>
        <App />
      </Router>
    </AppProvider>
  </StrictMode>
);
