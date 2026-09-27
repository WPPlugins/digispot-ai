import React, { useState, useEffect } from 'react';
import { Search, AlertCircle, RefreshCw, TrendingUp, TrendingDown, ExternalLink, Info } from 'lucide-react';
import * as googleApi from '../../api/googleApi';

interface TopKeywordsTableProps {
  limit?: number;
}

const TopKeywordsTable: React.FC<TopKeywordsTableProps> = ({
  limit = 20,
}) => {
  const [data, setData] = useState<googleApi.GSCKeyword[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [sortField, setSortField] = useState<'clicks' | 'impressions' | 'ctr' | 'position'>('clicks');
  const [sortDirection, setSortDirection] = useState<'asc' | 'desc'>('desc');
  const [searchTerm, setSearchTerm] = useState('');

  useEffect(() => {
    loadData();
  }, [limit]);

  const loadData = async () => {
    try {
      setLoading(true);
      setError(null);
      // Always 7d: GSC anonymizes query-level data beyond a 7-day window at
      // scale, so keyword breakdowns don't exist for 14d/30d/90d.
      const response = await googleApi.getGSCTopKeywords('7d', limit);
      setData(response.keywords);
    } catch (err: any) {
      setError(err.message || 'Failed to load keywords');
    } finally {
      setLoading(false);
    }
  };

  const handleSort = (field: typeof sortField) => {
    if (sortField === field) {
      setSortDirection(sortDirection === 'asc' ? 'desc' : 'asc');
    } else {
      setSortField(field);
      setSortDirection(field === 'position' ? 'asc' : 'desc');
    }
  };

  const sortedData = React.useMemo(() => {
    let filtered = data;

    // Filter by search term
    if (searchTerm) {
      filtered = filtered.filter(kw =>
        kw.query.toLowerCase().includes(searchTerm.toLowerCase())
      );
    }

    // Sort
    return [...filtered].sort((a, b) => {
      const aVal = a[sortField];
      const bVal = b[sortField];
      return sortDirection === 'asc' ? aVal - bVal : bVal - aVal;
    });
  }, [data, sortField, sortDirection, searchTerm]);

  if (loading) {
    return (
      <div className="bg-white rounded-lg border border-gray-200 p-6">
        <div className="flex items-center justify-center h-64">
          <RefreshCw className="animate-spin text-blue-600" size={32} />
          <span className="ml-3 text-gray-600">Loading keywords...</span>
        </div>
      </div>
    );
  }

  if (error) {
    return (
      <div className="bg-white rounded-lg border border-gray-200">
        <div className="p-4 border-b border-gray-200">
          <div className="flex items-center">
            <Search size={20} className="text-blue-600 mr-2" />
            <h3 className="text-base font-semibold text-gray-900">Top Keywords</h3>
          </div>
        </div>
        <div className="p-6">
          <div className="flex items-center justify-center py-8 text-red-600">
            <AlertCircle size={20} className="mr-2" />
            <span>{error}</span>
          </div>
        </div>
      </div>
    );
  }

  if (data.length === 0 && !loading) {
    return (
      <div className="bg-white rounded-lg border border-gray-200">
        <div className="p-4 border-b border-gray-200">
          <div className="flex items-center">
            <Search size={20} className="text-blue-600 mr-2" />
            <h3 className="text-base font-semibold text-gray-900">Top Keywords</h3>
          </div>
        </div>
        <div className="flex flex-col items-center justify-center py-12 text-center px-6">
          <div className="w-16 h-16 bg-gray-100 rounded-full flex items-center justify-center mb-4">
            <Search size={32} className="text-gray-400" />
          </div>
          <p className="text-gray-900 font-medium mb-1">No keyword rankings yet</p>
          <p className="text-sm text-gray-500 max-w-md">
            Your pages haven't ranked for any search queries yet, or haven't received clicks.
            Check back after Google indexes your content and it starts appearing in search results.
          </p>
        </div>
      </div>
    );
  }

  return (
    <div className="bg-white rounded-lg border border-gray-200">
      <div className="p-4 border-b border-gray-200">
        <div className="flex items-center justify-between">
          <div className="flex items-center">
            <Search size={20} className="text-blue-600 mr-2" />
            <h3 className="text-base font-semibold text-gray-900">Top Keywords</h3>
            <span className="ml-2 text-xs text-gray-500">({sortedData.length} keywords)</span>
            <span
              className="ml-1.5 inline-flex"
              title="Always shows the last 7 days — Google Search Console doesn't provide keyword-level data for longer windows."
            >
              <Info size={13} className="text-gray-400" />
            </span>
          </div>
          <div className="relative">
            <input
              type="search"
              placeholder="Search keywords..."
              value={searchTerm}
              onChange={(e) => setSearchTerm(e.target.value)}
              aria-label="Search keywords"
              className="digispot-search-input-trailing px-3 py-1.5 text-xs border border-gray-300 rounded-md focus:ring-1 focus:ring-blue-500 focus:border-blue-500"
            />
            <Search size={14} className="pointer-events-none absolute right-2.5 top-1/2 -translate-y-1/2 text-gray-400" />
          </div>
        </div>
      </div>

      <div className="overflow-x-auto">
        <table className="w-full text-sm">
          <thead className="bg-gray-50 border-b border-gray-200">
            <tr>
              <th className="text-left px-4 py-3 text-xs font-semibold text-gray-700">
                Keyword
              </th>
              <th
                className="text-right px-4 py-3 text-xs font-semibold text-gray-700 cursor-pointer hover:bg-gray-100"
                onClick={() => handleSort('clicks')}
              >
                <div className="flex items-center justify-end">
                  Clicks
                  {sortField === 'clicks' && (
                    sortDirection === 'desc' ? <TrendingDown size={12} className="ml-1" /> : <TrendingUp size={12} className="ml-1" />
                  )}
                </div>
              </th>
              <th
                className="text-right px-4 py-3 text-xs font-semibold text-gray-700 cursor-pointer hover:bg-gray-100"
                onClick={() => handleSort('impressions')}
              >
                <div className="flex items-center justify-end">
                  Impressions
                  {sortField === 'impressions' && (
                    sortDirection === 'desc' ? <TrendingDown size={12} className="ml-1" /> : <TrendingUp size={12} className="ml-1" />
                  )}
                </div>
              </th>
              <th
                className="text-right px-4 py-3 text-xs font-semibold text-gray-700 cursor-pointer hover:bg-gray-100"
                onClick={() => handleSort('ctr')}
              >
                <div className="flex items-center justify-end">
                  CTR
                  {sortField === 'ctr' && (
                    sortDirection === 'desc' ? <TrendingDown size={12} className="ml-1" /> : <TrendingUp size={12} className="ml-1" />
                  )}
                </div>
              </th>
              <th
                className="text-right px-4 py-3 text-xs font-semibold text-gray-700 cursor-pointer hover:bg-gray-100"
                onClick={() => handleSort('position')}
              >
                <div className="flex items-center justify-end">
                  Position
                  {sortField === 'position' && (
                    sortDirection === 'desc' ? <TrendingDown size={12} className="ml-1" /> : <TrendingUp size={12} className="ml-1" />
                  )}
                </div>
              </th>
              <th className="text-left px-4 py-3 text-xs font-semibold text-gray-700">
                Top Pages
              </th>
            </tr>
          </thead>
          <tbody className="divide-y divide-gray-100">
            {sortedData.length === 0 ? (
              <tr>
                <td colSpan={6} className="px-4 py-8 text-center text-gray-500">
                  {searchTerm ? 'No keywords match your search' : 'No keywords found'}
                </td>
              </tr>
            ) : (
              sortedData.map((keyword, idx) => (
                <tr key={idx} className="hover:bg-gray-50 transition-colors">
                  <td className="px-4 py-3">
                    <div className="font-medium text-gray-900">{keyword.query}</div>
                  </td>
                  <td className="px-4 py-3 text-right font-semibold text-gray-900">
                    {(keyword.clicks ?? 0).toLocaleString()}
                  </td>
                  <td className="px-4 py-3 text-right text-gray-600">
                    {(keyword.impressions ?? 0).toLocaleString()}
                  </td>
                  <td className="px-4 py-3 text-right text-gray-600">
                    {keyword.ctr.toFixed(2)}%
                  </td>
                  <td className="px-4 py-3 text-right">
                    <span className={`inline-flex items-center px-2 py-0.5 rounded text-xs font-medium ${
                      keyword.position <= 3 ? 'bg-green-100 text-green-800' :
                      keyword.position <= 10 ? 'bg-blue-100 text-blue-800' :
                      keyword.position <= 20 ? 'bg-yellow-100 text-yellow-800' :
                      'bg-gray-100 text-gray-800'
                    }`}>
                      {keyword.position.toFixed(1)}
                    </span>
                  </td>
                  <td className="px-4 py-3">
                    <div className="flex flex-col gap-1">
                      {keyword.pages.slice(0, 2).map((page, pidx) => (
                        <a
                          key={pidx}
                          href={page.url}
                          target="_blank"
                          rel="noopener noreferrer"
                          className="flex items-center text-xs text-blue-600 hover:text-blue-800"
                        >
                          <span className="truncate max-w-[200px]">
                            {page.title || page.url}
                          </span>
                          <ExternalLink size={10} className="ml-1 flex-shrink-0" />
                          <span className="ml-1 text-gray-400">#{page.position.toFixed(0)}</span>
                        </a>
                      ))}
                      {keyword.pages.length > 2 && (
                        <span className="text-xs text-gray-500">
                          +{keyword.pages.length - 2} more
                        </span>
                      )}
                    </div>
                  </td>
                </tr>
              ))
            )}
          </tbody>
        </table>
      </div>
    </div>
  );
};

export default TopKeywordsTable;
