import { createRouter, createWebHistory } from 'vue-router'
import type { RouteRecordRaw } from 'vue-router'
import { useSession } from './session'

export const demoEnabled = import.meta.env.VITE_ENABLE_COMPONENT_DEMO === 'true'
const routes: RouteRecordRaw[] = [
    {
        path: '/',
        name: 'home',
        component: () => import('../features/account/HomePage.vue'),
        meta: { auth: true, label: 'app.home' },
    },
    {
        path: '/login',
        name: 'login',
        component: () => import('../features/account/LoginPage.vue'),
        meta: { label: 'app.login' },
    },
    {
        path: '/settings/units',
        name: 'units',
        props: { section: 'units' },
        component: () => import('../features/settings/NativeSettings.vue'),
        meta: { auth: true, label: 'app.units' },
    },
    {
        path: '/settings/currencies',
        name: 'currencies',
        props: { section: 'currencies' },
        component: () => import('../features/settings/NativeSettings.vue'),
        meta: { auth: true, label: 'app.currencies' },
    },
    {
        path: '/settings/roles',
        name: 'roles',
        props: { section: 'roles' },
        component: () => import('../features/settings/NativeSettings.vue'),
        meta: { auth: true, label: 'app.roles' },
    },
]
if (import.meta.env.VITE_ENABLE_COMPONENT_DEMO === 'true') {
    routes.push({
        path: '/design-system',
        name: 'demo',
        component: () => import('../features/demo/DemoPage.vue'),
        meta: { label: 'app.design' },
    })
}
routes.push({ path: '/:pathMatch(.*)*', name: 'not-found', component: () => import('./NotFound.vue') })

export const router = createRouter({
    history: createWebHistory(),
    routes,
    scrollBehavior: (to, from, saved) => saved ?? (to.path === from.path ? undefined : { top: 0 }),
})
router.beforeEach((to) => {
    const identity = useSession().identity
    if (to.meta.auth && !identity) return { name: 'login', query: { next: to.fullPath } }
    if (to.name === 'login' && identity) return { name: 'home' }
})
