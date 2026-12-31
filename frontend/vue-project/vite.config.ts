import { fileURLToPath, URL } from 'node:url'

import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
// import vueDevTools from 'vite-plugin-vue-devtools' // <-- comment out

// https://vite.dev/config/
export default defineConfig(({ command, mode }) => ({
  define: {
    'process.env.NODE_ENV': JSON.stringify(process.env.NODE_ENV),
  },
  plugins: [
    vue(),
    // vueDevTools(), 
  ],
  resolve: {
    alias: {
      '@': fileURLToPath(new URL('./src', import.meta.url))
    },
  },
  server: {
    proxy: {
      '/api': process.env.DEV_API || 'http://localhost:8001',
      '/storage': process.env.DEV_API || 'http://localhost:8001',
      '/broadcasting': process.env.DEV_API || 'http://localhost:8001',
      '/app/': {
        target: process.env.DEV_REVERB || 'ws://localhost:8081',
        ws: true,
      },
    }
  }
}))
