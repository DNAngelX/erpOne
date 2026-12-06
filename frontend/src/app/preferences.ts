import { defineStore } from 'pinia'
import { ref, watch } from 'vue'

export type Locale = 'de' | 'en'
export type Density = 'compact' | 'comfortable'

export function readLocal<T>(key: string, fallback: T, isValid: (value: unknown) => value is T): T {
    try {
        const value: unknown = JSON.parse(localStorage.getItem(`erpone:v1:${key}`) ?? 'null')
        return isValid(value) ? value : fallback
    } catch {
        return fallback
    }
}

export function writeLocal(key: string, value: unknown) {
    try {
        localStorage.setItem(`erpone:v1:${key}`, JSON.stringify(value))
    } catch {
        /* Storage is optional. */
    }
}

export const usePreferences = defineStore('preferences', () => {
    const locale = ref(
        readLocal('locale', 'de', (value): value is Locale => value === 'de' || value === 'en'),
    )
    const density = ref(
        readLocal(
            'density',
            'compact',
            (value): value is Density => value === 'compact' || value === 'comfortable',
        ),
    )
    watch(locale, (value) => writeLocal('locale', value))
    watch(density, (value) => writeLocal('density', value))
    return { locale, density }
})
