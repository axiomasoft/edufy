import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

export default defineConfig({
    plugins: [laravel({
        input: ['apps/student/resources/css/auth.css', 'apps/student/resources/js/auth.js'],
        publicDirectory: 'apps/student/public',
        hotFile: 'apps/student/public/hot',
        refresh: false,
    })],
    build: { outDir: 'apps/student/public/build', emptyOutDir: true },
});
