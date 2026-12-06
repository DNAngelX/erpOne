export type RowKey = string | number
export type Sort = { key: string; direction: 'asc' | 'desc' }
export type FilterValue = string | number | boolean
export type Values = Record<string, FilterValue>
export type Option = { label: string; value: FilterValue }
export type Column<Row> = {
    key: string
    label: string
    value: (row: Row) => string | number
    sortable?: boolean
    editable?: boolean
    align?: 'right'
    required?: boolean
}
export type PageRequest = { page: number; size: number; sort?: Sort; filters?: Values }
export type PageResult<Row> = { rows: Row[]; total: number; page: number; lastPage: number }
export type Field = {
    key: string
    label: string
    type: 'text' | 'email' | 'password' | 'number' | 'select' | 'checkbox'
    required?: boolean
    options?: Option[]
    autocomplete?: string
    validate?: (value: FilterValue | undefined) => string | undefined
}
export type Action<Row> = {
    id: string
    label: string
    permission?: string
    disabled?: (row: Row) => boolean
    run: (row: Row) => void
}
