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
        for (const launch of ['door-on','door-general-on','terminal','exit']) {
            const page = await browser.newPage();
            await page.route('**/*', route => route.fulfill({body:'Games',contentType:'text/html'}));
            await page.goto('https://fixture.invalid/terminal/');
            await page.setContent(`<a data-games-return href="/?games=1">Games</a>
                <section data-web-terminal data-game-door="${launch==='terminal'?'':'door-1234567890abcdef'}">
                <button data-terminal-connect></button><button data-terminal-disconnect>Exit</button>
                <pre data-terminal-log></pre><p data-terminal-status></p>
                <form data-terminal-form><input><button></button></form></section>`);
            await page.evaluate(()=>{
                window.fetch=async()=>({ok:true,json:async()=>({success:true,data:{ticket:'fixture'}})});
                window.WebSocket=class extends EventTarget {
                    constructor(){super();window.mockSession=this;}
                    close(){}
                };
            });
            await page.addScriptTag({path:path.join(__dirname,'../assets/cm-fido-web-terminal.js')});
            await page.waitForFunction(()=>window.mockSession);
            if (launch==='exit') await page.locator('[data-terminal-disconnect]').click();
            else await page.evaluate(mode=>{
                for (const data of [mode==='terminal'?'door-on':mode,'door-off']) {
                    window.mockSession.dispatchEvent(new MessageEvent('message',{data}));
                }
            },launch);
            if (launch==='terminal') assert.equal(page.url(),'https://fixture.invalid/terminal/');
            else await page.waitForURL('https://fixture.invalid/?games=1',{timeout:4000});
            console.log('PASS: game exit destination',launch);
            await page.close();
        }
    } finally { await browser.close(); }
})().catch(error=>{console.error(error); process.exitCode=1;});
