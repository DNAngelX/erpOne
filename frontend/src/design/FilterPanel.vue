<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import { readLocal, writeLocal } from '../app/preferences'
import type { Field, Values } from './types'
import SchemaForm from './SchemaForm.vue'

type SavedFilter = { name: string; values: Values }
const props = defineProps<{ fields: Field[]; storageKey?: string }>()
const filters = defineModel<Values>({ required: true })
const draft = ref<Values>({ ...filters.value })
const name = ref('')
const savedName = ref('')
const id = useId()
const { t } = useI18n()
const saved = ref<SavedFilter[]>([])
function validSaved(value: unknown): value is SavedFilter[] {
    return (
        Array.isArray(value) &&
        value.length <= 20 &&
        value.every(
            (item) =>
                item &&
                typeof item.name === 'string' &&
                item.name.length <= 80 &&
                item.values &&
                typeof item.values === 'object' &&
                !Array.isArray(item.values) &&
                Object.values(item.values).every((entry) =>
                    ['string', 'number', 'boolean'].includes(typeof entry),
                ),
        )
    )
}
watch(
    () => props.storageKey,
    (key) => {
        saved.value = key ? readLocal(`filters:${key}`, [], validSaved) : []
        savedName.value = ''
    },
    { immediate: true },
)
watch(filters, (values) => {
    draft.value = { ...values }
})
const active = computed(() => Object.values(filters.value).filter((value) => value !== '').length)
function apply(values: Values) {
    const next: Values = {}
    for (const { key } of props.fields) {
        const value = values[key]
        if (value !== '' && value !== undefined) next[key] = value
    }
    filters.value = next
}
function persist(next: SavedFilter[]) {
    if (props.storageKey) writeLocal(`filters:${props.storageKey}`, next)
    saved.value = next
}
function save() {
    const title = name.value.trim()
    if (!title) return
    persist(
        [
            { name: title, values: { ...filters.value } },
            ...saved.value.filter((item) => item.name !== title),
        ].slice(0, 20),
    )
    name.value = ''
    savedName.value = title
}
function load() {
    const item = saved.value.find((view) => view.name === savedName.value)
    if (item) apply(item.values)
}
function remove() {
    persist(saved.value.filter((item) => item.name !== savedName.value))
    savedName.value = ''
}
function reset() {
    apply({})
    savedName.value = ''
}
</script>

<template>
    <div class="filter-panel">
        <SchemaForm v-model="draft" :fields="fields" :submit-label="t('common.apply')" @submit="apply" />
        <Button
            v-if="active"
            text
            severity="secondary"
            :label="t('common.reset')"
            @click="reset"
        />
        <div v-if="storageKey" class="view-controls">
            <label :for="`${id}-saved`">{{ t('common.saved') }}</label>
            <div class="inline">
                <select :id="`${id}-saved`" v-model="savedName" @change="load">
                    <option value="">{{ t('common.saved') }}</option>
                    <option v-for="item in saved" :key="item.name" :value="item.name">{{ item.name }}</option>
                </select>
                <Button
                    type="button"
                    severity="secondary"
                    :label="t('common.remove')"
                    :disabled="!savedName"
                    @click="remove"
                />
            </div>
            <form class="inline" @submit.prevent="save">
                <label class="sr-only" :for="`${id}-name`">{{ t('common.savedName') }}</label>
                <input
                    :id="`${id}-name`"
                    v-model="name"
                    maxlength="80"
                    :placeholder="t('common.savedName')"
                />
                <Button
                    type="submit"
                    severity="secondary"
                    :label="t('common.saveView')"
                    :disabled="!name.trim()"
                />
            </form>
        </div>
    </div>
</template>
