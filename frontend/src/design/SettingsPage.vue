<script setup lang="ts" generic="Row">
import { computed, ref, watch } from 'vue'
import { useQuery } from '@tanstack/vue-query'
import { useI18n } from 'vue-i18n'
import AsyncState from './AsyncState.vue'
import DataGrid from './DataGrid.vue'
import type { Column, PageRequest, PageResult, RowKey, Sort } from './types'
import { useSession } from '../app/session'

export type SettingsSpec<Row> = {
    id: string
    title: string
    description: string
    rowKey: (row: Row) => RowKey
    columns: Column<Row>[]
    defaultSort?: Sort
    load: (state: PageRequest, signal: AbortSignal) => Promise<PageResult<Row>>
}

const props = defineProps<{ spec: SettingsSpec<Row> }>()
const { t } = useI18n()
const session = useSession()
const page = ref(1)
const size = ref(25)
const sort = ref<Sort>()
const state = computed(() => ({
    page: page.value,
    size: size.value,
    sort: sort.value ?? props.spec.defaultSort,
}))
const query = useQuery({
    queryKey: computed(() => ['tenant', session.userScope, props.spec.id, state.value] as const),
    enabled: computed(() => !!session.userScope),
    refetchOnMount: 'always',
    queryFn: ({ signal, queryKey }) => props.spec.load(queryKey[3], signal),
})
const { data, isPending, isFetching, error, refetch } = query
const recoveringPage = computed(() => !!data.value && page.value > Math.min(data.value.lastPage, 10000))
watch(data, (result) => {
    if (result && page.value > result.lastPage) page.value = result.lastPage
})
function changeSize(value: number) {
    size.value = value
    page.value = 1
}
function changeSort(value: Sort) {
    sort.value = value
    page.value = 1
}
</script>

<template>
    <div class="page">
        <header class="page-heading">
            <h1>{{ t(spec.title) }}</h1>
            <p>{{ t(spec.description) }}</p>
        </header>
        <AsyncState :pending="isPending || recoveringPage" :error="error" can-retry @retry="refetch()">
            <section v-if="data" class="surface" :aria-label="t(spec.title)">
                <DataGrid
                    :label="t(spec.title)"
                    :rows="data.rows"
                    :columns="spec.columns"
                    :row-key="spec.rowKey"
                    :page="data.page"
                    :page-size="size"
                    :total="data.total"
                    :last-page="Math.min(data.lastPage, 10000)"
                    :sort="state.sort"
                    :busy="isFetching"
                    @page="page = $event"
                    @size="changeSize"
                    @sort="changeSort"
                />
            </section>
        </AsyncState>
    </div>
</template>
