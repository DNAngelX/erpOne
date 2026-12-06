import { expect, test } from '@playwright/test'

const tenant = '01j00000000000000000000000'
const requestId = 'c0dcbc3d-71c5-4c48-b7ea-6e8ac462d1b3'

test('uses native response shapes, retains 403, clears 401 and never stores bearer data', async ({
    page,
}) => {
    const requestedPages: string[] = []
    let denied = true
    let expired = false
    let revoked = false
    await page.route('**/api/v1/**', async (route) => {
        const request = route.request()
        const url = new URL(request.url())
        const headers = request.headers()
        const reply = (status: number, body: unknown) =>
            route.fulfill({ status, json: body, headers: { 'X-Request-ID': requestId } })
        if (url.pathname === '/api/v1/tokens') {
            expect(request.method()).toBe('POST')
            expect(request.postDataJSON()).toEqual({
                email: 'fixture@example.test',
                password: 'fixture-password',
                tenant_id: tenant,
            })
            return reply(201, {
                data: {
                    token: 'fixture-only-token',
                    token_type: 'Bearer',
                    expires_at: new Date(Date.now() + 3600000).toISOString(),
                },
                request_id: requestId,
            })
        }
        expect(headers.authorization).toBe('Bearer fixture-only-token')
        expect(headers['x-tenant-id']).toBe(tenant)
        if (url.pathname === '/api/v1/tokens/current') {
            expect(request.method()).toBe('DELETE')
            revoked = true
            return route.fulfill({ status: 204 })
        }
        if (url.pathname === '/api/v1/me')
            return reply(200, { data: { id: 55, tenant_id: tenant }, request_id: requestId })
        if (denied || expired)
            return reply(expired ? 401 : 403, {
                error: { code: 'forbidden', message: 'Fixture', details: {} },
                request_id: requestId,
            })
        expect(url.pathname).toBe('/api/v1/currencies')
        const pageIndex = url.searchParams.get('page')
        requestedPages.push(pageIndex ?? '')
        return reply(200, {
            data: [
                {
                    id: Number(pageIndex),
                    code: pageIndex === '1' ? 'EUR' : 'USD',
                    html_sign: '',
                    unicode_sign: '$',
                    localized_names: [],
                },
            ],
            meta: { page: Number(pageIndex), total: 26, per_page: 25, last_page: 2 },
            request_id: requestId,
        })
    })
    async function login() {
        await page.getByLabel('E-Mail-Adresse').fill('fixture@example.test')
        await page.getByLabel('Passwort').fill('fixture-password')
        await page.getByLabel('Mandanten-ID').fill(tenant)
        await page.getByRole('button', { name: 'Anmelden', exact: true }).click()
    }

    await page.goto('/settings/currencies')
    await expect(page).toHaveURL(/\/login/)
    await login()
    await expect(page.getByRole('alert')).toContainText('Für diesen Bereich fehlt die Berechtigung.')
    await expect(page.getByText(requestId)).toBeVisible()
    denied = false
    await page.goto('/settings/currencies')
    await expect(page).toHaveURL(/\/login/)
    await login()
    await expect(page.getByRole('cell', { name: 'EUR' })).toBeVisible()
    await page.getByRole('button', { name: 'Weiter' }).click()
    await expect(page.getByRole('cell', { name: 'USD' })).toBeVisible()
    expect(requestedPages).toEqual(['1', '2'])
    const storage = await page.evaluate(() => JSON.stringify([localStorage, sessionStorage]))
    expect(storage).not.toContain('fixture-only-token')

    expired = true
    await page.getByRole('button', { name: 'Sortieren nach Code' }).click()
    await expect(page).toHaveURL(/\/login/)
    await expect(page.getByText(/Sitzung ist beendet/)).toBeVisible()
    expired = false
    await login()
    await expect(page.getByRole('cell', { name: 'EUR' })).toBeVisible()
    if (await page.getByRole('button', { name: 'Navigation' }).isVisible()) {
        await page.getByRole('button', { name: 'Navigation' }).click()
    }
    await page.getByRole('button', { name: 'Abmelden' }).click()
    await expect.poll(() => revoked).toBe(true)
    await expect(page).toHaveURL(/\/login$/)
})
