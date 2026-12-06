<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
defineProps<{ count: number }>()
defineEmits<{ clear: [] }>()
const { t } = useI18n()
</script>

<template>
    <div v-if="count" class="batch-bar">
        <strong role="status">{{ t('common.selection', { count }) }}</strong>
        <slot />
        <Button
            type="button"
            text
            severity="secondary"
            :label="t('common.clearSelection')"
            @click="$emit('clear')"
        />
    </div>
</template>
