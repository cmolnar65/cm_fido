// Exercise real WordPress forms and a terminal session against disposable storage.
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { resolve } = require('node:path');
const { chromium } = require('playwright');
const fixture = resolve(__dirname, 'fixtures/mail_workspace_web.php');
const php = (...args) => execFileSync('php', [fixture, ...args], { encoding: 'utf8' });

(async () => {
    const first = JSON.parse(php('setup'));
    let second;
    let browser;
    try {
        second = JSON.parse(php('setup'));
        browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || undefined, args: ['--no-sandbox'] });
        const page = await browser.newPage({ viewport: { width: 390, height: 800 } });
        page.setDefaultTimeout(8000);
        let caller = first;
        await page.route('**/*', async route => {
            const request = route.request();
            if (new URL(request.url()).pathname.endsWith('/assets/cm-fido-ansi-message.js')) {
                return route.fulfill({path:resolve(__dirname,'../assets/cm-fido-ansi-message.js'),contentType:'application/javascript'});
            }
            if (!request.isNavigationRequest()) return route.abort();
            const url = new URL(request.url());
            assert.equal(url.hostname, 'fixture.invalid');
            const payload = Buffer.from(JSON.stringify({
                path: url.pathname, query: url.search.slice(1), method: request.method(), body: request.postData() || '',
            })).toString('base64');
            const html = php('request', String(caller.id), payload);
            if (html.startsWith('FIXTURE_REDIRECT ')) {
                const [location, status] = JSON.parse(html.slice('FIXTURE_REDIRECT '.length));
                return route.fulfill({ status, headers: { location } });
            }
            return route.fulfill({ body: html, contentType: 'text/html; charset=utf-8' });
        });
        const url = query => new URL('?' + query, first.home).href;
        const selectView = async (view, label) => {
            const button = view.getByRole('button',{name:label,exact:true});
            await button.click();
            assert.equal(await button.getAttribute('aria-pressed'),'true');
            assert.equal(await view.locator('button[aria-pressed=true]').count(),1);
            const panel = view.locator('[data-panel]:visible');
            assert.equal(await panel.count(),1);
            return panel.textContent();
        };
        const checkNetmailViews = async selector => {
            const view = page.locator('.cm-fido-ansi');
            const expected = 'Fixture original body <img src=x> &#27;';
            assert.equal(await view.locator(selector).count(),3);
            assert.equal(await view.locator('img').count(),0);
            assert.doesNotMatch(await view.textContent(),/[\x1b\u009b]|hidden fixture metadata/);
            const art = view.locator('.ansi-art:visible');
            assert.equal(await art.textContent(),expected);
            assert.deepEqual(await art.locator('span').first().evaluate(el=>{
                const style = getComputedStyle(el);
                return [style.color,style.backgroundColor,style.textDecorationLine];
            }),['rgb(170, 85, 0)','rgb(0, 0, 170)','underline']);
            assert.equal(await selectView(view,'Show plain text'),expected);
            assert.equal(await selectView(view,'Show original text'),'␛[4;33;44mFixture original body␛[0m <img src=x> &#27;');
            assert.equal(await selectView(view,'Show ANSI'),expected);
            assert.ok(await art.isVisible());
        };
        await page.goto(first.home);
        await page.getByRole('link', { name: 'Take the first-login tour' }).click();
        await page.getByRole('heading', { name: /Display/ }).waitFor();
        await page.getByRole('link', { name: 'Next' }).click();
        await page.getByRole('heading', { name: /Navigation/ }).waitFor();
        await page.getByRole('button', { name: 'Skip tour' }).click();
        await page.getByRole('link', { name: 'Replay tour' }).waitFor();
        assert.equal(await page.getByRole('link', { name: 'Take the first-login tour' }).count(), 0);
        assert.match(php('terminal', String(first.id), 'GUIDE TOUR 4'), /Station services/);
        assert.match(php('terminal', String(second.id)), /GUIDE TOUR covers/);
        assert.doesNotMatch(php('terminal', String(second.id)), /GUIDE TOUR covers/);
        console.log('PASS: First-login tour steps, persistent dismissal and terminal replay');

        php('echo', String(first.id));
        const checkEcho = async (selector, columns) => {
            await page.addStyleTag({path:resolve(__dirname,'../assets/cm-fido-netmail.css')});
            const table = page.locator(selector);
            assert.deepEqual(await table.locator('th').allTextContents(), columns);
            assert.deepEqual(await table.locator('tbody tr').first().locator('td').evaluateAll(
                cells => cells.map(cell => cell.dataset.label)), columns);
            for (const width of [1280,360]) {
                await page.setViewportSize({width,height:800});
                assert.equal(await table.locator('td').first().evaluate(el=>getComputedStyle(el).display),width===360?'block':'table-cell');
                assert.ok(await table.evaluate(el=>el.scrollWidth<=el.clientWidth+1 && el.getBoundingClientRect().right<=innerWidth));
            }
        };
        await page.goto(new URL('echomail/',first.home).href);
        await checkEcho('.echo-areas',['Area','Description','Unread','Total','Preferences']);
        await page.addScriptTag({path:resolve(__dirname,'../assets/cm-fido-area-preferences.js')});
        const area = page.locator('.echo-areas tr').filter({hasText:'Fixture discussions'});
        assert.equal(await area.locator('.mailbox-unread').innerText(),'2');
        for (const field of ['subscriptions','downloads']) {
            const box = area.locator('input[name="'+field+'[]"]');
            for (const choice of ['all','none']) {
                await page.locator('[data-area-column="'+field+'"] [data-check="'+choice+'"]').click();
                assert.equal(await box.isChecked(),choice==='all');
            }
        }
        await area.locator('a').click();
        await checkEcho('.echo-messages',['Msg #','Started by','Subject','Latest post','Messages']);
        assert.equal(await page.locator('.echo-messages time').innerText(),'1998-01-03 17:42');
        assert.equal(await page.locator('.cm-fido-echo-message-count').innerText(),'2');
        assert.match(await page.locator('.echo-messages a').getAttribute('href'),/thread\/1\/$/);
        await page.getByRole('button',{name:'Show all messages'}).click();
        await page.getByRole('button',{name:'Group replies'}).waitFor();
        await checkEcho('.echo-messages',['Msg #','From','Subject','Origin date/time']);
        assert.deepEqual(await page.locator('.echo-messages time').allTextContents(),['1998-01-03 17:42','2026-12-30 02:12']);
        assert.equal(await page.locator('.echo-messages .is-unread').count(),2);
        await page.getByRole('link',{name:'Show Unread'}).click();
        await page.locator('a[aria-current=true]').filter({hasText:'Show Unread'}).waitFor();
        assert.deepEqual(await page.locator('.echo-messages time').allTextContents(),['1998-01-03 17:42','2026-12-30 02:12']);
        const response = page.waitForResponse(r=>r.request().isNavigationRequest() && r.ok());
        await page.getByRole('link',{name:'Fixture reply'}).click();
        const markup = await (await response).text();
        for (const panel of ['ansi','original','plain']) assert.ok(markup.includes(`data-panel="${panel}"`));
        const art = page.locator('.ansi-art');
        await art.waitFor();
        await page.addStyleTag({path:resolve(__dirname,'../assets/cm-fido-netmail.css')});
        assert.equal(await art.textContent(),'           #     Family BBS#\n           #               #\n<img src=x>');
        assert.equal(await art.locator('img').count(),0);
        assert.equal(await art.getByText('Family BBS',{exact:true}).evaluate(el=>getComputedStyle(el).color),'rgb(85, 255, 85)');
        assert.equal(await art.evaluate(el=>getComputedStyle(el).whiteSpace),'pre');
        const view = page.locator('.cm-fido-ansi');
        assert.equal(await view.locator('img').count(),0);
        assert.match(await selectView(view,'Show original text'),/\[11C\[36m#/);
        assert.doesNotMatch(await selectView(view,'Show plain text'),/\[36m/);
        assert.equal(await selectView(view,'Show ANSI'),await art.textContent());
        const nav = page.locator('.cm-fido-echo-message-navigation').first();
        const replyUrl = page.url();
        php('check-unread',String(first.id));
        assert.match(await nav.getByText('Next Message').getAttribute('href'),/\/1\/$/);
        assert.equal(await nav.getByText('Previous Message').getAttribute('aria-disabled'),'true');
        caller = second;
        await page.goto(new URL('echomail/',first.home).href);
        await area.locator('a').click();
        await page.locator('.echo-messages a').click();
        await page.locator('.cm-fido-echo-thread-heading').waitFor();
        assert.equal(await nav.locator('[aria-disabled=true]').count(),2);
        await art.waitFor();
        assert.equal(await art.count(),1);
        const literal = page.locator('.cm-fido-echo-thread-message').filter({hasText:'Discussion body'});
        assert.equal(await literal.locator('.ansi-toggle').count(),0);
        await selectView(view,'Show original text');
        assert.equal(await literal.locator('.cm-fido-message-body:visible').textContent(),'Discussion body [11C is a literal example');
        console.log('PASS: ANSI color, spacing, literal text, original view and thread isolation');
        assert.equal(await page.locator('.cm-fido-echo-thread-message.cm-fido-echo-unread').count(),2);
        await page.goto(new URL('echomail/',first.home).href);
        assert.equal(await area.locator('td').nth(2).innerText(),'0');
        caller = first;
        await page.setViewportSize({width:390,height:800});
        php('extra-echo',String(first.id));
        await page.goto(replyUrl);
        await nav.getByText('Previous Message').click();
        await page.waitForURL(/\/3\/$/);
        assert.match(await nav.getByText('Next Message').getAttribute('href'),/\/1\/$/);
        await nav.getByText('Next Message').click();
        await page.waitForURL(/\/1\/$/);
        assert.equal(await nav.locator('[aria-disabled=true]').count(),2);
        console.log('PASS: Echomail area choices, responsive threads, individual messages and unread navigation');

        const headers = ['ID','Mode / route','From','Subject','Date and time','Status'];
        php('outbox', String(first.id));
        php('outbox', String(second.id));
        const standalone = async (path, title, route) => {
            const target = new URL(path, first.home).href;
            await page.goto(target);
            await page.addStyleTag({path:resolve(__dirname,'../assets/cm-fido-netmail.css')});
            const inbox = page.locator('.mailbox-list[aria-label=Messages]');
            assert.deepEqual(await inbox.locator('th').allTextContents(), headers);
            assert.equal(await inbox.locator('tbody tr').count(), 1);
            assert.equal(await inbox.locator('td').nth(1).innerText(), route);
            assert.equal(await inbox.locator('.mailbox-unread').count(), 1);
            assert.equal(await inbox.locator('form input[name="_wpnonce"]').count(), 1);
            const sent = page.locator('.cm-fido-outbox .mailbox-list');
            const ftn = route === 'FTN';
            if (ftn) assert.equal(await inbox.locator('td').nth(4).innerText(),'1998-06-07 15:03');
            assert.deepEqual(await sent.locator('th').allTextContents(), headers.map(h=>h==='From'?'To':h));
            assert.equal(await sent.locator('tbody tr').count(),ftn ? 4 : 2);
            assert.equal(await sent.locator('.mailbox-unread').count(),0);
            assert.equal(await sent.locator('.success').count(),1);
            const link = await sent.getByRole('link',{name:'Fixture sent'}).getAttribute('href');
            assert.match(link,ftn ? /netmail\/outgoing\/\d+/ : /outgoing=\d+/);
            if (ftn) {
                assert.match(await sent.innerText(),/FTN via 1:2\/4/);
                assert.equal(await sent.locator('.cm-fido-retry-form input[name=_wpnonce]').count(),1);
                assert.equal(await sent.locator('tr').filter({hasText:'Fixture sending'}).locator('form').count(),0);
            } else {
                assert.match(await sent.innerText(),/Sent via JS8 \(delivery unconfirmed\)/);
                assert.match(await sent.innerText(),/Queued for forwarding/);
            }
            for (const width of [360,1280]) {
                await page.setViewportSize({width,height:800});
                assert.equal(await sent.evaluate(el=>el.scrollWidth <= el.clientWidth),true);
                assert.equal(await sent.locator('td').first().evaluate(el=>getComputedStyle(el).display),width===360?'block':'table-cell');
                assert.equal(await inbox.evaluate(el=>el.scrollWidth <= el.clientWidth),true);
                assert.equal(await inbox.locator('td').first().evaluate(el=>getComputedStyle(el).display),width===360?'block':'table-cell');
            }
            await page.locator('.mailbox-filters input[name=find]:visible').fill('no-such-subject');
            await page.locator('.mailbox-filters:has(input[name=find][type=search]) button').click();
            assert.equal(await inbox.count(),0);
            await page.locator('.mailbox-filters input[name=find]:visible').fill('workspace');
            await page.locator('.mailbox-filters select[name=sort]').selectOption('Oldest');
            await page.locator('.mailbox-filters:has(input[name=find][type=search]) button').click();
            const filters = page.locator('.cm-fido-outbox .mailbox-filters');
            await filters.locator('input[name=out_find]').fill('Fixture sent');
            if (!ftn) await filters.locator('select[name=out_mode]').selectOption('JS8');
            await filters.locator('button').click();
            assert.equal(new URL(page.url()).hash,ftn ? '#netmail-outbox' : '#packet-personal-outbox');
            assert.equal(await sent.locator('tbody tr').count(),1);
            assert.equal(await page.locator('input[name=find]:visible').inputValue(),'workspace');
            await inbox.getByRole('link',{name:title}).click();
            assert.ok(new URL(page.url()).pathname.includes(path));
            if (ftn) {
                assert.match(await page.locator('.cm-fido-message-meta').innerText(),/1998-06-07 15:03/);
                await checkNetmailViews('div.cm-fido-message-body');
            }
            else {
                // The oversized packet line exceeds the canvas bound. Keep its text readable.
                const packet = page.locator('.cm-fido-ansi');
                assert.equal(await packet.locator('.ansi-art').count(),0);
                const fallback = await packet.locator('[data-panel=plain]:visible').textContent();
                assert.match(fallback,/Packet fixture bodyx{1025}$/);
                assert.doesNotMatch(fallback,/[\x1b\x07]/);
                assert.match(await selectView(packet,'Show original text'),/^␛\[31mPacket fixture body\\x07/);
                assert.equal(await selectView(packet,'Show plain text'),fallback);
            }
            await page.goto(target);
            assert.equal(await inbox.locator('tbody tr.is-read').count(),1);
            await page.setViewportSize({width:390,height:800});
            console.log('PASS: Inbox and outbox layout, independent filters, status, links and read state for',path);
        };
        await standalone('netmail/', 'Original workspace message','FTN');
        await page.goto(url('mailbox=in'));
        await page.addStyleTag({path:resolve(__dirname,'../assets/cm-fido-netmail.css')});
        const list = page.locator('.mailbox-list');
        assert.deepEqual(await list.locator('th').allTextContents(), ['ID','Mode / route','From','Subject','Date and time','Status']);
        assert.equal(await list.locator('tbody td').count(),6);
        assert.equal(await list.locator('tbody td').nth(4).innerText(),'1998-06-07 15:03');
        assert.equal(await list.evaluate(el=>el.scrollWidth <= el.clientWidth),true);
        await page.setViewportSize({width:1280,height:800});
        assert.equal(await list.locator('td').first().evaluate(el=>getComputedStyle(el).display),'table-cell');
        await page.getByLabel('Sender, recipient or subject').fill('Original workspace');
        await page.getByRole('button',{name:'Filter'}).click();
        await page.getByRole('link',{name:'Original workspace message'}).click();
        await checkNetmailViews('pre.cm-fido-mailbox-body');
        assert.match(await page.locator('body').innerText(), /1998-06-07 15:03/);
        await page.setViewportSize({width:390,height:800});
        console.log('PASS: Combined mailbox columns, mobile layout, search and opening a message');

        php('packet', String(first.id));
        php('packet', String(second.id));
        await standalone('packet/personal/', 'Packet workspace message','Packet #1 AX/IP via N2NOV-7');
        await page.goto(url('mailbox=drafts'));
        await page.getByRole('link', { name: 'Numeric draft' }).click();
        await page.getByLabel('Message', { exact: true }).waitFor();
        await page.goto(url('mailbox=address-book&source=' + first.key));
        await page.getByText(/Numeric contact · FTN/).waitFor();
        assert.equal(await page.getByLabel('Destination').inputValue(), 'Example Caller@1:2/3');
        await page.getByLabel('Contact name').fill('Test FTN contact');
        await page.getByRole('button', { name: 'Save contact' }).click();
        await page.getByText(/Test FTN contact · FTN/).waitFor();
        for (const operation of ['compose', 'reply', 'forward']) {
            const source = operation === 'compose' ? '' : '&operation=' + operation + '&source=' + first.key;
            await page.goto(url('mailbox=compose' + source));
            await page.getByLabel('Address book').selectOption({ label: 'Test FTN contact · FTN' });
            await page.getByRole('button', { name: 'Use contact' }).click();
            assert.equal(await page.getByLabel('Destination').inputValue(), 'Example Caller@1:2/3');
            assert.equal(await page.getByLabel('Delivery mode').inputValue(), 'FTN');
        }
        console.log('PASS: Saved address fills compose, reply and forward through the permitted mode');

        await page.goto(url('mailbox=compose&operation=reply&source=' + first.key));
        await page.getByLabel('Message', { exact: true }).fill('Japanese 日本語, a backslash \\ and <plain text>');
        await page.getByRole('button', { name: 'Save draft' }).click();
        await page.waitForURL('**/*draft_saved=1');
        await page.locator('main').waitFor();
        assert.equal(await page.locator('textarea[name=body]').count(), 1, await page.locator('main').innerText());
        const saved = page.url();
        const draft = new URL(saved).searchParams.get('draft');
        const output = php('terminal', String(first.id), 'GUIDE DRAFTS', draft, 'SHOW', 'APPEND', 'From terminal', '/SAVE');
        assert.match(output, /a backslash/);
        assert.match(output, /Draft saved as/);
        await page.goto(saved);
        assert.equal(await page.locator('textarea[name=body]').count(), 1, await page.locator('main').innerText());
        assert.match(await page.getByLabel('Message', { exact: true }).inputValue(), /<plain text>\nFrom terminal/);

        caller = second;
        await page.goto(saved);
        await page.getByText('Draft unavailable.', { exact: true }).waitFor();
        assert.equal(await page.locator('textarea[name=body]').count(), 0);
        console.log('PASS: Web draft opens and saves in the terminal with text intact and remains private to its owner');

        caller = first;
        assert.match(php('terminal', String(first.id), 'SETTINGS NOTIFY FTN off'), /Notification preferences saved/);
        await page.goto(url('caller_settings=1'));
        assert.equal(await page.locator('select[name="notices[FTN]"]').inputValue(), 'off');
        console.log('PASS: Terminal notification choice is visible in Caller Settings');
        php('neighbors', String(first.id));
        for (const [group, path] of [['Mixed','?mailbox=in&'], ['Net','netmail/?'], ['Packet','packet/personal/?']]) {
            const oldest = group === 'Packet';
            const title = 'Navigate ' + group + ' ';
            await page.goto(new URL(path + 'find=' + encodeURIComponent(title.trim()) + '&sort=' + (oldest?'Oldest':'Newest'),first.home).href);
            await page.getByRole('link',{name:title+'3',exact:true}).click();
            assert.equal(await page.locator('.cm-fido-echo-message-navigation').count(),2);
            await nav.getByText('Previous Message').click();
            const heading = page.locator('.cm-fido-netmail').getByRole('heading',{name:title+(oldest?'1':'6'),exact:true});
            await heading.waitFor();
            assert.equal(await nav.getByText('Previous Message').getAttribute('aria-disabled'),'true');
            await nav.getByText('Next Message').click();
            await page.locator('.cm-fido-netmail').getByRole('heading',{name:title+(oldest?'6':'1'),exact:true}).waitFor();
            assert.equal(await nav.locator('[aria-disabled=true]').count(),2);
            assert.equal(new URL(page.url()).searchParams.get('find'),title.trim());
            console.log('PASS: Unread-only navigation with filtered messages and disabled ends for',group);
        }
    } finally {
        if (browser) await browser.close();
        if (second) php('cleanup', String(second.id));
        php('cleanup', String(first.id));
    }
})().catch(error => { console.error(error); process.exitCode=1; });
