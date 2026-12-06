<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, RouterView, useRoute, useRouter } from 'vue-router'
import {
    Boxes,
    ChevronDown,
    CircleUserRound,
    Grid2X2,
    Layers3,
    LogOut,
    Menu,
    Palette,
    PanelTop,
    Ruler,
    ShieldCheck,
    X,
} from '@lucide/vue'
import Button from 'primevue/button'
import Toast from 'primevue/toast'
import ActionDialog from './design/ActionDialog.vue'
import { useSession } from './app/session'
import { usePreferences } from './app/preferences'
import { demoEnabled } from './app/router'
import { useToast } from 'primevue/usetoast'

const { t, locale } = useI18n()
const session = useSession()
const preferences = usePreferences()
const toast = useToast()
const route = useRoute()
const router = useRouter()
const navigationOpen = ref(false)
const displayOpen = ref(false)
const links = computed(() => [
    ...(session.identity ? [{ name: 'home', icon: Grid2X2, label: 'app.home' }] : []),
    ...(demoEnabled ? [{ name: 'demo', icon: Palette, label: 'demo.title' }] : []),
])
const masterData = [
    { name: 'units', icon: Ruler, label: 'app.units' },
    { name: 'currencies', icon: Layers3, label: 'app.currencies' },
    { name: 'roles', icon: ShieldCheck, label: 'app.roles' },
]
watch(
    () => preferences.locale,
    (value) => {
        locale.value = value
        document.documentElement.lang = value
    },
    { immediate: true },
)
watch(
    [() => route.fullPath, locale],
    ([path], previous) => {
        document.title = route.meta.label ? `${t(String(route.meta.label))} · erpOne` : 'erpOne'
        if (path !== previous?.[0]) {
            navigationOpen.value = false
            void nextTick(() => document.getElementById('main-content')?.focus({ preventScroll: true }))
        }
    },
    { immediate: true },
)
watch(
    () => session.identity,
    (identity, prior) => {
        if (!identity && prior) {
            toast.removeAllGroups()
            if (route.meta.auth)
                void router.replace({ name: 'login', query: { next: route.fullPath, expired: '1' } })
        }
    },
    { flush: 'sync' },
)
async function logout() {
    const result = session.signOut()
    await router.replace({ name: 'login' })
    try {
        await result
    } catch {
        toast.add({ severity: 'warn', summary: t('account.logoutWarning'), life: 7000 })
    }
}
</script>

<template>
    <a class="skip-link" href="#main-content">{{ t('app.skip') }}</a>
    <div class="layout" :data-density="preferences.density">
        <aside id="main-navigation" class="sidebar" :class="{ 'sidebar-open': navigationOpen }">
            <RouterLink
                class="brand"
                :to="{ name: demoEnabled && !session.identity ? 'demo' : 'home' }"
                aria-label="erpOne"
            >
                <span class="brand-mark"><Boxes :size="24" :stroke-width="1.8" aria-hidden="true" /></span>
                <span>erp<span class="brand-accent">One</span></span>
            </RouterLink>
            <nav :aria-label="t('app.menu')">
                <div v-if="links.length" class="nav-group">
                    <div class="nav-label">{{ t('app.workspace') }}</div>
                    <RouterLink v-for="link in links" :key="link.name" :to="{ name: link.name }">
                        <component :is="link.icon" :size="17" aria-hidden="true" /><span>{{
                            t(link.label)
                        }}</span>
                    </RouterLink>
                </div>
                <div v-if="session.identity" class="nav-group">
                    <div class="nav-label">{{ t('app.settings') }}</div>
                    <RouterLink v-for="link in masterData" :key="link.name" :to="{ name: link.name }">
                        <component :is="link.icon" :size="17" aria-hidden="true" /><span>{{
                            t(link.label)
                        }}</span>
                    </RouterLink>
                </div>
            </nav>
            <div v-if="session.identity" class="sidebar-footer">
                <LogOut :size="16" aria-hidden="true" /><button type="button" @click="logout">
                    {{ t('app.logout') }}
                </button>
            </div>
        </aside>
        <div class="workspace">
            <header class="topbar">
                <Button
                    class="mobile-nav"
                    text
                    severity="secondary"
                    :aria-label="t('app.menu')"
                    aria-controls="main-navigation"
                    :aria-expanded="navigationOpen"
                    @click="navigationOpen = !navigationOpen"
                >
                    <component :is="navigationOpen ? X : Menu" :size="20" />
                </Button>
                <div class="breadcrumb">
                    <PanelTop :size="17" aria-hidden="true" /> <span>{{ t('app.workspace') }}</span>
                    <template v-if="route.meta.label"
                        ><span class="breadcrumb-divider">/</span
                        ><strong>{{ t(String(route.meta.label)) }}</strong></template
                    >
                </div>
                <div class="topbar-end">
                    <RouterLink
                        v-if="!session.identity && route.name !== 'login'"
                        :to="{ name: 'login' }"
                        class="top-login"
                        ><CircleUserRound :size="17" aria-hidden="true" />{{ t('app.login') }}</RouterLink
                    >
                    <Button
                        type="button"
                        text
                        severity="secondary"
                        class="display-button"
                        @click="displayOpen = true"
                        >{{ t('app.preferences') }} <ChevronDown :size="14" aria-hidden="true"
                    /></Button>
                </div>
            </header>
            <main id="main-content" tabindex="-1"><RouterView /></main>
        </div>
        <Toast position="bottom-right" />
        <ActionDialog v-model="displayOpen" :title="t('app.preferences')">
            <div class="preferences">
                <label for="locale">{{ t('account.language') }}</label>
                <select id="locale" v-model="preferences.locale">
                    <option value="de">Deutsch</option>
                    <option value="en">English</option>
                </select>
                <label for="density">{{ t('account.density') }}</label>
                <select id="density" v-model="preferences.density">
                    <option value="compact">{{ t('account.compact') }}</option>
                    <option value="comfortable">{{ t('account.comfortable') }}</option>
                </select>
            </div>
        </ActionDialog>
    </div>
</template>
