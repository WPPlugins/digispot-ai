import React, { createContext, useContext, useState, useEffect, ReactNode } from 'react';
import { fetchSiteScore } from '../api/fetchSiteScore';
import { SiteScore } from '../types';
import { __ } from '@wordpress/i18n';

interface AppContextProps {
  siteScore: SiteScore | null;
  loading: boolean;
  error: string | null;
  refreshData: () => Promise<void>;
}

const AppContext = createContext<AppContextProps | undefined>(undefined);

interface AppProviderProps {
  children: ReactNode;
}

/** The site score shown in the header and on the dashboard. */
export const AppProvider: React.FC<AppProviderProps> = ({ children }) => {
  const [siteScore, setSiteScore] = useState<SiteScore | null>(null);
  const [loading, setLoading] = useState<boolean>(true);
  const [error, setError] = useState<string | null>(null);

  const refreshData = async () => {
    setLoading(true);
    setError(null);
    try {
      const scoreData = await fetchSiteScore();
      setSiteScore(scoreData);
      if (!scoreData) {
        setError(__('Could not load the site score. Check your connection and try again.', 'digispot-ai'));
      }
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    void refreshData();
  }, []);

  const value = {
    siteScore,
    loading,
    error,
    refreshData,
  };

  return <AppContext.Provider value={value}>{children}</AppContext.Provider>;
};

export const useApp = (): AppContextProps => {
  const context = useContext(AppContext);
  if (context === undefined) {
    // eslint-disable-next-line digispot-i18n/no-untranslated -- developer error, never shown
    throw new Error('useApp must be used within an AppProvider');
  }
  return context;
};
