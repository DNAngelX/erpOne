<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { useSession } from '../../app/session'
const { t } = useI18n()
const session = useSession()
</script>

<template>
    <div class="page">
        <header class="page-heading">
            <h1>{{ t('account.overview') }}</h1>
            <p>{{ t('account.intro') }}</p>
        </header>
        <section class="surface card-body">
            <h2>{{ t('account.welcome') }}</h2>
            <p>
                {{ t('app.tenant') }} · <span class="mono">{{ session.tenantId }}</span>
            </p>
        </section>
    </div>
</template>
