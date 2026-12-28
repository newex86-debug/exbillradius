import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import react from '@vitejs/plugin-react';

export default defineConfig(({ command }) => ({
    base: command === 'build' ? './' : undefined,
    plugins: [laravel(['resources/js/app.jsx']), react()],
}));
