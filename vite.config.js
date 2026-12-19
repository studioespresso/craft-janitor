import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';

// Builds the control panel code into public/build, which Janitor::$vite registers. Commit the build output.
// `vue`, `@inertiajs/vue3` and `@craftcms/cp` come from the control panel at runtime (its import map).
export default defineConfig({
    // Chunks load relative to the entry file: the build is published under public/vendor/…, not /build
    base: './',
    plugins: [
        laravel({
            input: ['resources/js/janitor.js'],
            publicDirectory: 'public',
            buildDirectory: 'build',
            hotFile: 'public/hot',
        }),
        vue({
            template: {
                compilerOptions: {
                    isCustomElement: (tag) => tag.startsWith('craft-'),
                },
            },
        }),
    ],
    build: {
        rollupOptions: {
            external: ['vue', '@inertiajs/vue3', '@craftcms/cp'],
        },
    },
});
