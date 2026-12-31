// Navigate real WordPress-rendered HTML. Fulfill every request locally.
const { chromium } = require('playwright');
const { execFileSync } = require('node:child_process');
const { resolve } = require('node:path');
const assert = require('node:assert/strict');
(async () => {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || undefined, args: ['--no-sandbox'] });
    try {
        const page = await browser.newPage({ viewport: { width: 360, height: 800 } });
        page.setDefaultTimeout(12000);
        await page.route('**/*', async route => {
            const url = new URL(route.request().url());
            const match = url.pathname.match(/\/help\/(?:([a-z0-9-]+)\/)?$/);
            if (!match) return route.abort();
            const body = execFileSync('php', [resolve(__dirname, 'online_help_regression.php'),
                match[1] || '', url.searchParams.get('help_search') || ''],
                { encoding: 'utf8', env: { ...process.env, BBS_TEST_HELP_HTML: '1' } });
            await route.fulfill({ body, contentType: 'text/html; charset=utf-8' });
        });
        await page.goto('https://fixture.invalid/help/');
        await page.getByRole('link',{name:'Menu guide',exact:true}).click();
        await page.getByText(/Utilities > Web Terminal opens a session/).waitFor();
        await page.getByRole('link',{name:'Help index'}).click();
        const search = page.getByRole('searchbox', { name: 'Search topics and commands' });
        await search.fill('@ALLCALL cooldown');
        await search.press('Enter');
        await page.waitForURL('**/help/?help_search=*');
        assert.equal(await page.locator('dt a[href$="/help/doors/"]').count(), 0);
        await page.locator('dt a[href$="/help/js8-status/"]').click();
        await page.locator('article').getByText(/RIG.GET_HEALTH/).first().waitFor();
        await page.locator('article a[href$="/help/radio/"]').click();
        await page.getByRole('heading', { name: 'KISS, VARA and AX/IP' }).waitFor();
        await page.getByRole('link', { name: 'Help index' }).click();
        await page.locator('dt a[href$="/help/mailbox/"]').waitFor();
        assert.equal(await page.locator('a[href$="/help/sysop/"]').count(), 0);
        await page.getByRole('link', { name: 'Games', exact: true }).click();
        await page.getByRole('link', { name: 'Signal Fleet - HELP GAME FLEET' }).click();
        await page.getByRole('heading', { name: 'Signal Fleet', exact: true }).waitFor();
        await page.getByRole('link', { name: 'Games', exact: true }).click();
        await search.fill('Signal Fleet');
        await search.press('Enter');
        await page.waitForURL('**/help/?help_search=*');
        await page.getByRole('link', { name: 'Signal Fleet', exact: true }).click();
        await page.getByRole('heading', { name: 'Signal Fleet', exact: true }).waitFor();
        await page.getByText('GAME NEW SOLO', { exact: true }).waitFor();
        const lobby = await page.getByRole('link', { name: 'Open Signal Fleet' }).getAttribute('href');
        assert.match(lobby, /\/fleet\/$|[?&]cm_fido_route=fleet$/);
        console.log('PASS: Signal Fleet search, article, commands and lobby link');
        console.log('PASS: Caller keyword search, related articles and return to public index');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
