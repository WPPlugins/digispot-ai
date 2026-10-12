import { Link2 } from 'lucide-react'
import { __ } from '@wordpress/i18n'
import LinkSuggestionList from './LinkSuggestionList'

/**
 * SEO Audit → page detail: where this page should link out, and which pages
 * should link to it, each with the sentence, the anchor and Insert link.
 */
export default function LinkSuggestionsPanel({ postId, onChanged }: { postId: number; onChanged?: () => void }) {
  return (
    <section id="page-links" className="rounded-xl border border-gray-200/90 bg-white p-4 shadow-xs">
      <div className="mb-3">
        <h2 className="flex items-center gap-1.5 text-sm font-semibold text-gray-900">
          <Link2 size={14} className="text-brand-600" /> {__('Internal link suggestions', 'digispot-ai')}
        </h2>
        <p className="mt-0.5 text-xs text-gray-500">
          {__('Links between related pages help visitors and search engines find them. Each link is added to the sentence shown, and you can undo it.', 'digispot-ai')}
        </p>
      </div>
      <div className="grid gap-4 lg:grid-cols-2">
        <div className="min-w-0">
          <h3 className="mb-1.5 text-xs font-semibold text-gray-700">{__('Link from this page', 'digispot-ai')}</h3>
          <LinkSuggestionList postId={postId} direction="outbound" onChanged={onChanged} />
        </div>
        <div className="min-w-0">
          <h3 className="mb-1.5 text-xs font-semibold text-gray-700">{__('Get links from', 'digispot-ai')}</h3>
          <LinkSuggestionList postId={postId} direction="inbound" onChanged={onChanged} />
        </div>
      </div>
    </section>
  )
}
