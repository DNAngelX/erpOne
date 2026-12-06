<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { KeyRound } from '@lucide/vue'
import { asApiError, errorKey } from '../../api/errors'
import type { ApiError } from '../../api/errors'
import SchemaForm from '../../design/SchemaForm.vue'
import type { Field, Values } from '../../design/types'
import { useSession } from '../../app/session'

const { t } = useI18n()
const session = useSession()
const router = useRouter()
const route = useRoute()
const form = ref<Values>({})
const busy = ref(false)
const failure = ref<ApiError>()
const tenantPattern = /^[0-7][0-9A-HJKMNP-TV-Z]{25}$/i
const fields = computed<Field[]>(() => [
    {
        key: 'email',
        label: t('account.email'),
        type: 'email',
        required: true,
        autocomplete: 'username',
        validate: (v) =>
            typeof v === 'string' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v.trim())
                ? t('common.invalid')
                : undefined,
    },
    {
        key: 'password',
        label: t('account.password'),
        type: 'password',
        required: true,
        autocomplete: 'current-password',
    },
    {
        key: 'tenant_id',
        label: t('account.tenant'),
        type: 'text',
        required: true,
        autocomplete: 'off',
        validate: (v) =>
            typeof v === 'string' && !tenantPattern.test(v.trim()) ? t('common.invalid') : undefined,
    },
])

async function submit(values: Values) {
    if (busy.value) return
    busy.value = true
    failure.value = undefined
    try {
        await session.signIn({
            email: String(values.email).trim(),
            password: String(values.password),
            tenant_id: String(values.tenant_id).trim().toLowerCase(),
        })
        const target = typeof route.query.next === 'string' ? route.query.next : ''
        const resolved =
            target.startsWith('/') && !target.startsWith('//') && !target.includes('\\')
                ? router.resolve(target)
                : undefined
        await router.replace(resolved?.meta.auth ? resolved.fullPath : { name: 'home' })
    } catch (error) {
        failure.value = asApiError(error)
    } finally {
        form.value = { ...form.value, password: '' }
        busy.value = false
    }
}
</script>

<template>
    <div class="page account-page">
        <section class="surface account-card">
            <div class="login-icon"><KeyRound :size="21" aria-hidden="true" /></div>
            <h1>{{ t('account.title') }}</h1>
            <p>{{ t('account.subtitle') }}</p>
            <p v-if="route.query.expired" class="callout" role="status">{{ t('app.sessionLost') }}</p>
            <SchemaForm
                v-model="form"
                :fields="fields"
                :busy="busy"
                :errors="failure?.fields"
                :submit-label="t('app.login')"
                @submit="submit"
            >
                <p v-if="failure" class="field-error" role="alert">
                    {{ t(errorKey(failure)) }}
                    <small v-if="failure.requestId"
                        >{{ t('common.requestId') }} · {{ failure.requestId }}</small
                    >
                </p>
            </SchemaForm>
        </section>
    </div>
</template>
