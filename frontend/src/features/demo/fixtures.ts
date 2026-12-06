import type { PageRequest } from '../../design/types'

export type InventoryItem = {
    id: string
    name: string
    category: string
    status: 'active' | 'draft' | 'inactive'
    warehouse: string
    stock: number
    updated: string
}
const products = [
    ['Leinenhemd Oslo', 'Textil'],
    ['Keramikbecher Form 02', 'Haushalt'],
    ['Wandregal Studio', 'Möbel'],
    ['Notizbuch Raster A5', 'Papier'],
    ['Tischleuchte Lumen', 'Leuchten'],
    ['Vorratsglas Klar', 'Haushalt'],
    ['Wollplaid Bergen', 'Textil'],
    ['Kabelhalter Mono', 'Zubehör'],
    ['Schreibtisch-Unterlage', 'Zubehör'],
    ['Pflanztopf Terrakotta', 'Haushalt'],
    ['Schlüsselband Loop', 'Textil'],
    ['Ablage Eiche', 'Möbel'],
] as const
const warehouses = ['Berlin', 'Hamburg', 'Leipzig']
const statuses = ['active', 'draft', 'inactive'] as const
export const contacts = ['Mara Klein', 'Sam Novak', 'Lina Bauer', 'Alex Robin']
export function inventory(): InventoryItem[] {
    return Array.from({ length: 1280 }, (_, index) => {
        const [name, category] = products[index % products.length]!
        return {
            id: `ART-${7301 + index}`,
            name: index < products.length ? name : `${name} · ${index + 1}`,
            category,
            status: statuses[index % 7 === 0 ? 1 : index % 9 === 0 ? 2 : 0]!,
            warehouse: warehouses[index % warehouses.length]!,
            stock: (index * 47 + 36) % 310,
            updated: `2026-12-${String(6 - (index % 6)).padStart(2, '0')}`,
        }
    })
}

/** Simulates an adapter in the demo route. No application request interceptors are registered. */
export function matchingRows(rows: InventoryItem[], state: Pick<PageRequest, 'sort' | 'filters'>) {
    const { filters, sort } = state
    const term = String(filters?.query ?? '')
        .trim()
        .toLowerCase()
    const visible = rows.filter(
        (row) =>
            (!term || `${row.name} ${row.id}`.toLowerCase().includes(term)) &&
            (!filters?.status || filters.status === row.status) &&
            (!filters?.warehouse || filters.warehouse === row.warehouse) &&
            (typeof filters?.minStock !== 'number' || row.stock >= filters.minStock) &&
            (typeof filters?.maxStock !== 'number' || row.stock <= filters.maxStock),
    )
    const key = sort?.key
    if (key === 'name' || key === 'stock' || key === 'id' || key === 'updated') {
        const direction = sort?.direction === 'desc' ? -1 : 1
        visible.sort(
            (a, b) =>
                direction *
                ((key === 'stock' ? a.stock - b.stock : String(a[key]).localeCompare(String(b[key]))) ||
                    a.id.localeCompare(b.id)),
        )
    }
    return visible
}

export function asCsv(rows: InventoryItem[]) {
    const encode = (value: string | number) => {
        const text = String(value)
        const safe = typeof value === 'string' && /^[\s]*[=+@-]|^[\t\r\n]/.test(text) ? "'" + text : text
        return '"' + safe.replaceAll('"', '""') + '"'
    }
    return [
        'id,name,category,status,warehouse,stock,updated',
        ...rows.map((row) =>
            [row.id, row.name, row.category, row.status, row.warehouse, row.stock, row.updated]
                .map(encode)
                .join(','),
        ),
    ].join('\r\n')
}
