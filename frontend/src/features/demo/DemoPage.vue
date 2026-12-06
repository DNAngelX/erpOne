<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import Tabs from 'primevue/tabs'
import TabList from 'primevue/tablist'
import Tab from 'primevue/tab'
import TabPanels from 'primevue/tabpanels'
import TabPanel from 'primevue/tabpanel'
import {
    ArrowDownToLine,
    ArrowUpFromLine,
    Blocks,
    Braces,
    Columns3,
    Filter,
    Keyboard,
    LayoutList,
    Network,
} from '@lucide/vue'
import { useNotifications } from '../../app/notifications'
import { can } from '../../app/permissions'
import ActionDialog from '../../design/ActionDialog.vue'
import ActionMenu from '../../design/ActionMenu.vue'
import AuditHistory from '../../design/AuditHistory.vue'
import type { AuditEntry } from '../../design/AuditHistory.vue'
import BatchBar from '../../design/BatchBar.vue'
import BatchResult from '../../design/BatchResult.vue'
import type { BatchOutcome } from '../../design/BatchResult.vue'
import ColumnPicker from '../../design/ColumnPicker.vue'
import DataGrid from '../../design/DataGrid.vue'
import DataJobDialog from '../../design/DataJobDialog.vue'
import type { JobInput } from '../../design/DataJobDialog.vue'
import DetailPanel from '../../design/DetailPanel.vue'
import EntityPicker from '../../design/EntityPicker.vue'
import FilterPanel from '../../design/FilterPanel.vue'
import SchemaForm from '../../design/SchemaForm.vue'
import StatusBadge from '../../design/StatusBadge.vue'
import TreePanel from '../../design/TreePanel.vue'
import type { Action, Column, Field, RowKey, Sort, Values } from '../../design/types'
import { asCsv, contacts, inventory, matchingRows } from './fixtures'
import type { InventoryItem } from './fixtures'

const { t, locale } = useI18n()
const notices = useNotifications()
const tab = ref('table')
const records = ref(inventory())
const selected = ref<RowKey[]>([])
const hidden = ref<string[]>([])
const columnOrder = ref<string[]>([])
const batchResult = ref<BatchOutcome>()
const sort = ref<Sort>()
const filters = ref<Values>({})
const page = ref(1)
const size = ref(10)
const filterOpen = ref(false)
const columnsOpen = ref(false)
const batchOpen = ref(false)
const detailsOpen = ref(false)
const jobOpen = ref(false)
const jobKind = ref<'import' | 'export'>('import')
const demoEdit = ref(true)
const detailId = ref(records.value[0]?.id)
const detail = computed(() => records.value.find((row) => row.id === detailId.value))
const editPermission = 'demo.inventory.edit'
const grants = computed(() => new Set(demoEdit.value ? [editPermission] : []))
const mayEdit = computed(() => can(grants.value, editPermission))
const log = ref<Record<string, AuditEntry[]>>({})
const draft = ref<Values>({})
const batchForm = ref<Values>({})
const treeKeys = ref<Record<string, boolean>>({})
const contact = ref<string>()
const statusOptions = computed(() =>
    (['active', 'draft', 'inactive'] as const).map((value) => ({ value, label: t(`common.${value}`) })),
)
const filterFields = computed<Field[]>(() => [
    { key: 'query', label: t('demo.filterQuery'), type: 'text' },
    { key: 'status', label: t('common.status'), type: 'select', options: statusOptions.value },
    {
        key: 'warehouse',
        label: t('demo.filterWarehouse'),
        type: 'select',
        options: ['Berlin', 'Hamburg', 'Leipzig'].map((value) => ({ value, label: value })),
    },
    { key: 'minStock', label: t('common.minStock'), type: 'number' },
    { key: 'maxStock', label: t('common.maxStock'), type: 'number' },
])
const formFields = computed<Field[]>(() => [
    { key: 'name', label: t('common.name'), type: 'text', required: true },
    {
        key: 'status',
        label: t('common.status'),
        type: 'select',
        required: true,
        options: statusOptions.value,
    },
    {
        key: 'stock',
        label: t('demo.stock'),
        type: 'number',
        required: true,
        validate: (v) =>
            typeof v === 'number' && Number.isInteger(v) && v >= 0 ? undefined : t('common.invalid'),
    },
])
const batchFields = computed<Field[]>(() => [
    {
        key: 'status',
        label: t('common.status'),
        type: 'select',
        required: true,
        options: statusOptions.value,
    },
])
const tabs = [
    { id: 'table', icon: LayoutList },
    { id: 'form', icon: Braces },
    { id: 'structures', icon: Network },
    { id: 'jobs', icon: Blocks },
    { id: 'keys', icon: Keyboard },
]
const columns = computed<Column<InventoryItem>[]>(() => [
    { key: 'id', label: t('demo.itemCode'), value: (row) => row.id, sortable: true },
    {
        key: 'name',
        label: t('demo.item'),
        value: (row) => row.name,
        editable: true,
        required: true,
        sortable: true,
    },
    { key: 'status', label: t('common.status'), value: (row) => t(`common.${row.status}`) },
    { key: 'warehouse', label: t('demo.warehouse'), value: (row) => row.warehouse },
    { key: 'stock', label: t('demo.stock'), value: (row) => row.stock, align: 'right', sortable: true },
    {
        key: 'updated',
        label: t('demo.updated'),
        value: (row) =>
            new Intl.DateTimeFormat(locale.value, {
                day: '2-digit',
                month: '2-digit',
                year: 'numeric',
                timeZone: 'UTC',
            }).format(new Date(row.updated)),
        sortable: true,
    },
])
const visibleColumns = computed(() => {
    const descriptors = new Map(columns.value.map((column) => [column.key, column]))
    const keys = [...new Set([...columnOrder.value, ...descriptors.keys()])]
    return keys.flatMap((key) => {
        const column = descriptors.get(key)
        return column && !hidden.value.includes(key) ? [column] : []
    })
})
const matching = computed(() => matchingRows(records.value, { filters: filters.value, sort: sort.value }))
const rows = computed(() => matching.value.slice((page.value - 1) * size.value, page.value * size.value))
const total = computed(() => matching.value.length)
const lastPage = computed(() => Math.max(1, Math.ceil(total.value / size.value)))
const activeFilters = computed(() => Object.keys(filters.value).length)
const statusTone = { active: 'success', draft: 'warning', inactive: 'neutral' } as const
const detailFields = computed(() =>
    detail.value
        ? [
              { label: t('demo.itemCode'), value: detail.value.id },
              { label: t('demo.category'), value: detail.value.category },
              { label: t('demo.warehouse'), value: detail.value.warehouse },
              { label: t('demo.stock'), value: detail.value.stock },
          ]
        : [],
)
const tree = computed(() => [
    {
        key: 'assortment',
        label: t('demo.structure'),
        children: [
            {
                key: 'textile',
                label: t('demo.textile'),
                children: [
                    { key: 'shirts', label: t('demo.shirts') },
                    { key: 'accessories', label: t('demo.accessories') },
                ],
            },
            {
                key: 'living',
                label: t('demo.living'),
                children: [
                    { key: 'ceramics', label: t('demo.ceramics') },
                    { key: 'lights', label: t('demo.lighting') },
                ],
            },
        ],
    },
])
const actions = computed<Action<InventoryItem>[]>(() => [
    {
        id: 'details',
        label: t('common.details'),
        run: (row) => {
            detailId.value = row.id
            detailsOpen.value = true
        },
    },
    {
        id: 'edit',
        label: t('common.edit'),
        permission: editPermission,
        run: (row) => {
            detailId.value = row.id
            draft.value = { name: row.name, status: row.status, stock: row.stock }
            tab.value = 'form'
        },
    },
])

watch([filters, size, sort], () => {
    page.value = 1
})
watch(filters, () => {
    selected.value = []
})
watch(lastPage, (limit) => {
    if (page.value > limit) page.value = limit
})

function audit(id: string, action: string) {
    log.value[id] = [
        {
            id: crypto.randomUUID?.() ?? `${Date.now()}-${Math.random()}`,
            actor: 'ERP Demo',
            time: new Date().toISOString(),
            action,
        },
        ...(log.value[id] ?? []),
    ]
}
async function cellSave(row: InventoryItem, column: Column<InventoryItem>, value: string) {
    if (!mayEdit.value || column.key !== 'name' || !value.trim()) throw new Error(t('common.invalid'))
    row.name = value.trim()
    audit(row.id, t('common.edit'))
    notices.success(t('common.changeSaved'))
}
function batchSave(values: Values) {
    if (!mayEdit.value || !statusOptions.value.some((option) => option.value === values.status)) return
    const keys = new Set(selected.value)
    let changed = 0
    for (const row of records.value) {
        if (!keys.has(row.id)) continue
        changed++
        row.status = values.status as InventoryItem['status']
        audit(row.id, t('demo.batch'))
    }
    batchResult.value = { succeeded: changed, failures: [] }
    selected.value = []
    batchOpen.value = false
    notices.success(t('common.changeSaved'))
}
function formSave(values: Values) {
    if (!mayEdit.value) return
    if (detail.value) {
        detail.value.name = String(values.name).trim()
        detail.value.status = values.status as InventoryItem['status']
        detail.value.stock = Number(values.stock)
        audit(detail.value.id, t('common.edit'))
    }
    notices.success(t('common.changeSaved'))
}
function openJob(kind: 'import' | 'export') {
    jobKind.value = kind
    jobOpen.value = true
}
async function runJob(input: JobInput) {
    if (input.kind === 'import') {
        notices.success(t('demo.importSuccess'))
        return
    }
    const picked = new Set(selected.value)
    const data = input.selectedOnly ? matching.value.filter((row) => picked.has(row.id)) : matching.value
    const file = new Blob([asCsv(data)], { type: 'text/csv;charset=utf-8' })
    const link = document.createElement('a')
    const url = URL.createObjectURL(file)
    link.href = url
    link.download = 'erpone-demo.csv'
    link.click()
    setTimeout(() => URL.revokeObjectURL(url), 1000)
    notices.success(t('demo.exportSuccess'))
}
async function findContact(term: string, signal: AbortSignal) {
    signal.throwIfAborted()
    return contacts.filter((person) => person.toLowerCase().includes(term.toLowerCase()))
}
function openBatch() {
    batchForm.value = {}
    batchOpen.value = true
}
</script>

<template>
    <div class="page demo-page">
        <header class="page-heading demo-heading">
            <div>
                <div class="demo-title">
                    <h1>{{ t('demo.title') }}</h1>
                    <StatusBadge :label="t('demo.fixture')" tone="info" />
                </div>
                <p>{{ t('demo.subtitle') }}</p>
            </div>
        </header>
        <Tabs v-model:value="tab" class="demo-tabs">
            <TabList :aria-label="t('app.design')">
                <Tab v-for="item in tabs" :key="item.id" :value="item.id"
                    ><component :is="item.icon" :size="17" aria-hidden="true" />{{
                        t(`demo.${item.id}`)
                    }}</Tab
                >
            </TabList>
            <TabPanels>
                <TabPanel value="table">
                    <section class="surface" :aria-label="t('demo.inventory')">
                        <div class="card-heading grid-toolbar">
                            <div>
                                <h2>{{ t('demo.inventory') }}</h2>
                                <p>{{ t('demo.thousand') }}</p>
                            </div>
                            <div class="toolbar-actions">
                                <Button
                                    type="button"
                                    severity="secondary"
                                    outlined
                                    size="small"
                                    :aria-expanded="filterOpen"
                                    aria-controls="demo-filters"
                                    @click="filterOpen = !filterOpen"
                                >
                                    <Filter :size="16" aria-hidden="true" />{{
                                        activeFilters
                                            ? t('common.filterCount', { count: activeFilters })
                                            : t('common.filters')
                                    }}
                                </Button>
                                <Button
                                    type="button"
                                    severity="secondary"
                                    outlined
                                    size="small"
                                    :aria-expanded="columnsOpen"
                                    aria-controls="demo-columns"
                                    @click="columnsOpen = !columnsOpen"
                                >
                                    <Columns3 :size="16" aria-hidden="true" />{{ t('common.columns') }}
                                </Button>
                                <Button type="button" size="small" @click="openJob('export')"
                                    ><ArrowDownToLine :size="16" aria-hidden="true" />{{
                                        t('common.export')
                                    }}</Button
                                >
                            </div>
                        </div>
                        <div id="demo-filters" v-show="filterOpen" class="disclosure">
                            <FilterPanel
                                v-model="filters"
                                :fields="filterFields"
                                storage-key="demo:inventory"
                            />
                        </div>
                        <div id="demo-columns" v-show="columnsOpen" class="disclosure">
                            <ColumnPicker
                                v-model="hidden"
                                v-model:order="columnOrder"
                                :columns="columns"
                                storage-key="demo:inventory"
                            />
                        </div>
                        <BatchBar :count="selected.length" @clear="selected = []">
                            <Button
                                v-if="mayEdit"
                                size="small"
                                :label="t('demo.batch')"
                                @click="openBatch"
                            />
                        </BatchBar>
                        <BatchResult
                            v-if="batchResult"
                            :result="batchResult"
                            @dismiss="batchResult = undefined"
                        />
                        <DataGrid
                            v-model:selected="selected"
                            :label="t('demo.inventory')"
                            :rows="rows"
                            :columns="visibleColumns"
                            :row-key="(row) => row.id"
                            :page="page"
                            :page-size="size"
                            :total="total"
                            :last-page="lastPage"
                            :sort="sort"
                            :filtered="!!activeFilters"
                            :editable="mayEdit"
                            :save-cell="cellSave"
                            selectable
                            actions
                            @page="page = $event"
                            @size="size = $event"
                            @sort="sort = $event"
                        >
                            <template #cell="{ row, column }">
                                <StatusBadge
                                    v-if="column.key === 'status'"
                                    :label="column.value(row).toString()"
                                    :tone="statusTone[row.status]"
                                />
                                <span
                                    v-else
                                    :class="{ mono: column.key === 'id', muted: column.key === 'updated' }"
                                    >{{ column.value(row) }}</span
                                >
                            </template>
                            <template #actions="{ row }">
                                <ActionMenu
                                    :row="row"
                                    :actions="actions"
                                    :grants="grants"
                                    :label="`${t('common.actions')} · ${row.id}`"
                                />
                            </template>
                        </DataGrid>
                    </section>
                </TabPanel>
                <TabPanel value="form">
                    <div class="duo">
                        <section class="surface card-body">
                            <h2>{{ t('demo.form') }}</h2>
                            <p>{{ t('demo.validationHint') }}</p>
                            <SchemaForm
                                v-if="mayEdit"
                                v-model="draft"
                                :fields="formFields"
                                @submit="formSave"
                            />
                            <p v-else role="status">{{ t('errors.forbidden') }}</p>
                        </section>
                        <section class="surface card-body">
                            <h2>{{ t('demo.contact') }}</h2>
                            <EntityPicker
                                v-model="contact"
                                :label="t('demo.contact')"
                                :entity-label="(person) => person"
                                :entity-key="(person) => person"
                                :search="findContact"
                            />
                            <div class="inline demo-grant">
                                <input id="demo-grant" v-model="demoEdit" type="checkbox" /><label
                                    for="demo-grant"
                                    >{{ t('demo.grantToggle') }}</label
                                >
                            </div>
                        </section>
                    </div>
                </TabPanel>
                <TabPanel value="structures">
                    <div class="duo">
                        <section class="surface card-body">
                            <h2>{{ t('demo.structure') }}</h2>
                            <p>{{ t('demo.treeHint') }}</p>
                            <TreePanel v-model="treeKeys" :nodes="tree" :label="t('common.tree')" />
                        </section>
                        <DetailPanel
                            v-if="detail"
                            :title="detail.name"
                            :subtitle="t('demo.detailHint')"
                            :fields="detailFields"
                        >
                            <template #status
                                ><StatusBadge
                                    :label="t(`common.${detail.status}`)"
                                    :tone="statusTone[detail.status]"
                            /></template>
                            <AuditHistory :entries="log[detail.id] ?? []" />
                        </DetailPanel>
                    </div>
                </TabPanel>
                <TabPanel value="jobs">
                    <div class="duo">
                        <section class="surface card-body">
                            <h2>{{ t('common.import') }}</h2>
                            <p>{{ t('demo.importHint') }}</p>
                            <Button type="button" @click="openJob('import')"
                                ><ArrowUpFromLine :size="16" aria-hidden="true" />{{
                                    t('common.import')
                                }}</Button
                            >
                        </section>
                        <section class="surface card-body">
                            <h2>{{ t('common.export') }}</h2>
                            <p>{{ t('demo.exportHint') }}</p>
                            <Button type="button" @click="openJob('export')"
                                ><ArrowDownToLine :size="16" aria-hidden="true" />{{
                                    t('common.export')
                                }}</Button
                            >
                        </section>
                    </div>
                </TabPanel>
                <TabPanel value="keys">
                    <section class="surface card-body">
                        <h2>{{ t('demo.keys') }}</h2>
                        <ul class="keyboard-list">
                            <li v-for="key in [1, 2, 3]" :key="key">{{ t(`demo.keyboard${key}`) }}</li>
                        </ul>
                    </section>
                </TabPanel>
            </TabPanels>
        </Tabs>
        <DataJobDialog
            v-model="jobOpen"
            :kind="jobKind"
            :description="t(jobKind === 'import' ? 'demo.importHint' : 'demo.exportHint')"
            :formats="['csv']"
            :max-bytes="2_000_000"
            :has-selection="!!selected.length"
            :run="runJob"
        />
        <ActionDialog v-model="batchOpen" :title="t('demo.batch')">
            <p>{{ t('demo.batchHint') }}</p>
            <SchemaForm
                v-model="batchForm"
                :fields="batchFields"
                cancelable
                @submit="batchSave"
                @cancel="batchOpen = false"
            />
        </ActionDialog>
        <ActionDialog v-model="detailsOpen" :title="t('demo.product')">
            <DetailPanel v-if="detail" :title="detail.name" :fields="detailFields">
                <template #status
                    ><StatusBadge :label="t(`common.${detail.status}`)" :tone="statusTone[detail.status]"
                /></template>
                <AuditHistory :entries="log[detail.id] ?? []" />
            </DetailPanel>
        </ActionDialog>
    </div>
</template>
