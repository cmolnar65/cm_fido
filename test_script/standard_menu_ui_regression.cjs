const {chromium} = require('playwright');
const {execFileSync} = require('node:child_process');
const assert = require('node:assert/strict');
const path = require('node:path');
const pages = JSON.parse(execFileSync('php',[path.join(__dirname,'web_games_regression.php')], {
    env:{...process.env,BBS_MENU_HTML:'1'},encoding:'utf8'
}));
(async () => {
    const browser = await chromium.launch({executablePath:process.env.CHROMIUM_PATH || undefined,args:['--no-sandbox']});
    try {
        for (const width of [360,1200]) {
            const page = await browser.newPage({viewport:{width,height:800}});
            await page.route('**/*', route=>route.abort());
            for (const [id,html] of Object.entries(pages)) {
                await page.setContent('<!doctype html><meta charset="utf-8">'+html);
                await page.addStyleTag({path:path.join(__dirname,'../assets/cm-fido-netmail.css')});
                const menu=page.locator('.agb-menu');
                const labels=await menu.locator('.cm-fido-bbs-card-title').allTextContents();
                if (id==='home') assert.deepEqual(labels,['File Areas','Messaging','Doors','Chat','Utilities']);
                if (id==='messaging') assert.deepEqual(labels,['Combined Inbox','Compose','Sent & Queued','New Public Posts','Echomail Areas','Packet Bulletins','Offline Mail','Mail Tools']);
                if (id==='mailbox') assert.match(await menu.getByText('JS8',{exact:true}).locator('..').getAttribute('href'),/mode=JS8/);
                if (id==='ops') assert.ok(labels.includes('User management'));
                if (id==='chat') assert.match(await menu.getByText('Local Chat',{exact:true}).locator('..').getAttribute('href'),/room=bbs-local/);
                if (id!=='home') assert.equal(await menu.getByRole('link',{name:'Back',exact:true}).count(),1);
                assert.ok(await menu.locator('a').evaluateAll(links=>links.length>0 && links.every(link=>
                    link.href && link.getBoundingClientRect().right<=innerWidth && link.scrollWidth<=link.clientWidth+1)),id);
            }
            console.log('PASS: Web menus at '+width+'px');
            await page.close();
        }
    } finally { await browser.close(); }
})().catch(e=>{console.error(e);process.exitCode=1;});
