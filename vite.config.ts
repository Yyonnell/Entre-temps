import react from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { defineConfig } from 'vite';

export default defineConfig({
  plugins: [
    laravel({
      // Deux points d'entrée séparés : le bundle invité ne contient aucun code d'administration.
      input: [
        'resources/css/base.css',
        'resources/ts/guest/main.tsx',
        'resources/ts/admin/main.tsx',
        'resources/ts/admin/passkey-auth.ts',
        'resources/images/marque/logo-principal-F.svg',
        'resources/images/marque/icone-application.svg',
      ],
      refresh: true,
    }),
    react(),
  ],
  build: {
    sourcemap: false,
    // Les SVG de marque restent des fichiers (pas de data: URI) pour la CSP et le cache.
    assetsInlineLimit: 0,
  },
  server: {
    watch: { ignored: ['**/storage/framework/views/**'] },
  },
});
