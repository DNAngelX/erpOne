<script setup lang="ts">
import { useI18n } from 'vue-i18n'
export type AuditEntry = { id: string; actor: string; action: string; time: string; requestId?: string }
defineProps<{ entries: AuditEntry[] }>()
const { t, locale } = useI18n()
function display(time: string) {
    const date = new Date(time)
    return Number.isNaN(date.valueOf())
        ? time
        : new Intl.DateTimeFormat(locale.value, {
              dateStyle: 'medium',
              timeStyle: 'short',
          }).format(date)
}
</script>

<template>
    <section class="audit">
        <h3>{{ t('common.audit') }}</h3>
        <p v-if="!entries.length">{{ t('common.empty') }}</p>
        <ol v-else>
            <li v-for="entry in entries" :key="entry.id">
                <div>
                    <strong>{{ entry.action }}</strong
                    ><span> · {{ entry.actor }}</span>
                </div>
                <time :datetime="entry.time">{{ display(entry.time) }}</time>
                <small v-if="entry.requestId">{{ t('common.requestId') }} · {{ entry.requestId }}</small>
            </li>
        </ol>
    </section>
</template>
