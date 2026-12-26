// Exercise the WordPress-generated controls with a simulated AJAX endpoint.
const { chromium } = require('playwright');
const { execFileSync } = require('node:child_process');
const { resolve } = require('node:path');
const assert = require('node:assert/strict');
const root = resolve(__dirname, '..');

(async () => {
    const browser = await chromium.launch({ executablePath:process.env.CHROMIUM_PATH || undefined, headless:true, args:['--no-sandbox'] });
    try {
        for (const restore of [false, true]) {
            const controls = execFileSync('php', ['-r', `
                require getenv("CM_FIDO_TEST_WP_ROOT")."/wp-load.php";
                CM_FIDO_AXIP_Bulk::controls(${restore});
            `], { encoding:'utf8' });
            const page = await browser.newPage();
            page.setDefaultTimeout(5000);
            await page.setContent(controls + '<input type="checkbox" data-spool-all><input type="checkbox" data-spool-frame value="first">');
            await page.evaluate(() => {
                window.moves = [];
                window.fetch = async (_, {body}) => {
                    if (!body.get('_ajax_nonce') || body.get('action') !== 'cm_fido_axip_bulk') throw Error('Missing credentials');
                    const respond = data => ({ ok:true, json:async()=>({success:true,data}) });
                    if (body.get('step') === 'preview') {
                        if (body.get('scope') === 'selected') {
                            if (body.get('selected[]') !== 'first') throw Error('Missing checked file');
                            return respond({scanned:1,protected:0,excluded:0,review:0,counts:{SABM:1},holds:{},tickets:['single'],next:''});
                        }
                        const n = Number(body.get('cursor'));
                        return respond({scanned:100,protected:0,excluded:0,review:0,counts:{SABM:100},holds:{},
                            tickets:[n*2,n*2+1],next:n<13 ? String(n+1) : ''});
                    }
                    window.moves.push(body.get('ticket'));
                    return respond({moved:50,skipped:0});
                };
            });
            await page.addScriptTag({path:resolve(root,'assets/cm-fido-axip-bulk.js')});
            const preview = page.getByText('Preview matches');
            const apply = page.locator('[data-apply]');
            await page.check('[data-spool-all]');
            await preview.click();
            assert.equal(await apply.textContent(), (restore?'Restore':'Archive')+' 1 matching file');
            await page.selectOption('[name=scope]', 'all');
            assert.equal(await apply.isVisible(), false);
            await preview.click();
            assert.equal(await apply.textContent(), (restore?'Restore':'Archive')+' 1400 matching files');
            page.once('dialog', dialog => dialog.dismiss());
            await apply.click();
            assert.deepEqual(await page.evaluate(()=>window.moves),[]);
            page.once('dialog', dialog => dialog.accept());
            await apply.click();
            await page.getByText(/Finished.*1400 moved/).waitFor();
            assert.equal(await page.evaluate(()=>new Set(window.moves).size),28);
            console.log('PASS bulk '+(restore?'restore':'archive')+' selection, preview, cancel and 28 confirmed batches');
            await page.close();
        }
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode=1; });
