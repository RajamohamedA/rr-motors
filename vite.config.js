import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import react from '@vitejs/plugin-react';

/*
| Asset base URL comes from ASSET_URL in .env at build time
| (laravel-vite-plugin default: "<ASSET_URL>/build/").
| Hosting with /public in the URL? Set ASSET_URL=https://your-domain/public
| in that server's .env before `npm run build` — do not hard-code `base` here.
*/
export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/js/app.js',
                'resources/js/react-app.jsx',
            ],
            refresh: true,
        }),

        react(),
    ],
});