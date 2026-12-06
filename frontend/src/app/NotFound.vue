<script setup lang="ts">
import { useI18n } from 'vue-i18n'
const { t } = useI18n()
</script>
<template>
    <section class="page page-heading">
        <h1>{{ t('app.notFound') }}</h1>
        <RouterLink :to="{ name: 'home' }">{{ t('app.home') }}</RouterLink>
    </section>
</template>
