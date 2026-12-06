import { createApp } from 'vue'
import { createPinia } from 'pinia'
import PrimeVue from 'primevue/config'
import ToastService from 'primevue/toastservice'
import Aura from '@primeuix/themes/aura'
import { VueQueryPlugin } from '@tanstack/vue-query'
import App from './App.vue'
import { router } from './app/router'
import { queryClient } from './app/query'
import { i18n } from './app/i18n'
import './design/theme.css'

const app = createApp(App)
app.use(createPinia())
app.use(PrimeVue, { theme: { preset: Aura, options: { darkModeSelector: false } }, ripple: false })
app.use(ToastService)
app.use(VueQueryPlugin, { queryClient })
app.use(i18n)
app.use(router)
void router.isReady().then(() => app.mount('#app'))
