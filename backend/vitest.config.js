import { fileURLToPath, URL } from 'node:url';
import { defineConfig } from 'vitest/config';

// Standalone Vitest config (kept separate from vite.config.js so tests don't
// pull in the Laravel/Tailwind build plugins). Still Vite-powered, so Vite-only
// syntax like `import.meta.glob` in the modules under test resolves, and resolve
// settings mirror vite.config.js for `@core` and `@openmes/ui` twin-platform files.
export default defineConfig({
    resolve: {
        extensions: ['.web.jsx', '.web.tsx', '.web.js', '.web.ts', '.mjs', '.js', '.mts', '.ts', '.jsx', '.tsx', '.json'],
        dedupe: ['react', 'react-dom', '@tanstack/react-table', 'lucide-react', '@dnd-kit/react'],
        alias: {
            '@core': fileURLToPath(new URL('./resources/js', import.meta.url)),
        },
    },
    test: {
        environment: 'node',
        include: ['resources/js/**/*.{test,spec}.{js,jsx}'],
        testTimeout: 15000,
        hookTimeout: 15000,
    },
});
