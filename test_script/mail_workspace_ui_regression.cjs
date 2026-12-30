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

        const headers = ['ID','Mode / route','From','Subject','Date and time','Status'];
        const standalone = async (path, title, route) => {
            const target = new URL(path, first.home).href;
            await page.goto(target);
            await page.addStyleTag({path:resolve(__dirname,'../assets/cm-fido-netmail.css')});
            const inbox = page.locator('.cm-fido-mailbox .mailbox-list');
            assert.deepEqual(await inbox.locator('th').allTextContents(), headers);
            assert.equal(await inbox.locator('tbody tr').count(), 1);
            assert.equal(await inbox.locator('td').nth(1).innerText(), route);
            assert.equal(await inbox.locator('.mailbox-unread').count(), 1);
            assert.equal(await inbox.locator('form input[name="_wpnonce"]').count(), 1);
            for (const width of [360,1280]) {
                await page.setViewportSize({width,height:800});
                assert.equal(await inbox.evaluate(el=>el.scrollWidth <= el.clientWidth),true);
                assert.equal(await inbox.locator('td').first().evaluate(el=>getComputedStyle(el).display),width===360?'block':'table-cell');
            }
            await page.locator('.mailbox-filters input[name=find]').fill('no-such-subject');
            await page.locator('.mailbox-filters button').click();
            assert.equal(await inbox.count(),0);
            await page.locator('.mailbox-filters input[name=find]').fill('workspace');
            await page.locator('.mailbox-filters select[name=sort]').selectOption('Oldest');
            await page.locator('.mailbox-filters button').click();
            await inbox.getByRole('link',{name:title}).click();
            assert.ok(new URL(page.url()).pathname.includes(path));
            await page.goto(target);
            assert.equal(await inbox.locator('tbody tr.is-read').count(),1);
            await page.setViewportSize({width:390,height:800});
            console.log('PASS: Shared mailbox layout, search, links and read state for',path);
        };
        await standalone('netmail/', 'Original workspace message','FTN');
        await page.goto(url('mailbox=in'));
        await page.addStyleTag({path:resolve(__dirname,'../assets/cm-fido-netmail.css')});
        const list = page.locator('.mailbox-list');
        assert.deepEqual(await list.locator('th').allTextContents(), ['ID','Mode / route','From','Subject','Date and time','Status']);
        assert.equal(await list.locator('tbody td').count(),6);
        assert.equal(await list.evaluate(el=>el.scrollWidth <= el.clientWidth),true);
        await page.setViewportSize({width:1280,height:800});
        assert.equal(await list.locator('td').first().evaluate(el=>getComputedStyle(el).display),'table-cell');
        await page.getByLabel('Sender, recipient or subject').fill('Original workspace');
        await page.getByRole('button',{name:'Filter'}).click();
        await page.getByRole('link',{name:'Original workspace message'}).click();
        await page.getByText('Fixture original body',{exact:true}).waitFor();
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
    } finally {
        if (browser) await browser.close();
        if (second) php('cleanup', String(second.id));
        php('cleanup', String(first.id));
    }
})().catch(error => { console.error(error); process.exitCode=1; });
