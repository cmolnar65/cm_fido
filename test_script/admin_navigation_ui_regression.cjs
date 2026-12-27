// Render registered WordPress tasks, then exercise navigation without a network connection.
const { chromium } = require('playwright');
const { execFileSync } = require('node:child_process');
const { resolve } = require('node:path');
const assert = require('node:assert/strict');
const root = resolve(__dirname, '..');
(async () => {
    const markup = execFileSync('php', [resolve(__dirname, 'admin_navigation_regression.php')],
        { encoding:'utf8', env:{...process.env, BBS_TEST_HTML:'1'} });
    const browser = await chromium.launch({executablePath:process.env.CHROMIUM_PATH || undefined, args:['--no-sandbox']});
    try {
        const page = await browser.newPage({viewport:{width:360,height:800}});
        page.setDefaultTimeout(4000);
        await page.setContent(markup);
        await page.addStyleTag({path:resolve(root,'assets/admin-navigation.css')});
        await page.addScriptTag({path:resolve(root,'assets/admin-navigation.js')});
        const finder = page.locator('.bbs-find');
        await finder.locator('summary').press('Enter');
        const query = finder.locator('input');
        for (const [term, target] of [['SMTP','#cm-fido-isp-mail'],['emergency','#bbs-emergency'],
            ['NODES','#bbs-port-1'],['Bulletin Quarantine spool','#axip-spool'],['Hamlib','cm-fido-worker-status']]) {
            await query.fill(term);
            const links = await finder.locator('li:visible a').evaluateAll(list => list.map(a=>a.href));
            assert(links.some(href=>href.includes(target)),term);
        }
        await query.fill('xyzzynone');
        assert.equal(await finder.locator('li:visible').count(),0);
        await query.fill('');
        assert(await finder.locator('li:visible').count()>=44);
        assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
        await page.evaluate(()=>{location.hash='bbs-port-1';});
        await page.waitForSelector('#bbs-port-1[open]');
        const payload = await page.locator('#bbs-port-1 form').evaluate(form=>Object.fromEntries(new FormData(form)));
        assert.equal(payload['cm_fido_packet_mail_config[port1][paclen]'],'128');
        assert.equal(payload['cm_fido_packet_mail_config[port1][retries]'],'7');
        assert(payload._wpnonce);
        const field = page.locator('#bbs-port-1 input[name$="[paclen]"]');
        assert(!(await field.isVisible()));
        await field.evaluate(el=>{el.setCustomValidity('invalid'); el.checkValidity();});
        assert(await field.isVisible());
        console.log('PASS: Keyboard search, old names, narrow layout, anchors and advanced field validation');
    } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exitCode=1;});
