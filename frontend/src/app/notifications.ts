import { useToast } from 'primevue/usetoast'
import { useI18n } from 'vue-i18n'
import { asApiError, errorKey } from '../api/errors'

export function useNotifications() {
    const toast = useToast()
    const { t } = useI18n()
    return {
        success: (message: string) => toast.add({ severity: 'success', summary: message, life: 3500 }),
        error: (error: unknown) =>
            toast.add({
                severity: 'error',
                summary: t(errorKey(error)),
                detail: asApiError(error).requestId,
                life: 6500,
            }),
    }
}
