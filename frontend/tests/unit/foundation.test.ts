import { afterEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { unwrap, client } from '../../src/api/client'
import { ApiError, errorKey } from '../../src/api/errors'
import { useSession } from '../../src/app/session'
import { can } from '../../src/app/permissions'
import { queryClient } from '../../src/app/query'
import { asCsv, inventory, matchingRows } from '../../src/features/demo/fixtures'

const tenant = '01j00000000000000000000000'
const credentials = { email: 'demo@example.test', password: 'example', tenant_id: tenant }
const token = {
    data: { token: 'test-token', token_type: 'Bearer' as const, expires_at: '2099-12-01T10:00:00Z' },
    request_id: 'test',
}
const identity = { data: { id: 1, tenant_id: tenant }, request_id: 'test' }

afterEach(() => {
    vi.clearAllTimers()
    vi.useRealTimers()
    vi.restoreAllMocks()
    queryClient.clear()
})

describe('native client and capabilities', () => {
    it('preserves structured field errors, correlation and rate-limit hints', () => {
        const response = new Response('', {
            status: 422,
            headers: { 'X-Request-ID': 'req', 'Retry-After': '60' },
        })
        expect(() =>
            unwrap({
                response,
                error: {
                    error: { code: 'validation_failed', details: { name: ['invalid'], malformed: 1 } },
                },
            }),
        ).toThrow(
            expect.objectContaining({
                status: 422,
                code: 'validation_failed',
                requestId: 'req',
                retryAfter: '60',
                fields: { name: ['invalid'] },
            }),
        )
        expect(errorKey(new ApiError(403, 'forbidden'))).toBe('errors.forbidden')
        expect(errorKey(new Error('network exception'))).toBe('errors.network')
    })

    it('requires an explicit grant for permission-dependent actions', () => {
        expect(can(undefined, 'settings.write')).toBe(false)
        expect(can(new Set(['settings.read']), 'settings.write')).toBe(false)
        expect(can(new Set(['settings.write']), 'settings.write')).toBe(true)
    })
})

describe('session boundary', () => {
    function signedInMocks() {
        setActivePinia(createPinia())
        vi.useFakeTimers()
        vi.setSystemTime(new Date('2099-12-01T09:00:00Z'))
        vi.spyOn(client, 'POST').mockResolvedValue({
            data: token,
            response: new Response(null, { status: 201 }),
        })
        vi.spyOn(client, 'GET').mockResolvedValue({
            data: identity,
            response: new Response(null, { status: 200 }),
        })
        return vi
            .spyOn(client, 'DELETE')
            .mockResolvedValue({ data: undefined, response: new Response(null, { status: 204 }) })
    }

    it('binds requests to the confirmed tenant and drops cache and identity on 401', async () => {
        signedInMocks()
        const auth = useSession()
        await auth.signIn({ ...credentials, tenant_id: tenant.toUpperCase() })
        expect(auth.tenantId).toBe(tenant)
        expect(await auth.request(async (headers) => headers)).toEqual({
            Authorization: 'Bearer test-token',
            'X-Tenant-ID': tenant,
        })
        queryClient.setQueryData(['tenant', auth.userScope, 'fixture'], 'private result')
        await expect(
            auth.request(async () => {
                throw new ApiError(403, 'forbidden')
            }),
        ).rejects.toHaveProperty('status', 403)
        expect(auth.identity?.id).toBe(1)
        await expect(
            auth.request(async () => {
                throw new ApiError(401, 'unauthenticated')
            }),
        ).rejects.toHaveProperty('status', 401)
        expect(auth.identity).toBeUndefined()
        expect(queryClient.getQueryCache().getAll()).toHaveLength(0)
    })

    it('rejects a mismatched identity and revokes the candidate token', async () => {
        const revoke = signedInMocks()
        vi.mocked(client.GET).mockResolvedValue({
            data: { ...identity, data: { id: 1, tenant_id: 'different' } },
            response: new Response(),
        })
        const auth = useSession()
        await expect(auth.signIn(credentials)).rejects.toHaveProperty('code', 'invalid_session')
        expect(auth.identity).toBeUndefined()
        expect(revoke).toHaveBeenCalledOnce()
    })

    it('rejects an old response after sign-out and clears the session upon expiry', async () => {
        signedInMocks()
        const auth = useSession()
        await auth.signIn(credentials)
        let finish!: (value: string) => void
        const late = auth.request(
            () =>
                new Promise((resolve) => {
                    finish = resolve
                }),
        )
        await auth.signOut()
        finish('old data')
        await expect(late).rejects.toHaveProperty('name', 'AbortError')
        await auth.signIn(credentials)
        vi.advanceTimersByTime(3_600_000)
        expect(auth.identity).toBeUndefined()
    })
})

describe('isolated demo adapters', () => {
    it('filters a large source and sorts by numeric stock', () => {
        const rows = inventory()
        const filtered = matchingRows(rows, {
            filters: { warehouse: 'Berlin' },
            sort: { key: 'stock', direction: 'desc' },
        })
        expect(rows).toHaveLength(1280)
        expect(filtered.length).toBeLessThan(rows.length)
        expect(
            filtered.every(
                (row, i) => row.warehouse === 'Berlin' && (i === 0 || filtered[i - 1]!.stock >= row.stock),
            ),
        ).toBe(true)
    })

    it('escapes spreadsheet formula prefixes, quotes and delimiters in demo CSV', () => {
        const row = { ...inventory()[0]!, name: '  =SUM(1,2)"' }
        expect(asCsv([row])).toContain(`"'  =SUM(1,2)"""`)
    })
})
