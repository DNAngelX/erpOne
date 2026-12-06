<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import AsyncState from './AsyncState.vue'
import ActionDialog from './ActionDialog.vue'

export type JobInput =
    { kind: 'import'; file: File } | { kind: 'export'; format: string; selectedOnly: boolean }
const props = defineProps<{
    kind: 'import' | 'export'
    description: string
    formats: string[]
    maxBytes?: number
    hasSelection?: boolean
    run: (input: JobInput) => Promise<void>
}>()
const open = defineModel<boolean>({ required: true })
const { t } = useI18n()
const id = useId()
const file = ref<File>()
const format = ref('')
const selectedOnly = ref(false)
const busy = ref(false)
const error = ref<unknown>()
const invalid = ref('')
const title = computed(() => t(`common.${props.kind}`))

watch(open, (visible) => {
    if (visible) {
        file.value = undefined
        format.value = props.formats[0] ?? ''
        selectedOnly.value = false
        invalid.value = ''
        error.value = undefined
    }
})
async function submit() {
    if (busy.value) return
    invalid.value = ''
    error.value = undefined
    let input: JobInput
    if (props.kind === 'import') {
        const selected = file.value
        if (!selected) {
            invalid.value = t('common.fileRequired')
            return
        }
        if (!props.formats.some((value) => selected.name.toLowerCase().endsWith(`.${value.toLowerCase()}`))) {
            invalid.value = t('common.typeRequired')
            return
        }
        if (props.maxBytes && selected.size > props.maxBytes) {
            invalid.value = t('common.fileTooLarge')
            return
        }
        input = { kind: 'import', file: selected }
    } else {
        if (!props.formats.includes(format.value)) {
            invalid.value = t('common.typeRequired')
            return
        }
        input = {
            kind: 'export',
            format: format.value,
            selectedOnly: props.hasSelection === true && selectedOnly.value,
        }
    }
    busy.value = true
    try {
        await props.run(input)
        open.value = false
    } catch (reason) {
        error.value = reason
    } finally {
        busy.value = false
    }
}
function selectFile(event: Event) {
    file.value = (event.target as HTMLInputElement).files?.[0]
    invalid.value = ''
}
</script>

<template>
    <ActionDialog v-model="open" :title="title" :closable="!busy" :close-on-escape="!busy">
        <p>{{ description }}</p>
        <form class="schema-form" @submit.prevent="submit">
            <fieldset :disabled="busy">
                <div v-if="kind === 'import'" class="field">
                    <label :for="`${id}-file`">{{ t('common.file') }}</label>
                    <input
                        :id="`${id}-file`"
                        type="file"
                        :accept="formats.map((extension) => '.' + extension).join(',')"
                        :aria-invalid="!!invalid"
                        :aria-describedby="invalid ? `${id}-error` : undefined"
                        @change="selectFile"
                    />
                </div>
                <div v-else class="field">
                    <label :for="`${id}-format`">{{ t('common.format') }}</label>
                    <select :id="`${id}-format`" v-model="format">
                        <option v-for="item in formats" :key="item" :value="item">
                            {{ item.toUpperCase() }}
                        </option>
                    </select>
                    <label v-if="hasSelection" class="inline"
                        ><input v-model="selectedOnly" type="checkbox" />{{
                            t('common.selectionOnly')
                        }}</label
                    >
                </div>
            </fieldset>
            <p v-if="invalid" :id="`${id}-error`" class="field-error" role="alert">{{ invalid }}</p>
            <AsyncState v-if="error" :error="error" />
            <div class="form-actions">
                <Button
                    type="button"
                    severity="secondary"
                    :label="t('common.cancel')"
                    :disabled="busy"
                    @click="open = false"
                />
                <Button type="submit" :label="title" :loading="busy" />
            </div>
        </form>
    </ActionDialog>
</template>
