/**
 * Sitemap settings tooltips: title, description, impact and what changes when
 * a switch is turned off. Every sentence is translatable; keys and impact
 * levels are identifiers.
 */
import { __ } from '@wordpress/i18n';

const tooltipContent = {
  toggleOptions: {
    "enable-compression": {
      title: __('Gzip Compression', 'digispot-ai'),
      description: __('Compressing sitemap files reduces bandwidth usage and improves loading speed for search engine crawlers.', 'digispot-ai'),
      impact: {
        level: "low",
        text: __('Low Impact', 'digispot-ai'),
        description: __('Minor performance improvement, mainly beneficial for very large sitemaps.', 'digispot-ai'),
      },
      consequences: [
        __('Slightly slower sitemap loading', 'digispot-ai'),
        __('Increased bandwidth usage', 'digispot-ai'),
        __('Minor crawl efficiency reduction', 'digispot-ai'),
      ],
    },
    "ping-search-engines": {
      title: __('Search Engine Notifications', 'digispot-ai'),
      description: __('Automatically notifying search engines about sitemap updates ensures faster discovery and indexing of new content.', 'digispot-ai'),
      impact: {
        level: "high",
        text: __('High Impact', 'digispot-ai'),
        description: __('Without notifications, search engines may take longer to discover updated content.', 'digispot-ai'),
      },
      consequences: [
        __('Delayed indexing of new content', 'digispot-ai'),
        __('Missed crawling opportunities', 'digispot-ai'),
        __('Slower organic search visibility', 'digispot-ai'),
      ],
    },
    "include-posts": {
      title: __('Blog Posts Inclusion', 'digispot-ai'),
      description: __('Including blog posts in your sitemap ensures all your content marketing efforts are discoverable by search engines.', 'digispot-ai'),
      impact: {
        level: "critical",
        text: __('Critical Impact', 'digispot-ai'),
        description: __('Excluding posts can severely impact content marketing SEO performance.', 'digispot-ai'),
      },
      consequences: [
        __('Blog content may not be indexed', 'digispot-ai'),
        __('Lost organic traffic opportunities', 'digispot-ai'),
        __('Reduced content marketing ROI', 'digispot-ai'),
      ],
    },
    "include-pages": {
      title: __('Static Pages Inclusion', 'digispot-ai'),
      description: __('Static pages like About, Contact, and Service pages are crucial for establishing website authority and user experience.', 'digispot-ai'),
      impact: {
        level: "critical",
        text: __('Critical Impact', 'digispot-ai'),
        description: __('Missing important pages can hurt overall website SEO performance.', 'digispot-ai'),
      },
      consequences: [
        __('Important pages may not rank', 'digispot-ai'),
        __('Reduced website authority', 'digispot-ai'),
        __('Poor user experience signals', 'digispot-ai'),
      ],
    },
    "include-categories": {
      title: __('Category Pages Inclusion', 'digispot-ai'),
      description: __('Category pages help search engines understand your content structure and can rank for broader keyword terms.', 'digispot-ai'),
      impact: {
        level: "moderate",
        text: __('Moderate Impact', 'digispot-ai'),
        description: __('Missing category pages can reduce topical authority and keyword coverage.', 'digispot-ai'),
      },
      consequences: [
        __('Missed keyword ranking opportunities', 'digispot-ai'),
        __('Reduced topical authority', 'digispot-ai'),
        __('Poor content organization signals', 'digispot-ai'),
      ],
    },
    "include-tags": {
      title: __('Tag Pages Inclusion', 'digispot-ai'),
      description: __('Tag pages can capture long-tail keyword traffic, but too many low-quality tag pages can create thin content issues.', 'digispot-ai'),
      impact: {
        level: "low",
        text: __('Low Impact', 'digispot-ai'),
        description: __('Tag pages have minimal SEO impact and can sometimes create duplicate content issues.', 'digispot-ai'),
      },
      consequences: [
        __('Missed long-tail keyword opportunities', 'digispot-ai'),
        __('Potential thin content issues if overused', 'digispot-ai'),
      ],
    },
    "include-authors": {
      title: __('Author Pages Inclusion', 'digispot-ai'),
      description: __('Author pages help establish expertise and authority, important for E-A-T (Expertise, Authoritativeness, Trustworthiness) signals.', 'digispot-ai'),
      impact: {
        level: "moderate",
        text: __('Moderate Impact', 'digispot-ai'),
        description: __('Author pages contribute to E-A-T signals but have moderate direct SEO impact.', 'digispot-ai'),
      },
      consequences: [
        __('Reduced author authority signals', 'digispot-ai'),
        __('Missed E-A-T optimization opportunities', 'digispot-ai'),
        __('Less personal branding potential', 'digispot-ai'),
      ],
    },
    "include-images": {
      title: __('Image SEO Integration', 'digispot-ai'),
      description: __('Including image references in sitemaps helps search engines discover and index visual content for image search results.', 'digispot-ai'),
      impact: {
        level: "moderate",
        text: __('Moderate Impact', 'digispot-ai'),
        description: __('Omitting image data can reduce visibility in image search results.', 'digispot-ai'),
      },
      consequences: [
        __('Reduced visibility in image search', 'digispot-ai'),
        __('Missed opportunities for visual traffic', 'digispot-ai'),
        __('Weaker multimedia SEO performance', 'digispot-ai'),
      ],
    },
    "include-featured-images": {
      title: __('Featured Image SEO Integration', 'digispot-ai'),
      description: __('Including featured image references in sitemaps helps search engines discover and index key visuals used in posts and pages.', 'digispot-ai'),
      impact: {
        level: "moderate",
        text: __('Moderate Impact', 'digispot-ai'),
        description: __('Omitting featured images can reduce their presence in image search results.', 'digispot-ai'),
      },
      consequences: [
        __('Reduced visibility of featured images', 'digispot-ai'),
        __('Lower engagement through rich previews', 'digispot-ai'),
        __('Weaker image-focused SEO performance', 'digispot-ai'),
      ],
    },
    "include-videos": {
      title: __('Video SEO Integration', 'digispot-ai'),
      description: __('Video metadata in sitemaps enhances video SEO and can lead to rich snippets in search results.', 'digispot-ai'),
      impact: {
        level: "high",
        text: __('High Impact', 'digispot-ai'),
        description: __('Video content without proper sitemap integration misses significant SEO opportunities.', 'digispot-ai'),
      },
      consequences: [
        __('Reduced video search visibility', 'digispot-ai'),
        __('Missed rich snippet opportunities', 'digispot-ai'),
        __('Lower video content ROI', 'digispot-ai'),
      ],
    },
    "enable-news-sitemap": {
      title: __('Google News Sitemap', 'digispot-ai'),
      description: __('News sitemaps are essential for getting content indexed in Google News and appearing in news search results.', 'digispot-ai'),
      impact: {
        level: "critical",
        text: __('Critical Impact', 'digispot-ai'),
        description: __('Without news sitemap, news content won\'t appear in Google News results.', 'digispot-ai'),
      },
      consequences: [
        __('Excluded from Google News', 'digispot-ai'),
        __('Missed news traffic opportunities', 'digispot-ai'),
        __('Reduced news content visibility', 'digispot-ai'),
      ],
    },
    "enable-video-sitemap": {
      title: __('Dedicated Video Sitemap', 'digispot-ai'),
      description: __('Specialized video sitemaps provide detailed metadata that enhances video search performance and rich snippet opportunities.', 'digispot-ai'),
      impact: {
        level: "high",
        text: __('High Impact', 'digispot-ai'),
        description: __('Dedicated video sitemaps significantly improve video SEO performance.', 'digispot-ai'),
      },
      consequences: [
        __('Reduced video search rankings', 'digispot-ai'),
        __('Missed rich snippet opportunities', 'digispot-ai'),
        __('Lower video engagement', 'digispot-ai'),
      ],
    },
    "exclude-noindex-content": {
      title: __('Noindex Content Exclusion', 'digispot-ai'),
      description: __('Excluding noindex pages from sitemaps prevents sending mixed signals to search engines and maintains sitemap quality.', 'digispot-ai'),
      impact: {
        level: "high",
        text: __('High Impact', 'digispot-ai'),
        description: __('Including noindex pages in sitemaps sends conflicting signals to search engines.', 'digispot-ai'),
      },
      consequences: [
        __('Conflicting SEO signals', 'digispot-ai'),
        __('Wasted crawl budget', 'digispot-ai'),
        __('Potential indexing confusion', 'digispot-ai'),
      ],
    },
    "enable-automatic-submission": {
      title: __('Automatic Sitemap Submission', 'digispot-ai'),
      description: __('Automatic submission ensures search engines are immediately notified of sitemap changes, improving indexing speed.', 'digispot-ai'),
      impact: {
        level: "high",
        text: __('High Impact', 'digispot-ai'),
        description: __('Manual submission delays can significantly slow down content indexing.', 'digispot-ai'),
      },
      consequences: [
        __('Delayed content indexing', 'digispot-ai'),
        __('Missed time-sensitive opportunities', 'digispot-ai'),
        __('Slower organic visibility', 'digispot-ai'),
      ],
    },
    "enable-html-sitemap": {
      title: __('HTML Sitemap for Users', 'digispot-ai'),
      description: __('HTML sitemaps improve user navigation and provide an additional crawling path for search engines.', 'digispot-ai'),
      impact: {
        level: "low",
        text: __('Low Impact', 'digispot-ai'),
        description: __('HTML sitemaps have minor SEO benefits but improve user experience.', 'digispot-ai'),
      },
      consequences: [
        __('Slightly reduced user navigation', 'digispot-ai'),
        __('Minor crawling path loss', 'digispot-ai'),
        __('Minimal SEO impact', 'digispot-ai'),
      ],
    },
    "show-page-excerpts": {
      title: __('Page Excerpts Display', 'digispot-ai'),
      description: __('Showing excerpts in HTML sitemaps improves user experience but has minimal direct SEO impact.', 'digispot-ai'),
      impact: {
        level: "low",
        text: __('Low Impact', 'digispot-ai'),
        description: __('Primarily affects user experience rather than search engine optimization.', 'digispot-ai'),
      },
      consequences: [
        __('Reduced user engagement', 'digispot-ai'),
        __('Less informative navigation', 'digispot-ai'),
        __('Minimal SEO impact', 'digispot-ai'),
      ],
    },
    "group-by-categories": {
      title: __('Category-Based Organization', 'digispot-ai'),
      description: __('Organizing HTML sitemaps by categories improves user navigation and content discoverability.', 'digispot-ai'),
      impact: {
        level: "low",
        text: __('Low Impact', 'digispot-ai'),
        description: __('Mainly improves user experience with minor SEO benefits.', 'digispot-ai'),
      },
      consequences: [
        __('Less organized user navigation', 'digispot-ai'),
        __('Reduced content discoverability', 'digispot-ai'),
        __('Minor user experience impact', 'digispot-ai'),
      ],
    },
    "custom-styling": {
      title: __('Custom HTML Sitemap Styling', 'digispot-ai'),
      description: __('Custom styling makes HTML sitemaps match your brand but has no direct SEO impact.', 'digispot-ai'),
      impact: {
        level: "low",
        text: __('Low Impact', 'digispot-ai'),
        description: __('Purely aesthetic with no SEO implications.', 'digispot-ai'),
      },
      consequences: [
        __('Inconsistent brand experience', 'digispot-ai'),
        __('No SEO impact', 'digispot-ai'),
      ],
    },
    "include-author-pages": {
      title: __('Author Archive Pages', 'digispot-ai'),
      description: __('Author pages help establish expertise and authority, contributing to E-A-T signals for better rankings.', 'digispot-ai'),
      impact: {
        level: "moderate",
        text: __('Moderate Impact', 'digispot-ai'),
        description: __('Author pages contribute to expertise signals but have moderate direct impact.', 'digispot-ai'),
      },
      consequences: [
        __('Reduced author authority', 'digispot-ai'),
        __('Missed E-A-T opportunities', 'digispot-ai'),
        __('Lower expertise signals', 'digispot-ai'),
      ],
    },
    "only-published-authors": {
      title: __('Published Authors Only', 'digispot-ai'),
      description: __('Including only authors with published content maintains sitemap quality and avoids empty pages.', 'digispot-ai'),
      impact: {
        level: "low",
        text: __('Low Impact', 'digispot-ai'),
        description: __('Helps maintain sitemap quality but has minimal SEO impact.', 'digispot-ai'),
      },
      consequences: [
        __('Potential empty author pages', 'digispot-ai'),
        __('Slightly reduced sitemap quality', 'digispot-ai'),
      ],
    },
    "exclude-admin-users": {
      title: __('Admin User Exclusion', 'digispot-ai'),
      description: __('Excluding admin users prevents exposing administrative accounts and maintains professional author listings.', 'digispot-ai'),
      impact: {
        level: "low",
        text: __('Low Impact', 'digispot-ai'),
        description: __('Security and professionalism benefit with minimal SEO impact.', 'digispot-ai'),
      },
      consequences: [
        __('Potential security exposure', 'digispot-ai'),
        __('Less professional appearance', 'digispot-ai'),
      ],
    },
    "author-bio-pages": {
      title: __('Author Biography Pages', 'digispot-ai'),
      description: __('Dedicated author bio pages strengthen E-A-T signals and can rank for author-related searches.', 'digispot-ai'),
      impact: {
        level: "moderate",
        text: __('Moderate Impact', 'digispot-ai'),
        description: __('Author bio pages enhance expertise signals and personal branding.', 'digispot-ai'),
      },
      consequences: [
        __('Reduced author authority', 'digispot-ai'),
        __('Missed personal branding opportunities', 'digispot-ai'),
        __('Lower E-A-T signals', 'digispot-ai'),
      ],
    },
    "include-attachments": {
      title: __('Media Attachments', 'digispot-ai'),
      description: __('Including media attachments can improve multimedia SEO but may create thin content issues if not managed properly.', 'digispot-ai'),
      impact: {
        level: "low",
        text: __('Low Impact', 'digispot-ai'),
        description: __('Minor multimedia SEO benefits with potential quality concerns.', 'digispot-ai'),
      },
      consequences: [
        __('Missed multimedia SEO opportunities', 'digispot-ai'),
        __('Potential thin content if overused', 'digispot-ai'),
      ],
    },
    "include-products": {
      title: __('E-commerce Products', 'digispot-ai'),
      description: __('Product pages are crucial for e-commerce SEO and should always be included in sitemaps for maximum visibility.', 'digispot-ai'),
      impact: {
        level: "critical",
        text: __('Critical Impact', 'digispot-ai'),
        description: __('Missing product pages can severely impact e-commerce SEO performance.', 'digispot-ai'),
      },
      consequences: [
        __('Products may not be indexed', 'digispot-ai'),
        __('Lost sales opportunities', 'digispot-ai'),
        __('Reduced e-commerce visibility', 'digispot-ai'),
      ],
    },
    "include-local-sitemap": {
      title: __('Local SEO Sitemap', 'digispot-ai'),
      description: __('Including a local SEO sitemap helps search engines understand your business location and can improve local search visibility.', 'digispot-ai'),
      impact: {
        level: "moderate",
        text: __('Moderate Impact', 'digispot-ai'),
        description: __('Missing local SEO sitemap can reduce local search visibility.', 'digispot-ai'),
      },
      consequences: [
        __('Reduced local search visibility', 'digispot-ai'),
        __('Missed local search opportunities', 'digispot-ai'),
        __('Lower local SEO performance', 'digispot-ai'),
      ],
    },
  },
  inputFields: {
    "links-per-sitemap": {
      title: __('Sitemap Size Optimization', 'digispot-ai'),
      description: __('The number of URLs per sitemap affects crawling efficiency. Too many URLs can cause timeouts, while too few creates unnecessary files.', 'digispot-ai'),
      recommendedValue: __('1,000 - 10,000', 'digispot-ai'),
      recommendedText: __('Recommended: 1,000 URLs per sitemap for optimal performance', 'digispot-ai'),
      impact: {
        level: "moderate",
        text: __('Moderate Impact', 'digispot-ai'),
        description: __('Improper sitemap size can affect crawling efficiency and server performance.', 'digispot-ai'),
      },
      consequences: [
        __('Very large sitemaps may timeout', 'digispot-ai'),
        __('Too many small sitemaps create overhead', 'digispot-ai'),
        __('Inefficient crawl budget usage', 'digispot-ai'),
      ],
    },
  },
};

export default tooltipContent;
