import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import { chromium } from '@playwright/test'

const [, , url, fixture] = process.argv
if (!url || !fixture || !['127.0.0.1', 'localhost'].includes(new URL(url).hostname)) {
    throw new Error('Use a loopback frontend with a disposable native backend and a fixture file.')
}
const { email, password, tenant, restrictedTenant } = JSON.parse(await readFile(fixture, 'utf8'))
const browser = await chromium.launch()
try {
    const page = await browser.newPage({ baseURL: url, viewport: { width: 1440, height: 900 } })
    let bearer
    const responses = []
    page.on('response', (response) => {
        const { pathname } = new URL(response.url())
        if (pathname.startsWith('/api/v1/'))
            responses.push([response.request().method(), pathname, response.status()])
        if (pathname === '/api/v1/me' && response.status() === 200)
            bearer = response.request().headers().authorization
    })
    async function login(tenantId, target) {
        await page.goto(target)
        await page.getByLabel('E-Mail-Adresse').fill(email)
        await page.getByLabel('Passwort').fill(password)
        await page.getByLabel('Mandanten-ID').fill(tenantId)
        await page.getByRole('button', { name: 'Anmelden', exact: true }).click()
    }

    await login(tenant, '/settings/units')
    await page.getByRole('cell', { name: 'Testeinheit' }).waitFor()
    await page.getByRole('link', { name: 'Währungen' }).click()
    await page.getByRole('cell', { name: 'XTS' }).waitFor()
    const sorted = page.waitForResponse(
        (response) =>
            response.url().includes('/api/v1/currencies?') &&
            new URL(response.url()).searchParams.get('sort') === '-code',
    )
    await page.getByRole('button', { name: 'Sortieren nach Code' }).click()
    assert.equal((await sorted).status(), 200)
    await page.getByRole('link', { name: 'Rollen' }).click()
    await page.getByRole('cell', { name: 'Smoke-Test Rolle' }).waitFor()

    assert(bearer)
    const mismatch = await page.request.get('/api/v1/units', {
        headers: { Accept: 'application/json', Authorization: bearer, 'X-Tenant-ID': restrictedTenant },
    })
    assert.equal(mismatch.status(), 403)
    const revoked = page.waitForResponse((response) => response.url().endsWith('/api/v1/tokens/current'))
    await page.getByRole('button', { name: 'Abmelden' }).click()
    assert.equal((await revoked).status(), 204)
    const invalid = await page.request.get('/api/v1/me', {
        headers: { Accept: 'application/json', Authorization: bearer, 'X-Tenant-ID': tenant },
    })
    assert.equal(invalid.status(), 401)

    await login(restrictedTenant, '/settings/roles')
    await page.getByRole('alert').getByText('Für diesen Bereich fehlt die Berechtigung.').waitFor()
    const restrictedRevoke = page.waitForResponse((response) =>
        response.url().endsWith('/api/v1/tokens/current'),
    )
    await page.getByRole('button', { name: 'Abmelden' }).click()
    assert.equal((await restrictedRevoke).status(), 204)
    console.log(responses.map((entry) => entry.join(' ')).join('\n'))
    console.log('Native browser smoke passed.')
} finally {
    await browser.close()
}
