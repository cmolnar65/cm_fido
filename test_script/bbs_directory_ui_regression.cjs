const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { readFileSync } = require('node:fs');
const { resolve } = require('node:path');
const { chromium } = require('playwright');

(async () => {
    const path = '/anythinggoes/packet/bbs-directory/';
    const stylesheet = readFileSync(resolve(__dirname, '../assets/cm-fido-netmail.css'), 'utf8');
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || undefined, args: ['--no-sandbox'] });
    try {
        const page = await browser.newPage();
        await page.route('**/*', async route => {
            const url = new URL(route.request().url());
            if (url.pathname.endsWith('/cm-fido-netmail.css')) {
                return route.fulfill({ body: stylesheet, contentType: 'text/css' });
            }
            if (url.pathname !== path) return route.abort();
            const body = execFileSync('php', [resolve(__dirname, 'fixtures/bbs_directory_page.php'), url.search.slice(1)],
                { encoding: 'utf8' });
            await route.fulfill({ body, contentType: 'text/html; charset=utf-8' });
        });

        for (const width of [1440, 390, 320]) {
            await page.setViewportSize({ width, height: 860 });
            await page.goto('https://fixture.invalid' + path);
            const main = page.getByRole('main');
            const heading = main.getByRole('heading', { name: 'World BBS Directory' });
            const search = main.getByRole('searchbox');
            const table = main.getByRole('table');
            const [headingBox, searchBox, tableBox, mainBox] = await Promise.all(
                [heading, search, table, main].map(locator => locator.boundingBox())
            );

            assert.ok(searchBox.y >= headingBox.y + headingBox.height, 'Search must be below the directory heading');
            assert.ok(tableBox.y >= searchBox.y + searchBox.height, 'Table must be below the search form');
            assert.ok(tableBox.x >= mainBox.x && tableBox.x + tableBox.width <= mainBox.x + mainBox.width,
                'Table must fit inside the directory');
            assert.ok(tableBox.x + tableBox.width <= width, 'Table must fit in the viewport');
            assert.equal(await table.locator('th, td').evaluateAll(cells =>
                cells.every(cell => cell.scrollWidth <= cell.clientWidth)), true, 'Long station details must fit inside their cells');

            const headers = table.getByRole('columnheader');
            assert.deepEqual(await headers.allTextContents(), ['Callsign', 'Country', 'Listing details']);
            const columnWidths = await headers.evaluateAll(cells => cells.map(cell => cell.getBoundingClientRect().width));
            assert.ok(columnWidths[2] + 1 >= tableBox.width / 2, 'Listing details should get at least half the table width');
            for (const header of await headers.all()) assert.equal(await header.isVisible(), true);
            assert.equal(await table.locator('tbody tr').count(), 50);
            const firstStation = table.getByRole('row', { name: /LU1DBQ ARGENTINA/ });
            assert.equal(await firstStation.count(), 1);
            assert.match(await firstStation.getByRole('cell').last().innerText(), /\nAlternate access at/);
            assert.equal(await table.getByRole('rowheader', { name: 'K1A01', exact: true }).count(), 1);
            console.log(`PASS: ${width}px directory shows labeled columns and one row per station without overflow`);
        }

        const search = page.getByRole('searchbox', { name: 'Search by callsign, country or listing details' });
        await search.fill('United States');
        await search.press('Enter');
        await page.waitForURL(url => url.searchParams.get('bbs_search') === 'United States');
        const table = page.getByRole('main').getByRole('table');
        assert.equal(await table.locator('tbody tr').count(), 50);
        assert.equal(await table.getByRole('rowheader', { name: 'LU1DBQ' }).count(), 0);
        await page.getByRole('link', { name: 'Next', exact: true }).click();
        await page.waitForURL(url => url.searchParams.get('directory_page') === '2');
        assert.equal(new URL(page.url()).searchParams.get('bbs_search'), 'United States');
        assert.equal(await table.locator('tbody tr').count(), 1);
        const longerCallsign = table.getByRole('rowheader', { name: 'K1ZZZ-7' });
        assert.equal(await longerCallsign.count(), 1);
        assert.equal(await longerCallsign.evaluate(cell => cell.scrollWidth <= cell.clientWidth), true);
        console.log('PASS: Directory search and pagination preserve station rows and the search query');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
