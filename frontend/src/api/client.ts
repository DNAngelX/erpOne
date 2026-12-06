import createClient from 'openapi-fetch'
import type { paths, operations } from './generated'
import { ApiError } from './errors'
import type { FieldErrors } from './errors'

export type Credentials = operations['issueToken']['requestBody']['content']['application/json']
export type Identity =
    operations['getCurrentIdentity']['responses'][200]['content']['application/json']['data']
export type Session = { token: string; tenantId: string; expiresAt: string }
export const client = createClient<paths>({
    headers: { Accept: 'application/json' },
    credentials: 'omit',
    cache: 'no-store',
    redirect: 'error',
})

export function authHeaders(session: Session) {
    return { Authorization: `Bearer ${session.token}`, 'X-Tenant-ID': session.tenantId }
}

function fieldErrors(value: unknown): FieldErrors {
    if (!value || typeof value !== 'object') return {}
    return Object.fromEntries(
        Object.entries(value).filter(
            ([, messages]) =>
                Array.isArray(messages) && messages.every((message) => typeof message === 'string'),
        ),
    )
}

export function unwrap<T>(result: { data?: T; error?: unknown; response: Response }): T {
    const { data, error, response } = result
    if (response.ok && (data !== undefined || response.status === 204)) return data as T
    const body = error as { error?: { code?: string; details?: unknown }; request_id?: string } | undefined
    throw new ApiError(
        response.status,
        body?.error?.code ?? 'unexpected_response',
        response.headers.get('X-Request-ID') ?? body?.request_id,
        fieldErrors(body?.error?.details),
        response.headers.get('Retry-After') ?? undefined,
    )
}

export async function issueToken(body: Credentials) {
    return unwrap(await client.POST('/api/v1/tokens', { body })).data
}

export async function currentIdentity(session: Session) {
    const headers = authHeaders(session)
    return unwrap(await client.GET('/api/v1/me', { headers, params: { header: headers } })).data
}

export async function revokeToken(session: Session) {
    const headers = authHeaders(session)
    unwrap(await client.DELETE('/api/v1/tokens/current', { headers, parseAs: 'text' }))
}
