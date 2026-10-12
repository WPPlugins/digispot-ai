import { useEffect, useState } from 'react';
import { Link, Navigate, useParams } from 'react-router-dom';
import { ArrowLeft, AlertTriangle } from 'lucide-react';
import { getNonce, getWpApiBase } from '../api/apiConfig';
import { __ } from '@wordpress/i18n';

/**
 * Legacy `/pages/:slug` bookmarks → canonical SEO audit detail by post ID.
 */
export default function RedirectPageSlugToAudit() {
  const { slug } = useParams<{ slug: string }>();
  const [postId, setPostId] = useState<number | null>(null);
  const [notFound, setNotFound] = useState(false);

  useEffect(() => {
    if (!slug) {
      setNotFound(true);
      return;
    }

    let cancelled = false;

    const resolve = async () => {
      const nonce = getNonce();
      const headers = nonce ? { 'X-WP-Nonce': nonce } : undefined;

      for (const collection of ['pages', 'posts'] as const) {
        try {
          const response = await fetch(
            `${getWpApiBase()}/${collection}?slug=${encodeURIComponent(slug)}&status=publish,draft,pending,private,future`,
            { headers },
          );
          if (!response.ok) continue;

          const data = await response.json();
          const match = Array.isArray(data) ? data[0] : null;
          if (match?.id) {
            if (!cancelled) setPostId(Number(match.id));
            return;
          }
        } catch {
          // try next collection
        }
      }

      if (!cancelled) setNotFound(true);
    };

    resolve();
    return () => {
      cancelled = true;
    };
  }, [slug]);

  if (postId) {
    return <Navigate to={`/seo-audit/${postId}`} replace />;
  }

  if (notFound) {
    return (
      <div className="bg-white rounded-xl border border-gray-200 p-8 text-center max-w-lg mx-auto">
        <AlertTriangle size={40} className="text-orange-500 mx-auto mb-3" />
        <h2 className="text-lg font-semibold text-gray-900 mb-2">{__('Page not found', 'digispot-ai')}</h2>
        <p className="text-sm text-gray-600 mb-4">
          {__('No published content matches “', 'digispot-ai')}{slug}&rdquo;.
        </p>
        <Link
          to="/seo-audit"
          className="inline-flex items-center text-sm font-medium text-blue-600 hover:text-blue-800"
        >
          <ArrowLeft size={16} className="mr-1" />
          {__('Back to SEO Audit', 'digispot-ai')}
        </Link>
      </div>
    );
  }

  return (
    <div className="flex justify-center items-center h-48">
      <div className="animate-spin rounded-full h-10 w-10 border-b-2 border-brand-500" />
    </div>
  );
}
