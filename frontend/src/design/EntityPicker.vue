<script setup lang="ts" generic="Entity">
import { computed, onScopeDispose, shallowRef, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import AsyncState from './AsyncState.vue'
import ActionDialog from './ActionDialog.vue'

const props = defineProps<{
    label: string
    entityLabel: (entity: Entity) => string
    entityKey: (entity: Entity) => string | number
    search: (term: string, signal: AbortSignal) => Promise<Entity[]>
}>()
const entity = defineModel<Entity | undefined>()
const { t } = useI18n()
const id = useId()
const open = ref(false)
const term = ref('')
const results = shallowRef<Entity[]>([])
const pending = ref(false)
const error = ref<unknown>()
const selectedLabel = computed(() => (entity.value ? props.entityLabel(entity.value) : props.label))
let controller: AbortController | undefined
let timer: ReturnType<typeof setTimeout> | undefined

function cancel() {
    clearTimeout(timer)
    controller?.abort()
}
async function load() {
    cancel()
    const request = new AbortController()
    controller = request
    pending.value = true
    error.value = undefined
    try {
        const found = await props.search(term.value.trim(), request.signal)
        if (!request.signal.aborted) results.value = found
    } catch (reason) {
        if (!request.signal.aborted) error.value = reason
    } finally {
        if (!request.signal.aborted) pending.value = false
    }
}
watch([open, term], ([visible]) => {
    cancel()
    if (visible) {
        pending.value = true
        timer = setTimeout(() => void load(), 180)
    }
})
onScopeDispose(cancel)
function choose(result: Entity) {
    entity.value = result
    open.value = false
}
</script>

<template>
    <Button
        type="button"
        severity="secondary"
        :label="selectedLabel"
        aria-haspopup="dialog"
        @click="open = true"
    />
    <ActionDialog v-model="open" :title="label">
        <div class="field">
            <label :for="id">{{ t('common.search') }}</label>
            <input :id="id" v-model="term" type="search" />
        </div>
        <AsyncState :pending="pending" :error="error" :empty="!results.length" can-retry @retry="load">
            <ul class="picker-list">
                <li v-for="result in results" :key="entityKey(result)">
                    <button
                        type="button"
                        @click="choose(result)"
                    >
                        {{ entityLabel(result) }}
                    </button>
                </li>
            </ul>
        </AsyncState>
    </ActionDialog>
</template>
