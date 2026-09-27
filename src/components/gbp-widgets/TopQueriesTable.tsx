import React from 'react';
import { Search, TrendingUp } from 'lucide-react';

export interface QueryData {
  query: string;
  impressions: number;
}

interface TopQueriesTableProps {
  queries: QueryData[];
  window: string;
}

const TopQueriesTable: React.FC<TopQueriesTableProps> = ({ queries, window }) => {
  if (!queries || queries.length === 0) {
    return (
      <div className="border border-gray-200 rounded-lg p-6 text-center">
        <Search size={32} className="mx-auto text-gray-400 mb-2" />
        <p className="text-sm text-gray-600">No search queries data</p>
        <p className="text-xs text-gray-500 mt-1">Sync to view top search queries</p>
      </div>
    );
  }

  return (
    <div className="border border-gray-200 rounded-lg p-4">
      <h3 className="text-sm font-semibold text-gray-900 mb-4 flex items-center">
        <TrendingUp size={16} className="mr-2 text-gray-600" />
        Top Search Queries ({window})
      </h3>

      <div className="overflow-x-auto">
        <table className="min-w-full">
          <thead>
            <tr className="border-b border-gray-200">
              <th className="text-left text-xs font-semibold text-gray-700 uppercase tracking-wide py-2">
                Query
              </th>
              <th className="text-right text-xs font-semibold text-gray-700 uppercase tracking-wide py-2">
                Impressions
              </th>
            </tr>
          </thead>
          <tbody className="divide-y divide-gray-100">
            {queries.map((query, index) => (
              <tr key={index} className="hover:bg-gray-50 transition-colors">
                <td className="py-3 text-sm text-gray-900">{query.query}</td>
                <td className="py-3 text-sm text-gray-600 text-right font-medium">
                  {(query.impressions ?? 0).toLocaleString()}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </div>
  );
};

export default TopQueriesTable;
