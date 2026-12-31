import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));

// Builds the admin SPA into ../assets/ui (committed, so hosting needs no Node).
export default defineConfig({
  plugins: [react()],
  build: {
    outDir: path.resolve(here, '../assets/ui'),
    emptyOutDir: true,
    manifest: true,
    target: 'es2020',
    rollupOptions: {
      input: path.resolve(here, 'src/main.jsx'),
      output: {
        entryFileNames: 'app.[hash].js',
        chunkFileNames: 'chunk.[hash].js',
        assetFileNames: 'app.[hash][extname]',
      },
    },
  },
});
