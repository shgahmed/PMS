import vue from '@vitejs/plugin-vue';
import autoprefixer from 'autoprefixer';
import laravel from 'laravel-vite-plugin';
import path from 'path';
import tailwindcss from 'tailwindcss';
import { defineConfig, loadEnv } from 'vite';

export default defineConfig(({ mode }) => {
    const env = loadEnv(mode, process.cwd(), '');
    let lanHost = '';

    try {
        const hostname = new URL(env.APP_URL || 'http://127.0.0.1').hostname;
        if (hostname && !['127.0.0.1', 'localhost', '::1'].includes(hostname)) {
            lanHost = hostname;
        }
    } catch {
        lanHost = '';
    }

    return {
        plugins: [
            laravel({
                input: ['resources/js/app.ts'],
                refresh: true,
            }),
            vue({
                template: {
                    transformAssetUrls: {
                        base: null,
                        includeAbsolute: false,
                    },
                },
            }),
        ],
        resolve: {
            alias: {
                '@': path.resolve(__dirname, './resources/js'),
            },
        },
        css: {
            postcss: {
                plugins: [tailwindcss, autoprefixer],
            },
        },
        // APP_URL is a LAN address: phones and other PCs must reach Vite too, not only localhost.
        server: lanHost
            ? {
                  host: '0.0.0.0',
                  port: 5173,
                  strictPort: true,
                  cors: true,
                  hmr: {
                      host: lanHost,
                  },
              }
            : undefined,
    };
});
