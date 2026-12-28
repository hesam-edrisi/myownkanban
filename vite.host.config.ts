import tailwindcss from '@tailwindcss/vite'
import react from '@vitejs/plugin-react'
import { defineConfig } from 'vite'

// Static build for a normal PHP host (no Cloudflare Worker).
// `bun run build:host` uses this config and copies host/ into dist-host/.
export default defineConfig({
  plugins: [react(), tailwindcss()],
  // `@/x` → `src/x` (root-relative, matches the tsconfig `paths`).
  resolve: { alias: [{ find: /^@\//, replacement: '/src/' }] },
  build: { outDir: 'dist-host', emptyOutDir: true },
})
