import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import externalGlobals from 'rollup-plugin-external-globals';
import type { Plugin } from 'vite';
import { copyFileSync, mkdirSync, existsSync, readdirSync, statSync } from 'fs';
import { join } from 'path';

// Recursive copy function for directories and files
const copyRecursive = (src: string, dest: string) => {
  if (!existsSync(src)) return;

  const stat = statSync(src);

  if (stat.isDirectory()) {
    // Create directory if it doesn't exist
    if (!existsSync(dest)) {
      mkdirSync(dest, { recursive: true });
    }

    // Copy all contents recursively
    const files = readdirSync(src);
    files.forEach((file: string) => {
      copyRecursive(join(src, file), join(dest, file));
    });
  } else {
    // Copy file
    copyFileSync(src, dest);
  }
};

// Plugin to copy hand-authored design-token assets into the build-output admin dir.
// tokens.css + the self-hosted Inter font are SOURCE (tracked under src/design-tokens/),
// not Vite-generated. admin/ is git-ignored build output, so these must be emitted on
// every build or a clean checkout would ship a plugin whose tokens.css 404s.
// These MUST be copied in writeBundle, not buildStart: with emptyOutDir: true Vite
// clears outDir after buildStart runs, which would wipe them.
const copyStaticAdminAssets = () => {
  const copies: Array<{ src: string; dest: string }> = [
    { src: './src/design-tokens/tokens.css', dest: './digispot-ai/admin/css/tokens.css' },
    { src: './src/design-tokens/editor-width.css', dest: './digispot-ai/admin/css/editor-width.css' },
    { src: './src/design-tokens/fonts/Inter.woff2', dest: './digispot-ai/admin/fonts/Inter.woff2' },
    { src: './src/admin-assets/js/bulk-editor.js', dest: './digispot-ai/admin/js/bulk-editor.js' },
    { src: './src/admin-assets/js/page-schema-metabox.js', dest: './digispot-ai/admin/js/page-schema-metabox.js' },
    { src: './src/admin-assets/css/page-schema-metabox.css', dest: './digispot-ai/admin/css/page-schema-metabox.css' },
  ];

  return {
    name: 'copy-static-admin-assets',
    writeBundle() {
      for (const { src, dest } of copies) {
        const destDir = dest.substring(0, dest.lastIndexOf('/'));
        mkdirSync(destDir, { recursive: true });
        copyFileSync(src, dest);
      }
      console.log('✅ Static admin assets copied to digispot-ai/admin/');
    },
  };
};

// Emits admin/i18n-chunks.json: for each entry bundle, every shared chunk it
// loads (static and lazy, followed transitively). Translation files are made
// per JS file, so a string that Rollup moved into a hashed chunk lives in that
// chunk's JSON. Digispot_Script_Translations::load() reads this map to merge
// the chunk JSON into the entry's translations, so chunk names keep their hash.
const i18nChunkMap = (): Plugin => ({
  name: 'digispot-i18n-chunk-map',
  generateBundle(_options, bundle) {
    const map: Record<string, string[]> = {};
    for (const file of Object.values(bundle)) {
      if (file.type !== 'chunk' || !file.isEntry) continue;
      const seen = new Set<string>();
      const queue = [...file.imports, ...file.dynamicImports];
      while (queue.length) {
        const name = queue.shift() as string;
        if (seen.has(name) || name === file.fileName) continue;
        const dep = bundle[name];
        if (!dep || dep.type !== 'chunk') continue;
        seen.add(name);
        queue.push(...dep.imports, ...dep.dynamicImports);
      }
      map[`admin/${file.fileName}`] = [...seen].map((name) => `admin/${name}`).sort();
    }
    const sorted = Object.fromEntries(Object.entries(map).sort(([a], [b]) => a.localeCompare(b)));
    this.emitFile({ type: 'asset', fileName: 'i18n-chunks.json', source: JSON.stringify(sorted, null, 2) + '\n' });
  },
});

// Fails the build when a lazy chunk imports an entry file. Entries are
// enqueued with ?ver=, chunk imports carry none, so the browser would load the
// entry (the whole app) a second time. See manualChunks below for the fix.
const noEntryImports = (): Plugin => ({
  name: 'digispot-no-entry-imports',
  generateBundle(_options, bundle) {
    const entries = new Set(
      Object.values(bundle).filter((f) => f.type === 'chunk' && f.isEntry).map((f) => f.fileName),
    );
    for (const file of Object.values(bundle)) {
      if (file.type !== 'chunk' || file.isEntry) continue;
      const bad = file.imports.filter((i) => entries.has(i));
      if (bad.length) this.error(`${file.fileName} imports entry ${bad.join(', ')}: move the shared code into its own chunk.`);
    }
  },
});

// Plugin to copy PHP files during build
const copyPhpFiles = () => {
  return {
    name: 'copy-php-files',
    writeBundle() {
      const sourceDir = './digispot-ai';
      const targetDir = './wordpress-dev/wp-content/plugins/digispot-ai';

      // Ensure target directory exists
      if (!existsSync(targetDir)) {
        mkdirSync(targetDir, { recursive: true });
      }

      // Copy main plugin file
      copyFileSync(
        join(sourceDir, 'digispot-ai.php'),
        join(targetDir, 'digispot-ai.php')
      );

      // Copy includes directory recursively
      const includesSource = join(sourceDir, 'includes');
      const includesTarget = join(targetDir, 'includes');

      if (existsSync(includesSource)) {
        copyRecursive(includesSource, includesTarget);
      }

      console.log('✅ PHP files copied to plugin directory');
    }
  };
};

// Splits the admin app (src/main.tsx) so its entry file holds only the
// bootstrap. Pages are React.lazy chunks; everything the shell loads up front
// goes to 'app-core' (our code) and 'vendor' (node_modules), so a lazy page
// imports those chunks and never the entry (see noEntryImports). Modules the
// editor entries also use are left to Rollup's shared chunks, so the post
// editors never download the admin app.
const APP_ENTRY = '/src/main.tsx';
const OTHER_ENTRIES = ['/src/editors/gutenberg/main.tsx', '/src/editors/classic/main.ts', '/src/editors/builder-panel/main.tsx'];
type ModuleInfoLookup = (id: string) => { importedIds: readonly string[] } | null;
const staticReach = (roots: string[], getModuleInfo: ModuleInfoLookup): Set<string> => {
  const seen = new Set<string>();
  const queue = [...roots];
  while (queue.length) {
    const id = queue.pop() as string;
    if (seen.has(id)) continue;
    seen.add(id);
    queue.push(...(getModuleInfo(id)?.importedIds ?? []));
  }
  return seen;
};
let appOnly: Set<string> | null = null;
const appChunk = (id: string, getModuleInfo: ModuleInfoLookup): string | undefined => {
  if (!appOnly) {
    const root = process.cwd();
    const app = staticReach([root + APP_ENTRY], getModuleInfo);
    const editors = staticReach(OTHER_ENTRIES.map((e) => root + e), getModuleInfo);
    appOnly = new Set([...app].filter((m) => !editors.has(m)));
  }
  // Stylesheets stay with the entry so the CSS keeps its enqueued name (digispot-ai-app.css).
  if (!appOnly.has(id) || id === process.cwd() + APP_ENTRY || /\.css($|\?)/.test(id)) return undefined;
  return id.includes('/node_modules/') ? 'vendor' : 'app-core';
};

// https://vitejs.dev/config/
export default defineConfig({
  plugins: [react(), copyStaticAdminAssets(), copyPhpFiles(), i18nChunkMap(), noEntryImports()],
  optimizeDeps: {
    exclude: ['lucide-react'],
  },
  build: {
    outDir: 'digispot-ai/admin', // Build to source first, then rsync copies to wordpress-dev
    emptyOutDir: true,
    // Lazy chunks (import()) resolve their own imports relative to the chunk
    // URL. Vite's preload helper would instead prefix them with base '/',
    // which is the site root in wp-admin, and fail the import. No lazy chunk
    // imports CSS (Tailwind compiles every class into the app stylesheet), so
    // nothing is lost by skipping preload.
    modulePreload: { resolveDependencies: () => [] },
    rollupOptions: {
      input: {
        'digispot-ai-app': './src/main.tsx',
        'digispot-ai-gutenberg-editor': './src/editors/gutenberg/main.tsx',
        'digispot-ai-classic-editor': './src/editors/classic/main.ts',
        'digispot-ai-builder-panel': './src/editors/builder-panel/main.tsx',
      },
      external: [
        '@wordpress/data',
        '@wordpress/plugins',
        '@wordpress/editor',
        '@wordpress/element',
        '@wordpress/components',
        'wp',
        'wp.data',
        'wp.plugins',
        'wp.editor',
        'wp.element',
        'wp.components',
        // Source imports gettext from @wordpress/i18n (types, lint); the build
        // rewrites every call to the wp.i18n global, so the output reads
        // wp.i18n.__("…","digispot-ai"): the form make-pot extracts after
        // minification, and the instance WordPress loads the locale data into.
        '@wordpress/i18n',
      ],
      plugins: [externalGlobals({ '@wordpress/i18n': 'wp.i18n' })],
      output: {
        entryFileNames: 'js/[name].js',
        // A lazy chunk must never import from an entry: WordPress enqueues
        // entries with ?ver=, the chunk's import has none, and the browser
        // would run the entry (the whole app) a second time. Rollup's
        // CommonJS helpers are the usual culprit, so they get their own chunk.
        manualChunks: (id, { getModuleInfo }) =>
          id.includes('commonjsHelpers') ? 'cjs-helpers' : appChunk(id, getModuleInfo),
        // Vite already names each entry's CSS after its entry key
        // (digispot-ai-app.css / digispot-ai-gutenberg-editor.css), so keep that
        // name. Forcing every .css to the single literal 'digispot-ai-app.css'
        // made Rollup de-duplicate the second entry to 'digispot-ai-app2.css' —
        // a name no PHP enqueued, so the Gutenberg editor styles never loaded.
        assetFileNames: (assetInfo) => {
          if (assetInfo.name && assetInfo.name.endsWith('.css')) {
            return `css/${assetInfo.name}`;
          }
          return 'assets/[name].[ext]';
        },
        globals: {
          '@wordpress/data': 'wp.data',
          '@wordpress/plugins': 'wp.plugins',
          '@wordpress/editor': 'wp.editor',
          '@wordpress/element': 'wp.element',
          '@wordpress/components': 'wp.components',
        }
      }
    }
  },
});