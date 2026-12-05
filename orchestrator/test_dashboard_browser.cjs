const assert = require('node:assert/strict');
const { spawn, execFileSync } = require('node:child_process');
const { once } = require('node:events');
const { mkdtempSync, readFileSync, rmSync } = require('node:fs');
const { tmpdir } = require('node:os');
const path = require('node:path');
const { test } = require('node:test');
const { setTimeout: delay } = require('node:timers/promises');
const { chromium, request } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');

const repo = path.resolve(__dirname, '..');
const password = 'browser-fixture-password';
const env = { ...process.env, ERP_ORCHESTRATOR_PASSWORD: password, ERP_ORCHESTRATOR_ORIGIN: '',
    PYTHONDONTWRITEBYTECODE: '1' };

async function eventually(check, timeout = 10000) {
    const deadline = Date.now() + timeout;
    do {
        const result = await check();
        if (result) return result;
        await delay(175);
    } while (Date.now() < deadline);
    assert.fail('Expected state did not converge');
}

async function terminate(child) {
    if (!child || child.exitCode !== null || child.signalCode !== null) return;
    const closed = once(child, 'exit');
    child.kill('SIGTERM');
    await closed;
}

function routeForm(container, action) {
    return container.locator(`form:has(input[name="action"][value="${action}"])`);
}

async function submit(form, page) {
    const [response] = await Promise.all([
        page.waitForNavigation(), form.getByRole('button').click(),
    ]);
    assert.equal(response.status(), 200, await response.text().then(text => text.slice(0, 250)));
    assert.match(await page.getByRole('status').textContent(), /Aktion übernommen|Trockenlauf/);
}

test('operator workflows use the same persistent queue as the coordinator', async t => {
    const root = mkdtempSync(path.join(tmpdir(), 'erp-dashboard-browser-'));
    const fixture = (command, ...args) => execFileSync('python3',
        ['-m', 'orchestrator.dashboard_browser_fixture', root, command, ...args],
        { cwd: repo, env, encoding: 'utf8' });
    const snapshot = () => JSON.parse(fixture('status'));
    const task = id => snapshot().tasks.find(row => row.id === id);
    const workers = () => snapshot().workers;
    const decision = () => snapshot().decisions[0];
    let dashboard;
    let coordinator;
    let browser;
    try {
        fixture('init');
        const dashboardURL = async () => {
            dashboard = spawn('python3', ['-m', 'orchestrator.dashboard_browser_fixture', root, 'dashboard'],
                { cwd: repo, env, stdio: ['ignore', 'pipe', 'inherit'] });
            let output = '';
            dashboard.stdout.on('data', chunk => { output += chunk; });
            const port = await eventually(() => Number(output.trim()));
            return `http://127.0.0.1:${port}`;
        };
        let url = await dashboardURL();
        browser = await chromium.launch({ args: ['--no-sandbox'] });
        const context = await browser.newContext({ httpCredentials: { username: 'operator', password } });
        const page = await context.newPage();
        page.setDefaultTimeout(6000);
        page.setDefaultNavigationTimeout(8000);
        const overview = page.locator('#overview');
        const worker = id => page.locator(`#worker-status-${id}`);
        const taskRow = id => page.locator(`[id="tasks-${id}"]`);
        const decisionRow = () => page.locator(`#decisions-${decision().id}`);
        const control = action => routeForm(overview, action);
        const go = () => page.goto(url);
        await go();

        await t.test('authentication, host validation and CSRF protect reads and writes', async () => {
            const anonymous = await request.newContext();
            try {
                for (const endpoint of ['/', '/dashboard.css']) {
                    const response = await anonymous.get(url + endpoint);
                    assert.equal(response.status(), 401);
                    assert.match(response.headers()['www-authenticate'], /Basic/);
                }
                assert.equal((await anonymous.post(url + '/control', { form: { action: 'start' } })).status(), 401);
            } finally { await anonymous.dispose(); }
            const authed = await page.request.get(url);
            assert.equal(authed.status(), 200);
            assert.match(authed.headers()['content-security-policy'], /frame-ancestors 'none'/);
            const cookie = (await context.cookies()).find(item => item.name === 'erp_orchestrator_session');
            assert.equal(cookie.httpOnly, true);
            assert.equal(cookie.sameSite, 'Strict');
            const csrf = await overview.locator('input[name=csrf]').first().inputValue();
            const hostile = await page.request.post(url + '/control', {
                headers: { Origin: 'https://other.invalid' }, form: { action: 'start', csrf },
            });
            assert.equal(hostile.status(), 403);
            assert.equal((await page.request.post(url + '/control', {
                headers: { Origin: 'null' }, form: { action: 'start', csrf },
            })).status(), 403);
            assert.equal((await page.request.post(url + '/control', { form: { action: 'start', csrf: 'wrong' } })).status(), 403);
            assert.equal((await page.request.get(url, { headers: { Host: 'other.invalid' } })).status(), 400);
            assert.equal((await page.request.post(url + '/control', {
                form: { action: 'model', csrf, scope: 'workers', key: 'worker-1', route: 'gpt-6.1-terra:unsupported' },
            })).status(), 409);
            assert.equal((await page.request.post(url + '/control', {
                form: { action: 'worker', csrf, worker_id: 'worker-999', operation: 'start' },
            })).status(), 409);
            assert.equal(snapshot().settings.mode, 'stopped');
            assert.deepEqual(snapshot().settings.overrides, {});
        });

        await t.test('system controls, a scoped pilot, current worker and graceful draining', async () => {
            const before = snapshot().counts;
            await submit(control('dry_run'), page);
            assert.match(await page.getByRole('status').textContent(), /startbereite Aufgaben/);
            assert.deepEqual(snapshot().counts, before);
            await submit(control('start'), page);
            assert.equal(snapshot().settings.mode, 'running');
            await submit(control('pause'), page);
            assert.equal(snapshot().settings.mode, 'paused');
            await submit(control('resume'), page);
            assert.equal(snapshot().settings.mode, 'running');
            await submit(control('stop'), page);
            assert.equal(snapshot().settings.mode, 'stopped');
            await control('pilot').getByLabel('Paket-ID').fill('fixture.drain');
            await submit(control('pilot'), page);
            assert.equal(snapshot().settings.mode, 'pilot');
            await submit(control('pause'), page);
            await submit(control('resume'), page);
            assert.equal(snapshot().settings.pilot_task, 'fixture.drain');
            const claim = JSON.parse(fixture('claim'));
            assert.equal(claim.id, 'fixture.drain');
            await go();
            assert.match(await worker('worker-1').textContent(), /fixture.drain/);
            assert.match(await overview.textContent(), /Aktive Worker1 \/ 3/);
            await submit(control('stop'), page);
            assert.equal(snapshot().settings.mode, 'draining');
            coordinator = spawn('python3', ['-m', 'orchestrator', '--state', path.join(root, 'queue.sqlite3'),
                '--config', path.join(root, 'config.json'), '--repo', path.join(root, 'repo'), 'run', '--wait'],
                { cwd: repo, env, stdio: ['ignore', 'ignore', 'inherit'] });
            await delay(450);
            assert.equal(snapshot().settings.mode, 'draining');
            fixture('settle', JSON.stringify(claim));
            await eventually(() => snapshot().settings.mode === 'stopped');
            await go();
            await control('pilot').getByLabel('Paket-ID').fill('fixture.schema');
            await submit(control('pilot'), page);
            await eventually(() => task('fixture.schema').status === 'done');
            assert.equal(task('fixture.rules').status, 'queued');
            await go();
            await submit(control('stop'), page);
        });

        await t.test('model rules, worker lifecycle and overrides change the real router', async () => {
            await go();
            const parallel = routeForm(page.locator('#workers'), 'set_concurrency');
            await parallel.getByLabel('Parallelität').fill('2');
            await submit(parallel, page);
            assert.equal(snapshot().settings.concurrency, 2);
            await worker('worker-2').getByRole('button', { name: 'Pausieren' }).click();
            await page.waitForURL(/saved=1/);
            assert.equal(workers().find(row => row.id === 'worker-2').mode, 'paused');
            await worker('worker-2').getByRole('button', { name: 'Stoppen' }).click();
            await page.waitForURL(/saved=1/);
            assert.equal(workers().find(row => row.id === 'worker-2').mode, 'stopped');
            await worker('worker-2').getByRole('button', { name: 'Starten' }).click();
            await page.waitForURL(/saved=1/);
            assert.equal(workers().find(row => row.id === 'worker-2').mode, 'running');
            const workerModel = routeForm(worker('worker-1'), 'model');
            await workerModel.getByLabel('Modell und Reasoning').selectOption('gpt-6.2-astra:high');
            await submit(workerModel, page);
            assert.deepEqual(JSON.parse(fixture('route', 'worker-1', 'initial')), { model: 'gpt-6.2-astra', effort: 'high' });
            await page.locator('#profile-routine summary').click();
            const primary = routeForm(page.locator('#rule-routine-profiles'), 'model');
            await primary.getByLabel('Modell und Reasoning').selectOption('gpt-6.2-sol:medium');
            await submit(primary, page);
            assert.deepEqual(JSON.parse(fixture('route', 'worker-3', 'initial')), { model: 'gpt-6.2-sol', effort: 'medium' });
            await page.locator('#profile-routine summary').click();
            const retry = routeForm(page.locator('[id="rule-routine.1-profile_fallbacks"]'), 'model');
            await retry.getByLabel('Modell und Reasoning').selectOption('gpt-6.2-astra:xhigh');
            await submit(retry, page);
            assert.deepEqual(JSON.parse(fixture('route', 'worker-3', 'timeout')), { model: 'gpt-6.2-sol', effort: 'medium' });
            assert.deepEqual(JSON.parse(fixture('route', 'worker-3', 'incomplete')), { model: 'gpt-6.2-astra', effort: 'xhigh' });
            assert.match(await page.locator('#models').textContent(), /gpt-6.2-astra/);
            assert.match(await page.locator('#quota').textContent(), /12/);
        });

        await t.test('overview, links, gate results, logs, priority and retry', async () => {
            await go();
            await submit(control('start'), page);
            await eventually(() => task('fixture.failure').status === 'failed' && task('fixture.bad-test').status === 'failed' && decision());
            await go();
            await submit(control('stop'), page);
            await eventually(() => snapshot().settings.mode === 'stopped');
            assert.match(await page.locator('#domains').textContent(), /sample/);
            assert.match(await page.locator('#modules').textContent(), /decisions/);
            assert.match(await page.locator('#coverage-status').textContent(), /Blocked.*Tested/);
            assert.match(await page.locator('#tests').textContent(), /failed.*Synthetic gate rejected/s);
            assert.match(await page.locator('#tests').textContent(), /passed/);
            assert.match(await page.locator('#attempts').textContent(), /worker-1.*fixture-/s);
            assert.match(await page.locator('#usage-model').textContent(), /sim-light/);
            assert.match(await page.locator('#usage-totals').textContent(), /300000|400000/);
            assert.match(await taskRow('fixture.schema').textContent(), /[a-f0-9]{40}.*Synthetic fixture complete/s);
            const edge = page.locator('[id="dependency-fixture.catalog"]');
            await edge.getByRole('link', { name: 'fixture.schema' }).click();
            assert.match(page.url(), /#tasks-fixture.schema$/);
            const priority = routeForm(taskRow('fixture.failure'), 'priority');
            await priority.getByLabel('Priorität').fill('4');
            await submit(priority, page);
            assert.equal(task('fixture.failure').priority, 4);
            await submit(routeForm(taskRow('fixture.failure'), 'retry'), page);
            assert.equal(task('fixture.failure').status, 'queued');
        });

        await t.test('decisions, research, release, correction and restart persistence', async () => {
            await go();
            const decisionForm = () => decisionRow().locator('form:has(textarea)');
            await decisionForm().getByLabel('Aktion').selectOption('research');
            await decisionForm().getByLabel('Freitext').fill('Untersuche die synthetischen Belege.');
            await submit(decisionForm(), page);
            assert.equal(decision().status, 'research');
            const research = snapshot().tasks.find(row => row.details.kind === 'research');
            assert.match(research.details.requirements[0], /Untersuche/);
            await control('pilot').getByLabel('Paket-ID').fill(research.id);
            await submit(control('pilot'), page);
            await eventually(() => task(research.id).status === 'done');
            await go();
            await decisionRow().getByText('Entscheidungsverlauf').click();
            assert.match(await decisionRow().textContent(), /research_evidence/);
            await submit(control('stop'), page);
            assert.equal(task('fixture.rules').status, 'blocked');
            await decisionForm().getByLabel('Aktion').selectOption('answer');
            await decisionForm().getByLabel('Freitext').fill('Doppelte Referenz ablehnen.');
            await submit(decisionForm(), page);
            assert.equal(task('fixture.rules').status, 'queued');
            await submit(control('start'), page);
            await eventually(() => task('fixture.followup').status === 'done');
            await go();
            await submit(control('stop'), page);
            await decisionForm().getByLabel('Aktion').selectOption('correct');
            await decisionForm().getByLabel('Freitext').fill('Den ersten Eintrag behalten. Korrigiert.');
            await submit(decisionForm(), page);
            const repairs = snapshot().tasks.filter(row => row.details.kind === 'repair');
            assert.ok(repairs.some(row => row.details.replaces === 'fixture.rules'));
            assert.ok(repairs.some(row => row.details.replaces === 'fixture.followup' && row.dependencies.some(id => id.startsWith('repair.'))));
            await worker('worker-2').getByRole('button', { name: 'Pausieren' }).click();
            await page.waitForURL(/saved=1/);
            const before = snapshot();
            await terminate(dashboard);
            url = await dashboardURL();
            await go();
            const after = snapshot();
            assert.deepEqual(after.counts, before.counts);
            assert.deepEqual(after.settings.overrides, before.settings.overrides);
            assert.equal(after.settings.concurrency, 2);
            assert.equal(after.settings.mode, 'stopped');
            assert.equal(after.decisions[0].answer, 'Den ersten Eintrag behalten. Korrigiert.');
            assert.equal(task('fixture.failure').priority, 4);
            assert.match(await worker('worker-2').textContent(), /paused/);
            assert.equal(await worker('worker-1').getByLabel('Modell und Reasoning').inputValue(), 'gpt-6.2-astra:high');
            assert.match(await page.locator('#profile-routine summary').textContent(), /gpt-6.2-sol \/ medium/);
        });
    } finally {
        await browser?.close();
        await Promise.all([terminate(dashboard), terminate(coordinator)]);
        rmSync(root, { recursive: true, force: true });
    }
});

test('installed dashboard serves live project state over authenticated LAN HTTPS',
    { skip: !process.env.ERP_DASHBOARD_LIVE_URL }, async () => {
        const url = process.env.ERP_DASHBOARD_LIVE_URL;
        const passwordFile = process.env.ERP_DASHBOARD_LIVE_CREDENTIALS || '/etc/erp-orchestrator/dashboard.env';
        const line = readFileSync(passwordFile, 'utf8').match(/^ERP_ORCHESTRATOR_PASSWORD=(.+)$/m);
        assert.ok(line, 'Operator credential must be available to the test process');
        const livePassword = line[1].trim().replace(/^(['"])(.*)\1$/, '$2');
        const browser = await chromium.launch({ args: ['--no-sandbox'] });
        try {
            const context = await browser.newContext({ httpCredentials: { username: 'operator', password: livePassword },
                ignoreHTTPSErrors: true });
            const page = await context.newPage();
            assert.equal((await page.goto(url)).status(), 200);
            assert.match(await page.locator('#overview').textContent(), /Gestoppt.*Vollvergabe ist gesperrt/s);
            assert.match(await page.locator('#tasks').textContent(), /core.foundation/);
            assert.match(await page.locator('#tests').textContent(), /foundation.*Pest/s);
            assert.match(await page.locator('#models').textContent(), /gpt-6.2-sol/);
            assert.equal(await page.locator('#overview').getByRole('button', { name: 'Starten' }).isDisabled(), true);
            const session = (await context.cookies()).find(cookie => cookie.name === 'erp_orchestrator_session');
            assert.equal(session.secure && session.httpOnly && session.sameSite === 'Strict', true);
            await submit(routeForm(page.locator('#overview'), 'dry_run'), page);
            assert.match(await page.getByRole('status').textContent(), /startbereite Aufgaben/);
        } finally { await browser.close(); }
    });
