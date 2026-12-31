const assert = require('node:assert/strict');
const { chromium } = require('playwright');
const { resolve } = require('node:path');

// No server, browser account, external requests or live socket.
(async () => {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || undefined, args: ['--no-sandbox'] });
    try {
        const page = await browser.newPage();
        await page.route('**/*', route => route.abort());
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.setContent(`<section data-web-terminal>
          <p data-terminal-status></p><button data-terminal-connect>Connect</button>
          <button data-terminal-disconnect>Disconnect</button>
          <pre style="line-height:16px" data-terminal-log></pre>
          <form data-terminal-form><input><button>Send</button></form></section>`);
        await page.evaluate(() => {
            window.fetch = async () => ({ok:true,json:async()=>({success:true,data:{ticket:'fixture'}})});
            window.WebSocket = class extends EventTarget {
                static OPEN = 1;
                static CLOSING = 2;
                readyState = 1;
                bufferedAmount = 0;
                constructor() {
                    super();
                    window.fixture = this;
                }
                sent = [];
                send(text) { this.sent.push(text); }
                close() {}
            };
        });
        await page.addScriptTag({path:resolve(__dirname,'../assets/cm-fido-web-terminal.js')});
        const signal = data => page.evaluate(data => window.fixture.dispatchEvent(new MessageEvent('message',{data})),data);
        await signal('ready');
        const input = page.locator('input');
        const send = async text => { await input.fill(text); await page.locator('form button').click(); };
        await send('PASSWD');
        await signal('secret-on');
        assert.equal(await input.evaluate(el=>el.type),'password');
        await send('TestSecret12345');
        assert.ok((await page.evaluate(()=>window.fixture.sent)).includes('TestSecret12345\r'));
        await signal('secret-off');
        assert.equal(await input.evaluate(el=>el.type),'text');
        await send('ACCOUNT EMAIL');
        await signal('secret-on');
        await send('TestSecretABCDE');
        await signal('secret-off');
        await input.fill('alice+test@example.org');
        assert.equal(await input.evaluate(el=>el.type),'text');
        await page.locator('form button').click();
        assert.ok((await page.evaluate(()=>window.fixture.sent)).includes('alice+test@example.org\r'));
        await signal('secret-on');
        assert.equal(await input.evaluate(el=>el.type),'password');
        await send('DEADBEEF123456789ABC');
        await signal('secret-off');
        await send('MAIN');
        const log=await page.locator('pre').innerText();
        assert.ok(log.includes('********') && !log.includes('*********'));
        assert.ok(!log.includes('DEADBEEF123456789ABC'));
        assert.ok(log.includes('PASSWD') && log.includes('MAIN') && !log.includes('TestSecret'));
        await signal('secret-on');
        await input.fill('UnsentSecret');
        await page.locator('[data-terminal-disconnect]').click();
        assert.equal(await input.inputValue(),'');
        assert.equal(await input.evaluate(el=>el.type),'text');
        assert.deepEqual(errors,[]);
        console.log('PASS Web Terminal hides secrets, restores command echo and clears partial secrets on disconnect');
    } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exitCode=1;});
