<script setup lang="ts">
import { useId } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import type { Field, Values } from './types'
import type { FieldErrors } from '../api/errors'

const props = defineProps<{
    fields: Field[]
    busy?: boolean
    errors?: FieldErrors
    submitLabel?: string
    cancelable?: boolean
}>()
const model = defineModel<Values>({ required: true })
const emit = defineEmits<{ submit: [Values]; cancel: [] }>()
const { t } = useI18n()
const prefix = useId()
const local = defineModel<FieldErrors>('localErrors', { default: () => ({}) })
const touched = new Set<string>()

function errorsFor(key: string) {
    return local.value[key] ?? (!touched.has(key) ? props.errors?.[key] : undefined)
}

function change(field: Field, event: Event) {
    const input = event.target as HTMLInputElement | HTMLSelectElement
    const raw = input.value
    let value: Values[string] = raw
    if (field.type === 'checkbox' && input instanceof HTMLInputElement) value = input.checked
    if (field.type === 'number' && raw !== '') value = Number(raw)
    if (field.type === 'select')
        value = field.options?.find((option) => String(option.value) === raw)?.value ?? ''
    model.value = { ...model.value, [field.key]: value }
    touched.add(field.key)
    delete local.value[field.key]
}

function submit() {
    local.value = {}
    for (const field of props.fields) {
        const value = model.value[field.key]
        const blank =
            value === undefined ||
            (typeof value === 'string' && !value.trim()) ||
            (field.type === 'checkbox' && value !== true)
        const error = field.required && blank ? t('common.required') : field.validate?.(value)
        if (error) local.value[field.key] = [error]
    }
    if (Object.keys(local.value).length) {
        const key = Object.keys(local.value)[0]
        document.getElementById(`${prefix}-${key}`)?.focus()
        return
    }
    touched.clear()
    emit('submit', { ...model.value })
}
</script>

<template>
    <form class="schema-form" novalidate @submit.prevent="submit">
        <fieldset :disabled="busy">
            <div
                v-for="field in fields"
                :key="field.key"
                class="field"
                :class="{ 'field-check': field.type === 'checkbox' }"
            >
                <label :for="`${prefix}-${field.key}`"
                    >{{ field.label }} <span v-if="field.required" aria-hidden="true">*</span></label
                >
                <select
                    v-if="field.type === 'select'"
                    :id="`${prefix}-${field.key}`"
                    :value="model[field.key] ?? ''"
                    :aria-required="field.required"
                    :aria-invalid="!!errorsFor(field.key)?.length"
                    :aria-describedby="
                        errorsFor(field.key)?.length ? `${prefix}-${field.key}-error` : undefined
                    "
                    @change="change(field, $event)"
                >
                    <option value="">{{ t(field.required ? 'common.choose' : 'common.all') }}</option>
                    <option
                        v-for="option in field.options"
                        :key="String(option.value)"
                        :value="String(option.value)"
                    >
                        {{ option.label }}
                    </option>
                </select>
                <input
                    v-else
                    :id="`${prefix}-${field.key}`"
                    :type="field.type"
                    :value="field.type === 'checkbox' ? undefined : (model[field.key] ?? '')"
                    :checked="field.type === 'checkbox' && model[field.key] === true"
                    :autocomplete="field.autocomplete"
                    :aria-required="field.required"
                    :aria-invalid="!!errorsFor(field.key)?.length"
                    :aria-describedby="
                        errorsFor(field.key)?.length ? `${prefix}-${field.key}-error` : undefined
                    "
                    @input="change(field, $event)"
                />
                <div
                    v-if="errorsFor(field.key)?.length"
                    :id="`${prefix}-${field.key}-error`"
                    class="field-error"
                    role="alert"
                >
                    <div v-for="message in errorsFor(field.key)" :key="message">{{ message }}</div>
                </div>
            </div>
        </fieldset>
        <slot />
        <div class="form-actions">
            <Button
                v-if="cancelable"
                type="button"
                severity="secondary"
                :label="t('common.cancel')"
                @click="$emit('cancel')"
            />
            <Button type="submit" :label="submitLabel ?? t('common.save')" :loading="busy" />
        </div>
    </form>
</template>
