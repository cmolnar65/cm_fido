// Run from the repository root with Playwright and a disposable WordPress installation.
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {chromium} = require('playwright');
assert(process.env.CM_FIDO_TEST_WP_ROOT);
function editor(mode) {
    return execFileSync('php', ['-r', `
        require getenv("CM_FIDO_TEST_WP_ROOT")."/wp-load.php";
        require_once ABSPATH."wp-admin/includes/template.php";
        wp_set_current_user(get_users(["role"=>"administrator","fields"=>"ID","number"=>1])[0]);
        $saved = match ($argv[1]) {
            "native" => ["node"=>["custom"=>true]],
            "custom" => ["_trees"=>["enabled"=>true]+CM_FIDO_Menu_Trees::defaults()],
            default => []
        };
        add_filter("pre_option_cm_fido_terminal_screens", fn()=>$saved);
        add_filter("pre_option_cm_fido_terminal_guide", fn()=>["enabled"=>true]);
        CM_FIDO_Terminal_Screens::admin();
    `, mode], {encoding:'utf8', maxBuffer: 8*1024*1024});
}
(async () => {
    const browser = await chromium.launch({executablePath:process.env.CHROMIUM_PATH});
    try {
        const page = await browser.newPage();
        const errors = [];
        page.on('pageerror', e=>errors.push(e.message));
        for (const [mode,hash,description] of [
            ['shared','node','Shared main menu enabled'],
            ['custom','trees','Custom menus enabled'],
            ['native','native-node','Native Node menu selected']
        ]) {
            await page.goto('about:blank#'+hash);
            await page.setContent(editor(mode));
            await page.addStyleTag({path:'assets/cm-fido-menu-editor.css'});
            await page.addScriptTag({path:'assets/cm-fido-menu-editor.js'});
            assert.equal(await page.evaluate(()=>document.activeElement.id),hash);
            assert((await page.locator('body').innerText()).includes(description));
            const tree = JSON.parse(await page.locator('[name=tree_json]').inputValue());
            assert.equal(tree.enabled, mode==='custom');
            if (mode==='shared') {
                const labels = await page.locator('.cm-node-preview li').allTextContents();
                assert.deepEqual(labels.slice(0,5),['File Areas','Messaging','Doors','Chat','Utilities']);
                assert(!labels.includes('Sysop'));
                assert(tree.menus.home);
                await page.click('a[href="#trees"]');
                const panels = page.locator('[data-tree-editor] > details');
                assert.equal(await panels.first().locator('summary').innerText(),'Main Menu (home)');
                await panels.first().getByText('Open submenu',{exact:true}).nth(1).click();
                assert(await page.locator('[data-tree-editor] details[open]').filter({hasText:'Messaging (messaging)'}).count());
                await page.click('a[href="#guide"]');
                await page.waitForSelector('[name=news]');
                await page.click('a[href="#native-node"]');
                await page.waitForSelector('input[name="entries[BBS][label]"]');
            } else if (mode==='custom') {
                assert(tree.menus.main);
            }
            await page.setViewportSize({width:375,height:700});
            assert(await page.evaluate(()=>document.body.scrollWidth<=innerWidth));
            console.log('PASS',mode,hash);
        }
        assert.deepEqual(errors,[]);
    } finally { await browser.close(); }
})().catch(error=>{ console.error(error); process.exitCode=1; });
