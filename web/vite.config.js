import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/js/app.js',
                // Storefront (P14): the design from storefront/index.html, plain CSS without Tailwind.
                'resources/css/storefront.css',
                'resources/js/storefront.js',
                // The WHOIS lookup (P70), on its own page only.
                'resources/js/whois.js',
                // The admin's theme (P45): Filament's, built with Tailwind, in Northname's type.
                'resources/css/filament/admin/theme.css',
            ],
            refresh: true,
            // Fonts are downloaded at build time and served from our own server: no requests to font CDNs from
            // visitors' browsers (privacy).
            fonts: [
                bunny('Instrument Sans', {
                    weights: [400, 500, 600],
                }),
                bunny('Familjen Grotesk', {
                    weights: [500, 600, 700],
                }),
                bunny('Hanken Grotesk', {
                    weights: [400, 500, 600],
                }),
                bunny('IBM Plex Mono', {
                    weights: [400, 500],
                }),
            ],
        }),
        tailwindcss(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
