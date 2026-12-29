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
        const manual = page.locator('#axip-maintenance');
        const schedule = page.locator('#cm-fido-queue-schedule');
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
        await manual.locator('summary').first().click();
        await manual.locator('[name=peer]').fill('KO4YAW-15');
        await manual.locator('button[type=submit]').click();
        await page.click('[data-report]');
        assert.equal(await page.locator('[data-rows] b').count(),0);
        assert.match(await page.textContent('[data-rows]'),/KO4YAW-15/);
        page.once('dialog',dialog=>dialog.accept());
        await page.click('[data-approve]');
        await page.waitForSelector('[role=status]:has-text("waiting")');
        await page.click('[data-cancel]');
        await page.waitForSelector('[role=status]:has-text("cancelled")');
        assert.deepEqual((await page.evaluate(()=>window.commands)).filter(c=>c!=='status'),['start','report','approve','cancel']);
        await manual.locator('[name=operation]').selectOption('delete');
        await manual.locator('button[type=submit]').click();
        page.once('dialog', dialog => {
            assert.match(dialog.message(), /Permanently delete 900 archived files/);
            return dialog.accept();
        });
        await page.getByRole('button', {name:'Permanently delete archived files'}).click();
        await page.waitForSelector('[role=status]:has-text("waiting")');
        await schedule.locator('summary').first().click();
        assert.equal(await schedule.locator('[name=operation]').inputValue(), 'off');
        await schedule.getByLabel('Action').selectOption('delete');
        await schedule.getByLabel('Run every (minutes)').fill('17');
        await schedule.getByLabel('Allow permanent deletion when Delete is selected').check();
        const form = await schedule.locator('form').evaluate(node => Object.fromEntries(new FormData(node)));
        assert(form._wpnonce && form.operation === 'delete' && form.minutes === '17' && form.confirm_delete === 'yes');
        console.log('PASS maintenance preview, safe report, approval, cancellation and explicit archive deletion');
    } finally { await browser.close(); }
})().catch(error=>{ console.error(error); process.exitCode=1; });
