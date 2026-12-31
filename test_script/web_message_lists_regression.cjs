// Uses the same disposable WordPress site as mail_workspace_ui_regression.cjs.
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { resolve } = require('node:path');
const { chromium } = require('playwright');
const php = (...args) => execFileSync('php', [resolve(__dirname,'fixtures/mail_workspace_web.php'), ...args], {encoding:'utf8'});

(async () => {
    const id = String(JSON.parse(php('setup')).id);
    let browser;
    try {
        const html = php('lists',id);
        assert.doesNotMatch(html,/Warning:|Fatal error:|database error/);
        browser = await chromium.launch({executablePath:process.env.CHROMIUM_PATH,args:['--no-sandbox']});
        const page = await browser.newPage();
        await page.route('**/*', route => route.abort());
        await page.setContent(html);
        await page.addStyleTag({path:resolve(__dirname,'../assets/cm-fido-netmail.css')});
        await page.locator('#js8-outbox summary').click();
        const tables = page.locator('.mailbox-list');
        const names = await tables.evaluateAll(nodes=>nodes.map(node=>node.getAttribute('aria-label')));
        assert.deepEqual(names, ['Packet bulletin areas','Packet bulletins','Packet bulletins','Echomail','Saved drafts',
            'APRS messages','APRS messages','APRS messages','JS8 Outbox','Contact Sysop','Posts awaiting approval']);
        for (const width of [1280,360]) {
            await page.setViewportSize({width,height:800});
            for (const table of await tables.all()) {
                const label = await table.getAttribute('aria-label');
                assert.ok(await table.evaluate(el=>el.scrollWidth <= el.clientWidth+1),label+' overflow at '+width);
                const headings = await table.locator('th').allTextContents();
                for (const row of await table.locator('tbody tr').all()) {
                    assert.deepEqual(await row.locator('td').evaluateAll(cells=>cells.map(c=>c.dataset.label)),headings);
                }
                assert.equal(await table.locator('td').first().evaluate(c=>getComputedStyle(c).display),width===360?'block':'table-cell');
            }
            console.log('PASS: All eleven message lists at',width);
        }
        assert.equal(await tables.nth(0).locator('input[type=checkbox]').count(),2);
        assert.match(await tables.nth(1).locator('a').getAttribute('href'),/WEBTEST\/12\//i);
        assert.match(await tables.nth(2).locator('a').getAttribute('href'),/cm_fido_messages=unread/);
        assert.match(await tables.nth(3).locator('a').getAttribute('href'),/echomail\/999.HN_TEST\/.*cm_fido_messages=unread/i);
        assert.equal(await page.locator('input[value=cm_fido_contact_sysop]').count(),1);
        assert.equal(await tables.nth(4).locator('button[value=delete]').count(),1);
        assert.match(await tables.nth(5).locator('a').getAttribute('href'),/W1ABC\//);
        assert.match(await tables.nth(6).innerText(),/Expired/);
        assert.equal(await tables.nth(7).locator('tbody tr').count(),2);
        assert.deepEqual(await tables.nth(8).locator('button').allTextContents(),['Cancel #11']);
        assert.match(await tables.nth(8).innerText(),/Personal Mail #43/);
        assert.match(await tables.nth(9).innerText(),/Hello <img src=x>/);
        assert.equal(await tables.locator('img').count(),0);
        assert.deepEqual(await tables.nth(10).locator('button').allTextContents(),['Approve','Reject']);
        for (const index of [4,8,10]) assert.equal(await tables.nth(index).locator('input[name=_wpnonce]').count(),1);
        console.log('PASS: Links, preferences, status, escaping and protected form controls');
    } finally {
        if (browser) await browser.close();
        php('cleanup',id);
    }
})().catch(error=>{console.error(error);process.exitCode=1;});
