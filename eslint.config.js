import js from '@eslint/js';
import globals from 'globals';
import reactHooks from 'eslint-plugin-react-hooks';
import reactRefresh from 'eslint-plugin-react-refresh';
import tseslint from 'typescript-eslint';
import digispotI18n from './scripts/eslint-plugin-digispot-i18n.js';

export default tseslint.config(
  // eslint 9 flat config ignores .eslintignore entirely, so these must live here.
  // wordpress-dev/, reference/ and digispot-ai/admin/ are third-party or build output —
  // linting them buried our own findings under hundreds of vendor errors.
  {
    ignores: [
      'dist',
      'build',
      'node_modules',
      'wordpress-dev',
      'reference',
      'digispot-ai/admin',
      'cloudflare-worker/worker-configuration.d.ts',
    ],
  },
  {
    extends: [js.configs.recommended, ...tseslint.configs.recommended],
    files: ['**/*.{ts,tsx}'],
    languageOptions: {
      ecmaVersion: 2020,
      globals: globals.browser,
    },
    plugins: {
      'react-hooks': reactHooks,
      'react-refresh': reactRefresh,
    },
    rules: {
      ...reactHooks.configs.recommended.rules,
      'react-refresh/only-export-components': [
        'warn',
        { allowConstantExport: true },
      ],
      '@typescript-eslint/no-explicit-any': 'warn',
      '@typescript-eslint/no-unused-vars': [
        'warn',
        { argsIgnorePattern: '^_', varsIgnorePattern: '^_' },
      ],
    },
  },
  // Translatable admin UI: every visible string goes through __() & co. from
  // @wordpress/i18n with the literal 'digispot-ai' domain. A deliberate
  // exception carries: eslint-disable-next-line digispot-i18n/no-untranslated -- <reason>
  {
    files: ['src/**/*.{ts,tsx}'],
    ignores: [
      'src/data/**',
      'src/components/gbp-widgets/**',
      'src/components/services/BusinessProfileTab.tsx', 'src/components/seo-issues/BusinessProfileWidget.tsx',
      // Writes robots.txt file content (directives and # comments), not screen text.
      'src/components/robots-txt/utils/robots-generator.ts',
    ],
    plugins: { 'digispot-i18n': digispotI18n },
    rules: {
      'digispot-i18n/no-untranslated': 'error',
      'digispot-i18n/valid-gettext': 'error',
    },
  }
);
