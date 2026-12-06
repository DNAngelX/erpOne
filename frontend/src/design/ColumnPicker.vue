<script setup lang="ts">
import { computed, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import { ArrowDown, ArrowUp } from '@lucide/vue'
import { readLocal, writeLocal } from '../app/preferences'

const props = defineProps<{ columns: { key: string; label: string }[]; storageKey: string }>()
const hidden = defineModel<string[]>({ required: true })
const order = defineModel<string[]>('order', { required: true })
const { t } = useI18n()
const arrangement = computed(() => {
    const priority = new Map(order.value.map((key, index) => [key, index]))
    return [...props.columns].sort(
        (a, b) => (priority.get(a.key) ?? Infinity) - (priority.get(b.key) ?? Infinity),
    )
})

function stringArray(data: unknown): data is string[] {
    return Array.isArray(data) && data.every((value) => typeof value === 'string')
}
watch(
    () => props.storageKey,
    (key) => {
        const keys = props.columns.map((column) => column.key)
        const [first, ...others] = keys
        hidden.value = readLocal(`columns:${key}`, [], stringArray).filter((value) => others.includes(value))
        const stored = readLocal(`column-order:${key}`, [], stringArray)
        order.value = [
            ...new Set([first, ...stored.filter((value) => others.includes(value)), ...others]),
        ].filter((value): value is string => value !== undefined)
    },
    { immediate: true },
)
watch(hidden, (value) => writeLocal(`columns:${props.storageKey}`, value))
watch(order, (value) => writeLocal(`column-order:${props.storageKey}`, value))

function move(index: number, offset: number) {
    const next = arrangement.value.map((column) => column.key)
    const current = next[index]
    const target = next[index + offset]
    if (index < 1 || index + offset < 1 || current === undefined || target === undefined) return
    next[index] = target
    next[index + offset] = current
    order.value = next
}
</script>

<template>
    <fieldset class="column-picker">
        <legend>{{ t('common.columns') }}</legend>
        <div v-for="(column, index) in arrangement" :key="column.key" class="column-control">
            <label class="inline">
                <input
                    type="checkbox"
                    :checked="!hidden.includes(column.key)"
                    :disabled="index === 0"
                    @change="
                        hidden = ($event.target as HTMLInputElement).checked
                            ? hidden.filter((key) => key !== column.key)
                            : [...hidden, column.key]
                    "
                />
                <span>{{ column.label }}</span>
            </label>
            <div v-if="index > 0" class="inline">
                <Button
                    type="button"
                    text
                    severity="secondary"
                    size="small"
                    :disabled="index < 2"
                    :aria-label="t('common.moveUp', { name: column.label })"
                    @click="move(index, -1)"
                    ><ArrowUp :size="14"
                /></Button>
                <Button
                    type="button"
                    text
                    severity="secondary"
                    size="small"
                    :disabled="index >= arrangement.length - 1"
                    :aria-label="t('common.moveDown', { name: column.label })"
                    @click="move(index, 1)"
                    ><ArrowDown :size="14"
                /></Button>
            </div>
        </div>
    </fieldset>
</template>
