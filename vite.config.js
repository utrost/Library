import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import packageInfo from './package.json' with { type: 'json' }

export default defineConfig({
  plugins: [vue()],
  define: {
    appName: JSON.stringify('library'),
    appVersion: JSON.stringify(packageInfo.version),
    'process.env.NODE_ENV': JSON.stringify('production'),
    'process.env': '{}',
  },
  build: {
    outDir: 'build/vue',
    emptyOutDir: false,
    sourcemap: false,
    lib: {
      entry: 'src/main.js',
      formats: ['es'],
      fileName: () => 'library-main.mjs',
    },
    cssMinify: 'esbuild',
    rolldownOptions: {
      output: {
        // Keep Nextcloud's injected app identity in the distributable module.
        minify: { compress: { unused: false } },
        entryFileNames: 'library-main.mjs',
        chunkFileNames: 'library-[name]-[hash].chunk.mjs',
        assetFileNames: (assetInfo) => {
          if (assetInfo.name?.endsWith('.css')) {
            return 'library-vue.css'
          }
          return 'library-[name]-[hash][extname]'
        },
      },
    },
  },
  test: {
    maxWorkers: 2,
    include: ['src/**/*.test.js'],
    exclude: ['dist/**', 'build/**', 'node_modules/**'],
    environment: 'happy-dom',
    css: true,
    server: {
      deps: {
        inline: ['@nextcloud/vue'],
      },
    },
  },
})
