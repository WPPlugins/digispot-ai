/** @type {import('tailwindcss').Config} */
export default {
  content: ['./index.html', './src/**/*.{js,ts,jsx,tsx}'],
  theme: {
    extend: {
      fontFamily: {
        // Sourced from admin/css/tokens.css (--ds-font-sans) so the SPA and the
        // PHP panels resolve to one identical font stack.
        sans: ['var(--ds-font-sans)'],
        mono: ['var(--ds-font-mono)'],
      },
      fontSize: {
        '3xs': ['11px', { lineHeight: '15px' }],
        '2xs': ['12px', { lineHeight: '16px' }],
        xs: ['13px', { lineHeight: '18px' }],
        sm: ['14px', { lineHeight: '20px' }],
        base: ['15px', { lineHeight: '22px' }],
        md: ['16px', { lineHeight: '24px' }],
        lg: ['18px', { lineHeight: '26px' }],
        xl: ['20px', { lineHeight: '28px' }],
        '2xl': ['24px', { lineHeight: '32px' }],
        '3xl': ['28px', { lineHeight: '36px' }],
      },
      // Readable secondary text with zero per-component edits: only the TEXT
      // utilities of the two lightest working grays are darkened (bg/border
      // are unchanged; the app uses one gray family, no slate/zinc). Stock
      // gray-400 is 2.5:1 on white and fails WCAG AA; 400 now sits at 4.8:1
      // and 500 at 6:1, still lighter than 600 so the muted → body hierarchy
      // holds.
      textColor: ({ theme }) => ({
        gray: {
          ...theme('colors.gray'),
          400: '#6b7280',
          500: '#5c636e',
        },
      }),
      colors: {
        // Neutral utilities map to WordPress admin's own palette so surfaces,
        // borders and text share one consistent system across screens.
        gray: {
          50: 'var(--ds-color-neutral-50)',
          100: 'var(--ds-color-neutral-100)',
          200: 'var(--ds-color-neutral-200)',
          300: 'var(--ds-color-neutral-300)',
          400: 'var(--ds-color-neutral-400)',
          500: 'var(--ds-color-neutral-500)',
          600: 'var(--ds-color-neutral-600)',
          700: 'var(--ds-color-neutral-700)',
          800: 'var(--ds-color-neutral-800)',
          900: 'var(--ds-color-neutral-900)',
          950: 'var(--ds-color-neutral-950)',
        },
        // WordPress-native blue. Values sourced from admin/css/tokens.css so the
        // SPA and PHP panels share one palette. 500 = primary, 600 = primary-hover.
        brand: {
          50: 'var(--ds-color-primary-50)',
          100: 'var(--ds-color-primary-100)',
          200: 'var(--ds-color-primary-200)',
          300: 'var(--ds-color-primary-300)',
          400: 'var(--ds-color-primary-400)',
          500: 'var(--ds-color-primary)',
          600: 'var(--ds-color-primary-hover)',
          700: 'var(--ds-color-primary-700)',
          800: 'var(--ds-color-primary-800)',
          900: 'var(--ds-color-primary-900)',
        },
        // Global brand rollout: override Tailwind's default `blue` ramp with the
        // WP-native blue so the ~600 existing `*-blue-*` classes across the SPA
        // (text-blue-600, ring-blue-500, bg-blue-50, …) render in brand color with
        // ZERO per-component edits. Anchored on #2271b1 (=blue-600/primary) with a
        // perceptually even ramp; light stops kept airy for tints/backgrounds.
        blue: {
          50: '#eef5fb',
          100: '#d6e6f3',
          200: '#aecde7',
          300: '#7fb0d8',
          400: '#4a8ec5',
          500: '#2b7ab8',
          600: '#2271b1', // WP admin primary
          700: '#135e96', // WP admin primary hover (refined deep royal blue)
          800: '#0a4b78', // WP admin primary active
          900: '#08385a',
          950: '#0f2a42',
        },
        // The SPA uses two-tone blue→indigo/purple gradients (the "AI product" look)
        // plus ~165 solid indigo/purple accents. Remap all three to a WP-native blue
        // ramp that's subtly DEEPER/cooler than `blue` above — so two-tone gradients
        // (from-blue-500 to-indigo-600 …) still read as gradients with depth, but stay
        // entirely within the brand-blue family. No off-brand purple anywhere.
        indigo: {
          50: '#eaf2f9',
          100: '#cfe0f0',
          200: '#a3c4e2',
          300: '#6fa1ce',
          400: '#3f7fb8',
          500: '#23659e',
          600: '#1d5d92', // = primary-hover, deeper than blue-600
          700: '#194e7c',
          800: '#163f63',
          900: '#13334f',
          950: '#0c2138',
        },
        purple: {
          50: '#eaf1f8',
          100: '#cedeef',
          200: '#a0c0df',
          300: '#6b9cca',
          400: '#3c79b3',
          500: '#205f97',
          600: '#1b5589', // brand-deep, stands in for purple accents
          700: '#174873',
          800: '#143a5c',
          900: '#112f4a',
          950: '#0b1f33',
        },
        violet: {
          50: '#eaf1f8',
          100: '#cedeef',
          200: '#a0c0df',
          300: '#6b9cca',
          400: '#3c79b3',
          500: '#205f97',
          600: '#1b5589',
          700: '#174873',
          800: '#143a5c',
          900: '#112f4a',
          950: '#0b1f33',
        },
        // Semantic aliases so the shared shadcn-style primitives (select, dialog,
        // button, tabs) resolve instead of rendering unstyled — these were
        // referenced (bg-muted, text-muted-foreground, bg-background, bg-popover,
        // focus:bg-accent, ring-ring, …) but never defined. Mapped onto the
        // WP-native palette.
        muted: '#f6f7f7',              // WP surface-subtle
        'muted-foreground': '#50575e', // WP text-muted
        background: '#ffffff',
        foreground: '#1e1e1e',
        input: '#dcdcde',              // WP border
        ring: '#2271b1',               // WP primary blue
        popover: '#ffffff',
        'popover-foreground': '#1e1e1e',
        accent: '#f0f6fc',             // subtle blue-tinted hover row
        'accent-foreground': '#1e1e1e',
        primary: {
          DEFAULT: '#2271b1',
          hover: '#135e96',
          active: '#0a4b78',
          foreground: '#ffffff',
        },
        destructive: {
          DEFAULT: '#d63638',
          foreground: '#ffffff',
        },
        secondary: {
          DEFAULT: '#f0f0f1',
          foreground: '#1e1e1e',
        },
      },
      boxShadow: {
        card: 'var(--ds-shadow-card)',
        'card-hover': 'var(--ds-shadow-card-hover)',
        // WP-native: near-flat panels. Override Tailwind's default sm/DEFAULT/md
        // (used by ~50 card usages via shadow-sm) so the whole app reads as flat
        // hairline-bordered wp-admin .postbox panels, not floating SaaS cards.
        sm: '0 1px 1px 0 rgba(16, 24, 40, 0.03)',
        DEFAULT: '0 1px 1px 0 rgba(16, 24, 40, 0.03)',
        md: '0 1px 2px 0 rgba(16, 24, 40, 0.05)',
      },
      borderRadius: {
        card: 'var(--ds-radius-card)',
        // WP-native corners. wp-admin panels use ~2-4px radii; our cards used
        // rounded-xl (12px, SaaS-round). Squaring lg/xl here re-skins every card
        // app-wide (52 files) to native without touching each call site.
        lg: '6px',
        xl: '6px',
        '2xl': '8px',
      },
    },
  },
  plugins: [],
};
