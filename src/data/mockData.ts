import { SiteScore, Page, PageDetail } from '../types';

export const mockSiteScore: SiteScore = {
  score: 74,
  issues: 27,
  checkedPages: 12,
  lastUpdated: "2025-04-15T10:30:00Z",
  topIssues: [
    {
      type: "meta_description",
      count: 8,
      description: "Missing or ineffective meta descriptions"
    },
    {
      type: "h1",
      count: 5,
      description: "Missing or duplicate H1 headings"
    },
    {
      type: "canonical_url",
      count: 4,
      description: "Missing canonical URLs"
    },
    {
      type: "title",
      count: 3,
      description: "Title tags not optimized for SEO"
    }
  ]
};

export const mockPages: Page[] = [
  {
    id: 8,
    type: "page",
    title: "Our Pastries",
    url: "http://localhost:8000/our-pastries/",
    slug: "our-pastries",
    modified: "2025-04-10T15:20:00Z",
    score: 65,
    issues: 3,
    crawlStatus: {
      lastCrawl: "2025-04-10T15:20:00Z",
      status: "Success"
    },
  },
  {
    id: 7,
    type: "page",
    title: "Home",
    url: "http://localhost:8000/",
    slug: "home",
    modified: "2025-04-08T09:15:00Z",
    score: 85,
    issues: 1,
    crawlStatus: {
      lastCrawl: "2025-04-10T15:20:00Z",
      status: "Success"
    },
  },
  {
    id: 6,
    type: "page",
    title: "Our Cookies",
    url: "http://localhost:8000/our-cookies/",
    slug: "our-cookies",
    modified: "2025-04-05T11:45:00Z",
    score: 78,
    issues: 2,
    crawlStatus: {
      lastCrawl: "2025-04-10T15:20:00Z",
      status: "Success"
    },
  },
  {
    id: 5,
    type: "page",
    title: "Our Cakes",
    url: "http://localhost:8000/our-cakes/",
    slug: "our-cakes",
    modified: "2025-04-12T14:30:00Z",
    score: 58,
    issues: 4,
    crawlStatus: {
      lastCrawl: "2025-04-10T15:20:00Z",
      status: "Success"
    },
  },
  {
    id: 4,
    type: "page",
    title: "Our Breads",
    url: "http://localhost:8000/our-breads/",
    slug: "our-breads",
    modified: "2025-03-28T10:00:00Z",
    score: 78,
    issues: 2,
    crawlStatus: {
      lastCrawl: "2025-04-10T15:20:00Z",
      status: "Success"
    },
  },
  {
    id: 2,
    type: "page",
    title: "Sample Page",
    url: "http://localhost:8000/sample-page/",
    slug: "sample-page",
    modified: "2025-04-02T16:20:00Z",
    score: 58,
    issues: 4,
    crawlStatus: {
      lastCrawl: "2025-04-10T15:20:00Z",
      status: "Success"
    },
  },
  // {
  //   id: 7,
  //   type: "page",
  //   title: "The Art of Sourdough: A Baker’s Guide",
  //   url: "http://localhost:8000/the-art-of-sourdough-a-bakers-guide/",
  //   modified: "2025-03-25T09:45:00Z",
  //   score: 67,
  //   issues: 3
  // },
  // {
  //   id: 8,
  //   type: "page",
  //   title: "Hello world!",
  //   url: "http://localhost:8000/hello-world/",
  //   modified: "2025-04-01T11:30:00Z",
  //   score: 55,
  //   issues: 7
  // },
  // {
  //   id: 9,
  //   type: "page",
  //   title: "Ancient Grains: The Secret to Better Bread",
  //   url: "http://localhost:8000/ancient-grains-the-secret-to-better-bread/",
  //   modified: "2025-04-01T11:30:00Z",
  //   score: 95,
  //   issues: 1
  // },
  // {
  //   id: 10,
  //   type: "page",
  //   title: "Delicious Sugar-Free Cookies: A Healthier Sweet Treat",
  //   url: "http://localhost:8000/delicious-sugar-free-cookies-a-healthier-sweet-treat/",
  //   modified: "2025-04-01T11:30:00Z",
  //   score: 81,
  //   issues: 1
  // },
  // {
  //   id: 11,
  //   type: "page",
  //   title: "A Complete Guide to Healthy Bread Options",
  //   url: "http://localhost:8000/a-complete-guide-to-healthy-bread-options/",
  //   modified: "2025-04-01T11:30:00Z",
  //   score: 35,
  //   issues: 11
  // }
];

export const mockPageDetails: Record<number, PageDetail> = {
  1: {
    id: 7,
    type: "page",
    title: "Home",
    url: "http://localhost:8000/",
    slug: "home",
    content: "<h1>Welcome to Our Website</h1><p>This is the home page content...</p>",
    modified: "2025-04-10T15:20:00Z",
    score: 85,
    issues: 1,
    crawlStatus: {
      lastCrawl: "2025-04-10T15:20:00Z",
      status: "Success"
    },
    suggestions: [
      {
        type: "meta_description",
        title: "Meta Description Needs Improvement",
        description: "Your current meta description is too short and doesn't include primary keywords.",
        severity: "minor",
        currentValue: "Welcome to Sweet Delights Bakery - your local artisan bakery serving fresh breads, pastries, and custom cakes. Visit us today!",
        suggestedValue: ""
      }
    ],
    meta: {
      title: "",
      description: "",
      canonical: "",
      schema: "",
      footnotes: ""
    },
  },
  2: {
    id: 8,
    type: "page",
    title: "Our Pastries",
    url: "http://localhost:8000/our-pastries/",
    slug: "our-pastries",
    content: "<p>Learn about our company...</p>",
    modified: "2025-04-08T09:15:00Z",
    score: 65,
    issues: 3,
    crawlStatus: {
      lastCrawl: "2025-04-10T15:20:00Z",
      status: "Success"
    },
    suggestions: [
      {
        type: "h1",
        title: "Missing H1 Heading",
        description: "Your page doesn't have an H1 heading, which is essential for SEO.",
        severity: "critical",
        currentValue: "",
        suggestedValue: ""
      },
      {
        type: "meta_description",
        title: "Missing Meta Description",
        description: "Your page doesn't have a meta description.",
        severity: "major",
        currentValue: "",
        suggestedValue: ""
      },
      {
        type: "title",
        title: "SEO Title Optimization",
        description: "Your title tag could be more effective for SEO.",
        severity: "minor",
        currentValue: "About Us",
        suggestedValue: ""
      }
    ],
    meta: {
      title: "",
      description: "",
      canonical: "",
      schema: "",
      footnotes: ""
    },
  },
  3: {
    id: 6,
    type: "page",
    title: "Our Cookies",
    url: "http://localhost:8000/our-cookies/",
    slug: "our-cookies",
    content: "<h1>Our Services</h1><p>Explore our services...</p>",
    modified: "2025-04-05T11:45:00Z",
    score: 78,
    issues: 3,
    crawlStatus: {
      lastCrawl: "2025-04-10T15:20:00Z",
      status: "Success"
    },
    suggestions: [
      {
        type: "canonical_url",
        title: "Missing Canonical URL",
        description: "Your page is missing a canonical URL which may lead to duplicate content issues.",
        severity: "major",
        currentValue: "",
        suggestedValue: ""
      },
      {
        type: "schema_markup",
        title: "Missing Schema Markup",
        description: "Adding schema markup can improve search visibility and rich snippets.",
        severity: "minor",
        currentValue: "",
        suggestedValue: ""
      },
      {
        type: "content_length",
        title: "Content Too Short",
        description: "Your page content is too brief and lacks detailed information. Adding more comprehensive content will improve user experience and search rankings.",
        severity: "major",
        currentValue: "Discover our selection of freshly baked cookies, made with premium ingredients and baked to perfection. From classic chocolate chip to unique seasonal flavors, we have a cookie for every taste.",
        suggestedValue: ""
      }
    ],
    meta: {
      title: "",
      description: "",
      canonical: "",
      schema: "",
      footnotes: ""
    },
  },
  4: {
    id: 4,
    type: "page",
    title: "Our Breads",
    url: "http://localhost:8000/our-breads/",
    slug: "our-breads",
    content: "<h1>Our Services</h1><p>Explore our services...</p>",
    modified: "2025-04-05T11:45:00Z",
    score: 78,
    issues: 2,
    crawlStatus: {
      lastCrawl: "2025-04-10T15:20:00Z",
      status: "Success"
    },
    suggestions: [
      {
        type: "canonical_url",
        title: "Missing Canonical URL",
        description: "Your page is missing a canonical URL which may lead to duplicate content issues.",
        severity: "major",
        currentValue: "",
        suggestedValue: ""
      },
      {
        type: "schema_markup",
        title: "Missing Schema Markup",
        description: "Adding schema markup can improve search visibility and rich snippets.",
        severity: "minor",
        currentValue: "",
        suggestedValue: ""
      }
    ],
    meta: {
      title: "",
      description: "",
      canonical: "",
      schema: "",
      footnotes: ""
    },
  },
  5: {
    id: 5,
    type: "page",
    title: "Our Cakes",
    url: "http://localhost:8000/our-cakes/",
    slug: "our-cakes",
    content: "<p>Contact us today...</p>",
    modified: "2025-03-28T10:00:00Z",
    score: 58,
    issues: 4,
    crawlStatus: {
      lastCrawl: "2025-04-10T15:20:00Z",
      status: "Success"
    },
    suggestions: [
      {
        type: "h1",
        title: "Missing H1 Heading",
        description: "Your page doesn't have an H1 heading, which is essential for SEO.",
        severity: "critical",
        currentValue: "",
        suggestedValue: ""
      },
      {
        type: "meta_description",
        title: "Missing Meta Description",
        description: "Your page doesn't have a meta description.",
        severity: "major",
        currentValue: "",
        suggestedValue: ""
      },
      {
        type: "slug",
        title: "URL Slug Optimization",
        description: "A more descriptive slug could improve SEO.",
        severity: "minor",
        currentValue: "contact",
        suggestedValue: ""
      },
      {
        type: "schema_markup",
        title: "Missing Schema Markup",
        description: "Adding schema markup can improve search visibility and rich snippets.",
        severity: "minor",
        currentValue: "",
        suggestedValue: ""
      }
    ],
    meta: {
      title: "",
      description: "",
      canonical: "",
      schema: "",
      footnotes: ""
    },
  },
  6: {
    id: 2,
    type: "page",
    title: "Sample Page",
    url: "http://localhost:8000/sample-page/",
    slug: "sample-page",
    content: "<p>Contact us today...</p>",
    modified: "2025-03-28T10:00:00Z",
    score: 58,
    issues: 4,
    crawlStatus: {
      lastCrawl: "2025-04-10T15:20:00Z",
      status: "Success"
    },
    suggestions: [
      {
        type: "meta_title",
        title: "Missing Meta Title",
        description: "Your page doesn't have a meta title, which is essential for SEO.",
        severity: "critical",
        currentValue: "",
        suggestedValue: ""
      },
      {
        type: "meta_description",
        title: "Missing Meta Description",
        description: "Your page doesn't have a meta description.",
        severity: "major",
        currentValue: "",
        suggestedValue: ""
      },
      {
        type: "canonical_url",
        title: "Missing Canonical URL",
        description: "Your page is missing a canonical URL which may lead to duplicate content issues.",
        severity: "major",
        currentValue: "",
        suggestedValue: ""
      },
      {
        type: "schema_markup",
        title: "Missing Schema Markup",
        description: "Adding schema markup can improve search visibility and rich snippets.",
        severity: "minor",
        currentValue: "",
        suggestedValue: ""
      },
      {
        type: "og_title",
        title: "Missing OG Title",
        description: "Your OG card is missing a title, which helps improve link previews on social media.",
        severity: "major",
        currentValue: "",
        suggestedValue: ""
      },
      {
        type: "og_site_name",
        title: "Missing OG Site Name",
        description: "The OG card should specify the site name for brand consistency in previews.",
        severity: "minor",
        currentValue: "",
        suggestedValue: ""
      },
      {
        type: "og_description",
        title: "Missing OG Description",
        description: "The OG card needs a description to provide context when shared on platforms like Facebook.",
        severity: "major",
        currentValue: "",
        suggestedValue: ""
      },
      {
        type: "og_type",
        title: "Missing OG Type",
        description: "Setting an OG type helps platforms determine what kind of content the page represents.",
        severity: "minor",
        currentValue: "",
        suggestedValue: ""
      },
      {
        type: "og_locale",
        title: "Missing OG Locale",
        description: "OG locale defines the language and region of your page content.",
        severity: "minor",
        currentValue: "",
        suggestedValue: ""
      },
      {
        type: "twitter_site",
        title: "Missing Twitter Site",
        description: "Twitter site defines the site name for your page content.",
        severity: "minor",
        currentValue: "",
        suggestedValue: ""
      }
    ],
    meta: {
      title: "",
      description: "",
      canonical: "",
      schema: "",
      footnotes: ""
    },
  }
};

// Mock API functions that mimic the real API behavior but use mock data
export const mockFetchSiteScore = async (): Promise<SiteScore> => {
  return new Promise((resolve) => {
    setTimeout(() => resolve(mockSiteScore), 800);
  });
};

export const mockFetchPages = async (): Promise<Page[]> => {
  return new Promise((resolve) => {
    setTimeout(() => resolve(mockPages), 1000);
  });
};

export const mockFetchPageDetail = async (pageId: number): Promise<PageDetail> => {
  return new Promise((resolve, reject) => {
    setTimeout(() => {
      const pageDetail = mockPageDetails[pageId];
      if (pageDetail) {
        resolve(pageDetail);
      } else {
        reject(new Error('Page not found'));
      }
    }, 800);
  });
};

export const mockUpdateApiKey = async (_apiKey: string): Promise<boolean> => {
  return new Promise((resolve) => {
    setTimeout(() => resolve(true), 600);
  });
};