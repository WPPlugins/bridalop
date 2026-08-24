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
