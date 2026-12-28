import {defineConfig} from 'vite'
import react from '@vitejs/plugin-react'

export default defineConfig({
  base: './',
  plugins: [react()],
  build: {
    outDir: '../assets/build',
    emptyOutDir: true,
    rollupOptions: {
      input: 'frontend/main.tsx',
      output: {
        entryFileNames: 'app.js',
        assetFileNames: file => file.name?.endsWith('.css') ? 'app.css' : '[name]-[hash][extname]',
      }
    }
  }
})
