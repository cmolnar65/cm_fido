// Exercise the authenticated WordPress page with an off-air log fixture.
const { chromium } = require('playwright');
const { execFileSync } = require('node:child_process');
const { resolve } = require('node:path');
const assert = require('node:assert/strict');
(async () => {
    const fixture = resolve(__dirname, 'fixtures/retention_page.php');
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || undefined, args: ['--no-sandbox'] });
    try {
        const page = await browser.newPage({ viewport: { width: 400, height: 800 } });
        let actor = 'sysop';
        await page.route('**/*', async route => {
            if (!route.request().isNavigationRequest()) return route.abort();
            const url = new URL(route.request().url());
            assert.equal(url.hostname, 'fixture.invalid');
            const body = execFileSync('php', [fixture, actor, url.searchParams.get('worker_preview') || '0'], { encoding: 'utf8' });
            await route.fulfill({ status: body.startsWith('DENIED') ? 403 : 200, body, contentType: 'text/html; charset=utf-8' });
        });
        const url = 'https://fixture.invalid/wp-admin/admin.php?page=cm-fido-retention';
        await page.goto(url);
        await page.getByRole('heading', { name: 'Retention and cleanup' }).waitFor();
        assert.equal(await page.getByLabel('Packet and BinkP worker log age (days)').inputValue(), '30');
        assert.equal(await page.getByRole('button', { name: 'Run housekeeping now' }).count(), 0);
        await page.getByRole('link', { name: 'Preview worker-managed files and logs' }).press('Enter');
        const row = page.getByRole('row').filter({ hasText: 'AX/IP log records' });
        assert.equal(await row.getByRole('cell').first().innerText(), '1');
        assert.match(await row.getByRole('cell').nth(1).innerText(), /UTC|\d{4}-\d{2}-\d{2}/);
        assert.equal(await page.getByText('private fixture', { exact: true }).count(), 0);
        actor = 'caller';
        const denied = await page.goto(url + '&worker_preview=1');
        assert.equal(denied.status(), 403);
        await page.getByText(/Sysop access required/).waitFor();
        assert.equal(await page.getByRole('button', { name: 'Save retention policy' }).count(), 0);
        console.log('PASS: Keyboard navigation previews counts and ages and protects the retention screen from callers');
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
