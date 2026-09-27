import { useState, useEffect } from 'react';
import { getAPIBase, getDefaultHeaders } from '../api/apiConfig';

interface Competitor {
  detected: boolean;
  name: string;
  plugin: 'yoast' | 'rankmath' | 'aioseo' | null;
  posts: number;
}

export function useCompetitor() {
  const [competitor, setCompetitor] = useState<Competitor>({
    detected: false,
    name: '',
    plugin: null,
    posts: 0
  });
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    fetch(`${getAPIBase()}/competitor-check`, {
      headers: getDefaultHeaders(),
    })
      .then(res => res.json())
      .then(data => {
        setCompetitor(data);
        setLoading(false);
      })
      .catch(() => setLoading(false));
  }, []);

  return { competitor, loading };
}
