import { defineConfig, devices } from '@playwright/test'

export default defineConfig({
    testDir: './tests/e2e',
    use: { baseURL: 'http://127.0.0.1:4175', trace: 'retain-on-failure' },
    projects: [
        { name: 'desktop', use: { ...devices['Desktop Chrome'], viewport: { width: 1440, height: 1000 } } },
        { name: 'mobile', use: { ...devices['Pixel 7'] } },
    ],
    webServer: {
        command: 'npm run dev -- --host 127.0.0.1 --port 4175',
        url: 'http://127.0.0.1:4175',
        env: { VITE_ENABLE_COMPONENT_DEMO: 'true' },
        reuseExistingServer: false,
    },
})
