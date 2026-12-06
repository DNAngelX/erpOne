<script setup lang="ts" generic="Row">
import { computed, useId, useTemplateRef } from 'vue'
import { useI18n } from 'vue-i18n'
import Menu from 'primevue/menu'
import { Ellipsis } from '@lucide/vue'
import { can } from '../app/permissions'
import type { Action } from './types'

const props = defineProps<{
    row: Row
    actions: Action<Row>[]
    grants?: ReadonlySet<string>
    label?: string
}>()
const menu = useTemplateRef('menu')
const trigger = useTemplateRef<HTMLButtonElement>('trigger')
const id = useId()
const { t } = useI18n()
const items = computed(() =>
    props.actions
        .filter((action) => !action.permission || can(props.grants, action.permission))
        .map((action) => ({
            key: action.id,
            label: action.label,
            disabled: action.disabled?.(props.row),
            command: () => {
                trigger.value?.focus({ preventScroll: true })
                action.run(props.row)
            },
        })),
)
</script>

<template>
    <template v-if="items.length">
        <button
            ref="trigger"
            type="button"
            class="action-menu-trigger"
            :aria-label="label ?? t('common.actions')"
            aria-haspopup="menu"
            :aria-controls="id"
            @click="menu?.toggle($event)"
            @contextmenu.prevent="menu?.toggle($event)"
        >
            <Ellipsis :size="17" aria-hidden="true" />
        </button>
        <Menu :id="id" ref="menu" popup :model="items" />
    </template>
</template>
