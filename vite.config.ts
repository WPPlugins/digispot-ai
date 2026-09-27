import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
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

// https://vitejs.dev/config/
export default defineConfig({
  plugins: [react(), copyStaticAdminAssets(), copyPhpFiles()],
  optimizeDeps: {
    exclude: ['lucide-react'],
  },
  build: {
    outDir: 'digispot-ai/admin', // Build to source first, then rsync copies to wordpress-dev
    emptyOutDir: true,
    rollupOptions: {
      input: {
        'digispot-ai-app': './src/main.tsx',
        'digispot-ai-gutenberg-editor': './src/digispot-gutenberg-editor/main.tsx',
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
        'wp.components'
      ],
      output: {
        entryFileNames: 'js/[name].js',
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