<script setup lang="ts" generic="Row">
import { computed, nextTick, ref, useId, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import { ArrowDown, ArrowUp, ArrowUpDown, ChevronLeft, ChevronRight } from '@lucide/vue'
import type { Column, RowKey, Sort } from './types'
import { ApiError, errorKey } from '../api/errors'

const props = defineProps<{
    label: string
    rows: Row[]
    columns: Column<Row>[]
    rowKey: (row: Row) => RowKey
    page: number
    pageSize: number
    total: number
    lastPage: number
    sort?: Sort
    selectable?: boolean
    busy?: boolean
    actions?: boolean
    filtered?: boolean
    editable?: boolean
    saveCell?: (row: Row, column: Column<Row>, value: string) => Promise<void>
}>()
const selected = defineModel<RowKey[]>('selected', { default: () => [] })
const emit = defineEmits<{ page: [number]; size: [number]; sort: [Sort] }>()
const { t } = useI18n()
const sizeId = useId()
const table = useTemplateRef('table')
const selectedSet = computed(() => new Set(selected.value))
const checked = computed(
    () => props.rows.length > 0 && props.rows.every((row) => selectedSet.value.has(props.rowKey(row))),
)
const mixed = computed(
    () => !checked.value && props.rows.some((row) => selectedSet.value.has(props.rowKey(row))),
)
const edit = ref<{ key: RowKey; column: string; value: string }>()
const error = ref('')
const saving = ref(false)
const input = useTemplateRef<HTMLInputElement[]>('editor')
let previous: HTMLElement | null = null

function toggle(rows: Row[], value: boolean) {
    const next = new Set(selected.value)
    for (const row of rows) {
        const key = props.rowKey(row)
        if (value) next.add(key)
        else next.delete(key)
    }
    selected.value = [...next]
}

watch(
    () => [props.rows, props.columns],
    () => {
        if (
            edit.value &&
            (!props.rows.some((row) => props.rowKey(row) === edit.value?.key) ||
                !props.columns.some((column) => column.key === edit.value?.column))
        )
            finish()
    },
)

async function start(row: Row, column: Column<Row>, event: MouseEvent) {
    if (saving.value) return
    previous = event.currentTarget as HTMLElement
    error.value = ''
    edit.value = { key: props.rowKey(row), column: column.key, value: String(column.value(row)) }
    await nextTick()
    input.value?.[0]?.focus()
    input.value?.[0]?.select()
}

function finish() {
    const restore = previous
    edit.value = undefined
    error.value = ''
    previous = null
    void nextTick(() =>
        (restore?.isConnected
            ? restore
            : table.value?.querySelector<HTMLElement>('[data-cell-editor]')
        )?.focus(),
    )
}

async function commit(row: Row, column: Column<Row>) {
    if (!edit.value || saving.value || !props.saveCell) return
    if (column.required && !edit.value.value.trim()) {
        error.value = t('common.required')
        return
    }
    saving.value = true
    try {
        await props.saveCell(row, column, edit.value.value)
        finish()
    } catch (reason) {
        error.value =
            reason instanceof ApiError
                ? (reason.fields[column.key]?.[0] ?? t(errorKey(reason)))
                : t(errorKey(reason))
    } finally {
        saving.value = false
    }
}
</script>

<template>
    <div class="table-shell" :aria-busy="busy">
        <div class="table-scroll" tabindex="0" role="region" :aria-label="label">
            <table ref="table" class="data-grid" :aria-label="label">
                <thead>
                    <tr>
                        <th v-if="selectable" scope="col" class="select-cell">
                            <input
                                type="checkbox"
                                :aria-label="t('common.selectPage')"
                                :checked="checked"
                                :indeterminate="mixed"
                                :disabled="!rows.length || busy"
                                @change="toggle(rows, ($event.target as HTMLInputElement).checked)"
                            />
                        </th>
                        <th
                            v-for="column in columns"
                            :key="column.key"
                            scope="col"
                            :class="{ numeric: column.align === 'right' }"
                            :aria-sort="
                                sort?.key === column.key
                                    ? sort.direction === 'asc'
                                        ? 'ascending'
                                        : 'descending'
                                    : undefined
                            "
                        >
                            <button
                                v-if="column.sortable"
                                type="button"
                                class="sort-button"
                                :aria-label="t('common.sort', { column: column.label })"
                                @click="
                                    emit('sort', {
                                        key: column.key,
                                        direction:
                                            sort?.key === column.key && sort.direction === 'asc'
                                                ? 'desc'
                                                : 'asc',
                                    })
                                "
                            >
                                {{ column.label }}
                                <component
                                    :is="
                                        sort?.key === column.key
                                            ? sort.direction === 'asc'
                                                ? ArrowUp
                                                : ArrowDown
                                            : ArrowUpDown
                                    "
                                    :size="13"
                                    aria-hidden="true"
                                />
                            </button>
                            <span v-else>{{ column.label }}</span>
                        </th>
                        <th v-if="actions" scope="col" class="action-cell">
                            <span class="sr-only">{{ t('common.actions') }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in rows" :key="rowKey(row)" :data-selected="selectedSet.has(rowKey(row))">
                        <td v-if="selectable" class="select-cell">
                            <input
                                type="checkbox"
                                :aria-label="
                                    t('common.selectRow', { name: columns[0]?.value(row) ?? rowKey(row) })
                                "
                                :checked="selectedSet.has(rowKey(row))"
                                :disabled="busy"
                                @change="toggle([row], ($event.target as HTMLInputElement).checked)"
                            />
                        </td>
                        <td
                            v-for="column in columns"
                            :key="column.key"
                            :class="{ numeric: column.align === 'right' }"
                        >
                            <form
                                v-if="edit && edit.key === rowKey(row) && edit.column === column.key"
                                class="cell-editor"
                                @submit.prevent="commit(row, column)"
                                @keydown.esc.stop.prevent="!saving && finish()"
                            >
                                <input
                                    ref="editor"
                                    v-model="edit.value"
                                    :aria-label="column.label"
                                    :aria-invalid="!!error"
                                    :disabled="saving"
                                />
                                <Button
                                    type="submit"
                                    size="small"
                                    :label="t('common.save')"
                                    :loading="saving"
                                />
                                <Button
                                    type="button"
                                    size="small"
                                    severity="secondary"
                                    :label="t('common.cancel')"
                                    :disabled="saving"
                                    @click="finish"
                                />
                                <span v-if="error" class="field-error" role="alert">{{ error }}</span>
                            </form>
                            <button
                                v-else-if="editable && column.editable && saveCell"
                                type="button"
                                data-cell-editor
                                class="cell-button"
                                :aria-label="`${t('common.edit')} · ${column.value(row)}`"
                                @click="start(row, column, $event)"
                            >
                                {{ column.value(row) }}
                            </button>
                            <slot v-else name="cell" :row="row" :column="column">{{
                                column.value(row)
                            }}</slot>
                        </td>
                        <td v-if="actions" class="action-cell"><slot name="actions" :row="row" /></td>
                    </tr>
                    <tr v-if="!rows.length">
                        <td
                            class="table-empty"
                            :colspan="columns.length + Number(!!selectable) + Number(!!actions)"
                        >
                            {{ t(filtered ? 'common.noResults' : 'common.empty') }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <div class="table-footer">
            <div class="page-size">
                <label :for="sizeId">{{ t('common.pageSize') }}</label>
                <select
                    :id="sizeId"
                    :value="pageSize"
                    :disabled="busy"
                    @change="emit('size', Number(($event.target as HTMLSelectElement).value))"
                >
                    <option v-for="size in [10, 25, 50, 100]" :key="size" :value="size">{{ size }}</option>
                </select>
            </div>
            <div class="pager">
                <span aria-live="polite">{{
                    t('common.range', {
                        first: total ? Math.min((page - 1) * pageSize + 1, total) : 0,
                        last: Math.min(page * pageSize, total),
                        total,
                    })
                }}</span>
                <Button
                    type="button"
                    text
                    severity="secondary"
                    size="small"
                    :disabled="page <= 1 || busy"
                    :aria-label="t('common.previous')"
                    @click="emit('page', page - 1)"
                    ><ChevronLeft :size="17"
                /></Button>
                <Button
                    type="button"
                    text
                    severity="secondary"
                    size="small"
                    :disabled="page >= lastPage || busy"
                    :aria-label="t('common.next')"
                    @click="emit('page', page + 1)"
                    ><ChevronRight :size="17"
                /></Button>
            </div>
        </div>
    </div>
</template>
