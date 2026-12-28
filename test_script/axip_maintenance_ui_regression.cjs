const { chromium } = require('playwright');
const { execFileSync } = require('node:child_process');
const { resolve } = require('node:path');
const assert = require('node:assert/strict');

(async () => {
    const browser = await chromium.launch({executablePath:process.env.CHROMIUM_PATH || undefined,args:['--no-sandbox']});
    try {
        const page = await browser.newPage();
        page.setDefaultTimeout(5000);
        await page.setContent(execFileSync('php',['-r',`
            require getenv("CM_FIDO_TEST_WP_ROOT")."/wp-load.php";
            CM_FIDO_AXIP_Maintenance_Admin::controls();
        `],{encoding:'utf8'}));
        await page.evaluate(() => {
            window.commands = [];
            let job = {state:'idle'};
            window.fetch = async (_, {body}) => {
                if (!body.get('_ajax_nonce') || body.get('action') !== 'cm_fido_axip_maintenance') throw Error('Missing credentials');
                const cmd = body.get('command');
                window.commands.push(cmd);
                if (cmd === 'start' && (body.get('peer') === 'KO4YAW-15' || body.get('operation') === 'delete')) {
                    job = {id:'test',operation:body.get('operation'),state:'preview',scanned:1400,total:900,done:0,skipped:0,counts:{protected:500}};
                }
                if (cmd === 'approve' && body.get('id') === 'test') {
                    if (job.operation === 'delete' && body.get('confirm_delete') !== '1') throw Error('Missing delete confirmation');
                    job.state = 'waiting';
                }
                if (cmd === 'cancel') job.state = 'cancelled';
                return {json:async()=>({success:true,data:{job,rows:cmd==='report' ? [{peer:'KO4YAW-15',reason:'<b>protected</b>'}] : undefined}})};
            };
        });
        await page.addScriptTag({path:resolve(__dirname,'../assets/cm-fido-axip-maintenance.js')});
        await page.locator('summary').first().click();
        await page.fill('[name=peer]','KO4YAW-15');
        await page.click('button[type=submit]');
        await page.click('[data-report]');
        assert.equal(await page.locator('[data-rows] b').count(),0);
        assert.match(await page.textContent('[data-rows]'),/KO4YAW-15/);
        page.once('dialog',dialog=>dialog.accept());
        await page.click('[data-approve]');
        await page.waitForSelector('[role=status]:has-text("waiting")');
        await page.click('[data-cancel]');
        await page.waitForSelector('[role=status]:has-text("cancelled")');
        assert.deepEqual((await page.evaluate(()=>window.commands)).filter(c=>c!=='status'),['start','report','approve','cancel']);
        await page.selectOption('[name=operation]', 'delete');
        await page.click('button[type=submit]');
        page.once('dialog', dialog => {
            assert.match(dialog.message(), /Permanently delete 900 archived files/);
            return dialog.accept();
        });
        await page.getByRole('button', {name:'Permanently delete archived files'}).click();
        await page.waitForSelector('[role=status]:has-text("waiting")');
        console.log('PASS maintenance preview, safe report, approval, cancellation and explicit archive deletion');
    } finally { await browser.close(); }
})().catch(error=>{ console.error(error); process.exitCode=1; });
