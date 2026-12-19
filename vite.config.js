import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import packageInfo from './package.json'

export default defineConfig({
  plugins: [vue({ features: {
    // Keep Vue's full 32-bit scope ID in a shorter CSS attribute.
    componentIdGenerator(path, source, production, hash) {
      return Number.parseInt(hash(path + (production ? source : '')), 16).toString(36)
    },
  } })],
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
    minify: 'terser',
    terserOptions: { ecma: 2020, compress: { passes: 3 } },
    lib: {
      entry: 'src/main.js',
      formats: ['es'],
      fileName: () => 'library-main.mjs',
    },
    rollupOptions: {
      output: {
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
