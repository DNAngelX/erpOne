<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import type { RowKey } from './types'

export type BatchOutcome = { succeeded: number; failures: { key: RowKey; reason: string }[] }
defineProps<{ result: BatchOutcome; retryable?: boolean }>()
defineEmits<{ retry: [RowKey[]]; dismiss: [] }>()
const { t } = useI18n()
</script>

<template>
    <div class="batch-result">
        <div role="status">
            <strong>{{
                t('common.batchOutcome', { succeeded: result.succeeded, failures: result.failures.length })
            }}</strong>
            <ul v-if="result.failures.length">
                <li v-for="failure in result.failures" :key="failure.key">
                    {{ failure.key }} · {{ failure.reason }}
                </li>
            </ul>
        </div>
        <Button
            v-if="retryable && result.failures.length"
            size="small"
            severity="secondary"
            :label="t('common.retry')"
            @click="
                $emit(
                    'retry',
                    result.failures.map((failure) => failure.key),
                )
            "
        />
        <Button size="small" text severity="secondary" :label="t('common.close')" @click="$emit('dismiss')" />
    </div>
</template>
