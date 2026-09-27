import React, { createContext, useContext, useState, useEffect, ReactNode } from 'react';
import { fetchSiteScore } from '../api/fetchSiteScore';
import { fetchPages } from '../api/fetchPages';
import { toUserApiMessage } from '../api/apiErrors';
import { getAPIBase, getNonce } from '../api/apiConfig';
import { Page, SiteScore } from '../types';

interface AppContextProps {
  siteScore: SiteScore | null;
  pages: Page[];
  loading: boolean;
  error: string | null;
  refreshData: () => Promise<void>;
  apiKey: string;
  setApiKey: (key: string) => void;
}

const AppContext = createContext<AppContextProps | undefined>(undefined);

interface AppProviderProps {
  children: ReactNode;
}

export const AppProvider: React.FC<AppProviderProps> = ({ children }) => {
  const [siteScore, setSiteScore] = useState<SiteScore | null>(null);
  const [pages, setPages] = useState<Page[]>([]);
  const [loading, setLoading] = useState<boolean>(true);
  const [error, setError] = useState<string | null>(null);
  const [apiKey, setApiKey] = useState<string>('');

  const refreshData = async () => {
    setLoading(true);
    setError(null);

    try {
      // Check if API key exists first, but bypass check if in dev mode
      // We no longer block on this because the user might have configured a BYOK provider (e.g. Gemini).
      // if (!apiKey && !(import.meta.env.DEV || forceDevMode)) {
      //   throw new Error('API key is missing or invalid. Please enter your Digispot AI API key in Settings. Version 1.0.0');
      // }

      console.log('Refreshing data...');

      // Fetch site score
      const scoreData = await fetchSiteScore();
      setSiteScore(scoreData);
      console.log('Site score data fetched successfully');

      // Fetch pages with scores
      const pagesData = await fetchPages();
      setPages(pagesData);
      console.log(`${pagesData.length} pages fetched successfully`);

      // Clear any previous errors since we succeeded
      setError(null);
    } catch (err) {
      console.error('Error refreshing data:', err);
      setError(toUserApiMessage(err, 'pages'));
    } finally {
      setLoading(false);
    }
  };

  // Initial data fetch
  useEffect(() => {
    // Log whether we're in development mode
    console.log('Development mode check:', import.meta.env.DEV);

    // Check if we have an API key first
    const fetchApiKey = async () => {
      try {
        // First check localStorage
        const cachedKey = localStorage.getItem('digispot_api_key');
        if (cachedKey) {
          console.log('Using API key from localStorage');
          setApiKey(cachedKey);
          refreshData();
          return;
        }

        console.log('Fetching API key from WordPress settings');
        // Force dev-mode (mock API key) for local testing only. MUST stay
        // false in committed code — when true it injects a fake key in prod.
        const forceDevMode = false;
        if (import.meta.env.DEV || forceDevMode) {
          console.log('Development mode detected or forced, using mock API key');
          const mockKey = 'mock-api-key-for-development';
          setApiKey(mockKey);
          localStorage.setItem('digispot_api_key', mockKey);
          refreshData();
          return;
        }

        const response = await fetch(`${getAPIBase()}/settings`, {
          headers: {
            'X-WP-Nonce': getNonce(),
          }
        });

        if (response.ok) {
          const data = await response.json();
          const apiKeyValue = data.api_key || '';
          setApiKey(apiKeyValue);

          // Cache the API key
          if (apiKeyValue) {
            localStorage.setItem('digispot_api_key', apiKeyValue);
          }
          refreshData();
        } else {
          console.error('Failed to load settings, status:', response.status);
          setLoading(false);
          setError('Failed to load settings. Please check your connection and try again.');
        }
      } catch (err) {
        console.error('Error fetching API key:', err);
        setLoading(false);
        setError('Failed to load settings. Please check your connection and try again.');
      }
    };

    fetchApiKey();
  }, []);

  const value = {
    siteScore,
    pages,
    loading,
    error,
    refreshData,
    apiKey,
    setApiKey
  };

  return <AppContext.Provider value={value}>{children}</AppContext.Provider>;
};

export const useApp = (): AppContextProps => {
  const context = useContext(AppContext);
  if (context === undefined) {
    throw new Error('useApp must be used within an AppProvider');
  }
  return context;
};