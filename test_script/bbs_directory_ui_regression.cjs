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
            const region = main.getByRole('region', { name: 'World BBS Directory' });
            const [headingBox, searchBox, tableBox, regionBox, mainBox] = await Promise.all(
                [heading, search, table, region, main].map(locator => locator.boundingBox())
            );

            assert.ok(searchBox.y >= headingBox.y + headingBox.height, 'Search must be below the directory heading');
            assert.ok(tableBox.y >= searchBox.y + searchBox.height, 'Table must be below the search form');
            assert.ok(regionBox.x >= mainBox.x && regionBox.x + regionBox.width <= mainBox.x + mainBox.width,
                'Table region must fit inside the directory');
            assert.ok(regionBox.x + regionBox.width <= width, 'Table region must fit in the viewport');
            if (width < 560) {
                assert.ok(await region.evaluate(node => node.scrollWidth > node.clientWidth),
                    'Narrow screens can scroll the table within its own region');
                await region.focus();
                assert.equal(await region.evaluate(node => node === document.activeElement), true);
            } else {
                assert.ok(tableBox.x + tableBox.width <= width, 'The full table must fit on desktop');
            }
            assert.equal(await table.locator('th, td').evaluateAll(cells =>
                cells.every(cell => cell.scrollWidth <= cell.clientWidth)), true, 'Long station details must fit inside their cells');

            const headers = table.getByRole('columnheader');
            assert.deepEqual(await headers.allTextContents(), ['Callsign', 'Country', 'BBS route', 'Hostname or IP', 'Port', 'Software', 'City']);
            for (const header of await headers.all()) assert.equal(await header.isVisible(), true);
            assert.equal(await table.locator('tbody tr').count(), 50);
            const firstStation = table.getByRole('row', { name: /LU1DBQ ARGENTINA/ });
            assert.equal(await firstStation.count(), 1);
            const fields = firstStation.getByRole('cell');
            const route = fields.nth(1).getByRole('listitem');
            assert.deepEqual(await route.allTextContents(), ['LU1DBQ.#MOR.BA.ARG.SOAM']);
            assert.equal(await route.first().getAttribute('value'), '1', 'The second access entry has no advertised route');
            assert.deepEqual(await fields.nth(2).getByRole('listitem').allTextContents(), ['bbs.example.test', 'longhost'.repeat(7) + '.example.test']);
            assert.deepEqual(await fields.nth(3).getByRole('listitem').allTextContents(), ['6300', '8010']);
            assert.deepEqual(await fields.nth(4).getByRole('listitem').allTextContents(), ['2-6L', '5']);
            assert.deepEqual(await fields.nth(5).getByRole('listitem').allTextContents(), ['moron', 'el palomar']);
            const sparse = table.getByRole('row', { name: /K1A01 UNITED STATES OF AMERICA/ });
            assert.deepEqual(await sparse.getByRole('cell').allTextContents(), ['UNITED STATES OF AMERICA', '', '', '', '', 'Mid-Atlantic']);
            console.log(`PASS: ${width}px directory shows labeled columns and one row per station without page overflow`);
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
