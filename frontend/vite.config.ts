import { defineConfig, loadEnv } from 'vite'
import vue from '@vitejs/plugin-vue'

export default defineConfig(({ mode }) => {
    const env = loadEnv(mode, process.cwd(), '')
    const proxy = { '/api/v1': { target: env.ERP_API_TARGET || 'http://127.0.0.1:8080', changeOrigin: true } }
    const allowedHosts = ['erp-frontend.66inicorns.de']
    return {
        plugins: [vue()],
        server: { proxy, allowedHosts, strictPort: true },
        preview: { proxy, allowedHosts, strictPort: true },
        build: {
            rolldownOptions: {
                output: {
                    codeSplitting: {
                        groups: [
                            { name: 'primevue', test: /node_modules\/(?:primevue|@primevue|@primeuix)\// },
                        ],
                    },
                },
            },
        },
    }
})
