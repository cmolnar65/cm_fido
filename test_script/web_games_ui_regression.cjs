// Use disposable WordPress markup and intercept navigation locally.
const {chromium} = require('playwright');
const {execFileSync} = require('node:child_process');
const assert = require('node:assert/strict');
const path = require('node:path');
(async () => {
    const html = execFileSync('php', [path.join(__dirname, 'web_games_regression.php')], {
        encoding:'utf8', env:{...process.env, BBS_GAME_HTML:'1'}
    });
    const browser = await chromium.launch({executablePath:process.env.CHROMIUM_PATH || undefined, args:['--no-sandbox']});
    try {
        for (const width of [360, 1200]) {
            const page = await browser.newPage({viewport:{width, height:800}});
            let launch;
            await page.route('**/*', async route => {
                launch = route.request();
                await route.fulfill({body:'OK',contentType:'text/html'});
            });
            await page.setContent('<!doctype html><meta charset="utf-8">' + html);
            await page.addStyleTag({path:path.join(__dirname, '../assets/cm-fido-netmail.css')});
            assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth), true);
            assert.equal(await page.getByRole('button', {name:/^Play /}).count(), 3);
            assert.match(await page.getByRole('link',{name:'Play Signal Fleet'}).getAttribute('href'), /fleet/);
            const choice = width === 360 ? 'Tic-Tac-Toe' : 'Space Race';
            await page.getByRole('button',{name:'Play ' + choice}).click();
            assert.equal(launch.method(),'POST');
            assert.match(launch.url(), /^https:.*(terminal\/|cm_fido_route=web-terminal)/);
            const form = new URLSearchParams(launch.postData());
            assert.ok(form.get('_game_nonce'));
            assert.equal(form.get('game_door'), width === 360 ? 'door-1234567890abcdef' : 'door-0000000000000001');
            console.log('PASS: Games layout and direct launch at width',width);
            await page.close();
        }
    } finally { await browser.close(); }
})().catch(error=>{console.error(error); process.exitCode=1;});
