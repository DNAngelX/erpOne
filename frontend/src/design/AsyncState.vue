<script setup lang="ts">
import Button from 'primevue/button'
import ProgressSpinner from 'primevue/progressspinner'
import { useI18n } from 'vue-i18n'
import { asApiError, errorKey } from '../api/errors'

defineProps<{ pending?: boolean; error?: unknown; empty?: boolean; canRetry?: boolean }>()
defineEmits<{ retry: [] }>()
const { t } = useI18n()
</script>

<template>
    <div v-if="pending" class="surface empty-state" role="status">
        <ProgressSpinner style="width: 25px; height: 25px" aria-hidden="true" />
        {{ t('common.loading') }}
    </div>
    <div v-else-if="error" class="surface empty-state">
        <div role="alert">
            <strong>{{ t(errorKey(error)) }}</strong>
            <p v-if="asApiError(error).requestId">
                {{ t('common.requestId') }} · {{ asApiError(error).requestId }}
            </p>
        </div>
        <Button
            v-if="canRetry && ![401, 403, 422].includes(asApiError(error).status)"
            severity="secondary"
            :label="t('common.retry')"
            @click="$emit('retry')"
        />
    </div>
    <div v-else-if="empty" class="surface empty-state">{{ t('common.empty') }}</div>
    <slot v-else />
</template>
