// Builds the admin screen: readable source in admin/src/ -> the bundle in
// assets/build/. Both ship with the plugin so the two can be compared.
// Rebuild with: npm install && npm run build
// No build step is needed to use the plugin.

import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue';

/**
 * Fixed output names — WordPress enqueues these paths directly, so hashed
 * filenames would mean regenerating the PHP on every build. Cache busting is
 * handled by BRIDALOP_VERSION in wp_enqueue_script instead.
 */
export default defineConfig({
    plugins: [vue()],
    build: {
        outDir: 'assets/build',
        emptyOutDir: true,
        rollupOptions: {
            input: 'admin/src/main.js',
            output: {
                entryFileNames: 'admin.js',
                assetFileNames: 'admin.[ext]',
            },
        },
    },
});
