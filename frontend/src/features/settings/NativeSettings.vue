<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { components } from '../../api/generated'
import { client, unwrap } from '../../api/client'
import { useSession } from '../../app/session'
import SettingsPage from '../../design/SettingsPage.vue'
import type { SettingsSpec } from '../../design/SettingsPage.vue'
import type { PageResult } from '../../design/types'

const props = defineProps<{ section: 'units' | 'currencies' | 'roles' }>()
const { t, locale } = useI18n()
const session = useSession()
type LocalizedName = { language: string; name: string }
type Row = { id: string | number; code: string; name?: string; names?: LocalizedName[]; symbol?: string }

function localized(names: LocalizedName[] = []) {
    return (
        names.find((name) => name.language === locale.value)?.name ??
        names.find((name) => name.language === 'en')?.name ??
        names[0]?.name ??
        '—'
    )
}
function page<Dto>(
    payload: { data: Dto[]; meta: components['schemas']['Page'] },
    toRow: (dto: Dto) => Row,
): PageResult<Row> {
    return {
        rows: payload.data.map(toRow),
        total: payload.meta.total,
        page: payload.meta.page,
        lastPage: payload.meta.last_page,
    }
}

const specifications = computed<Record<typeof props.section, SettingsSpec<Row>>>(() => ({
    units: {
        id: 'settings.system-item-units',
        title: 'app.units',
        description: 'settings.unitDescription',
        rowKey: (row) => row.id,
        columns: [
            { key: 'iso', label: t('settings.iso'), value: (row) => row.code },
            { key: 'names', label: t('settings.localized'), value: (row) => localized(row.names) },
        ],
        load: (state, signal) =>
            session.request(async (headers) =>
                page(
                    unwrap(
                        await client.GET('/api/v1/units', {
                            headers,
                            signal,
                            params: { header: headers, query: { page: state.page, per_page: state.size } },
                        }),
                    ),
                    (dto) => ({ id: dto.id, code: dto.iso_code, names: dto.names }),
                ),
            ),
    },
    currencies: {
        id: 'settings.system-orders-payment-currencies',
        title: 'app.currencies',
        description: 'settings.currencyDescription',
        rowKey: (row) => row.id,
        defaultSort: { key: 'code', direction: 'asc' },
        columns: [
            { key: 'code', label: t('common.code'), sortable: true, value: (row) => row.code },
            { key: 'names', label: t('settings.localized'), value: (row) => localized(row.names) },
            { key: 'symbol', label: t('settings.sign'), value: (row) => row.symbol ?? '—' },
        ],
        load: (state, signal) =>
            session.request(async (headers) =>
                page(
                    unwrap(
                        await client.GET('/api/v1/currencies', {
                            headers,
                            signal,
                            params: {
                                header: headers,
                                query: {
                                    page: state.page,
                                    per_page: state.size,
                                    sort: state.sort?.direction === 'desc' ? '-code' : 'code',
                                },
                            },
                        }),
                    ),
                    (dto) => ({
                        id: dto.id,
                        code: dto.code,
                        names: dto.localized_names,
                        symbol: dto.unicode_sign,
                    }),
                ),
            ),
    },
    roles: {
        id: 'admin.roles',
        title: 'app.roles',
        description: 'settings.roleDescription',
        rowKey: (row) => row.id,
        defaultSort: { key: 'name', direction: 'asc' },
        columns: [{ key: 'name', label: t('common.name'), sortable: true, value: (row) => row.name ?? '—' }],
        load: (state, signal) =>
            session.request(async (headers) =>
                page(
                    unwrap(
                        await client.GET('/api/v1/roles', {
                            headers,
                            signal,
                            params: {
                                header: headers,
                                query: {
                                    page: state.page,
                                    per_page: state.size,
                                    sort: state.sort?.direction === 'desc' ? '-name' : 'name',
                                },
                            },
                        }),
                    ),
                    (dto) => ({ id: dto.id, code: dto.id, name: dto.name }),
                ),
            ),
    },
}))
</script>

<template>
    <SettingsPage :key="section" :spec="specifications[section]" />
</template>
