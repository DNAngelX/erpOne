export type FieldErrors = Record<string, string[]>

export class ApiError extends Error {
    constructor(
        readonly status: number,
        readonly code: string,
        readonly requestId?: string,
        readonly fields: FieldErrors = {},
        readonly retryAfter?: string,
    ) {
        super(code)
        this.name = 'ApiError'
    }
}

export function asApiError(error: unknown): ApiError {
    return error instanceof ApiError ? error : new ApiError(0, 'network')
}

export function errorKey(error: unknown) {
    switch (asApiError(error).status) {
        case 0:
            return 'errors.network'
        case 401:
            return 'errors.unauthenticated'
        case 403:
            return 'errors.forbidden'
        case 404:
            return 'errors.notFound'
        case 409:
            return 'errors.conflict'
        case 422:
            return 'errors.validation'
        case 429:
            return 'errors.rateLimit'
        default:
            return 'errors.server'
    }
}
