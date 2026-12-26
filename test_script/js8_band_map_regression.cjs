// Offline browser fixture. Run: node test_script/js8_band_map_regression.cjs
// Requires Playwright and Chromium for development only.
const { chromium } = require('playwright');
const { readFileSync } = require('node:fs');
const { resolve } = require('node:path');
const assert = require('node:assert/strict');
const root = resolve(__dirname, '..');
const leaflet = process.env.JS8_LEAFLET_DIR || resolve(root, 'assets/leaflet');
let dialBand = '40m', deltas = 0;
const esc = value => JSON.stringify(value).replaceAll('"','&quot;');
const station = (band, port, color) => '<details class="cm-fido-js8-station" data-version="fixture" data-key="'+port+':XX9XXX:'+band+'" data-call="XX9XXX" data-grid="DM79" data-band="'+band+'" data-lat="39" data-lon="-105" data-frequency="'+band+'" data-distance="'+(band==='40m'?'Approx. distance: 1009 mi / 1624 km':'')+'"><summary class="cm-fido-js8-station-summary">'+band+'</summary><p class="cm-fido-js8-band-warning">Check band</p><details class="cm-fido-js8-query"><summary>Send Query</summary><form><select name="port"><option>7</option><option>8</option></select><button>Send</button></form></details><div class="cm-fido-js8-activity"><ul><li data-band="'+band+'">activity</li><li data-band="unknown">legacy</li></ul></div></details>';
const html = () => '<!DOCTYPE html><html><head><link rel="stylesheet" href="/leaflet.css"><link rel="stylesheet" href="/map.css"></head><body><label><input type="checkbox" class="cm-fido-js8-band" value="20m" data-color="#2563eb" checked>20m</label><label><input type="checkbox" class="cm-fido-js8-band" value="40m" data-color="#16a34a" checked>40m</label><label><input type="checkbox" class="cm-fido-js8-band" value="unknown" data-color="#777777" checked>unknown</label><button id="cm-fido-js8-all-bands">All</button><button id="cm-fido-js8-no-bands">None</button><input id="cm-fido-js8-current-only" type="checkbox"><p id="cm-fido-js8-current-label"></p><input id="cm-fido-js8-psk-pins" type="checkbox"><div id="cm-fido-js8-map" style="height:400px;width:800px" data-view-station="View station" data-local-lat="40" data-local-lon="-105" data-local-label="Local"></div><div id="cm-fido-js8-results"><div class="cm-fido-js8-current-data" data-bands="'+esc({7:dialBand})+'" data-radios="'+esc({7:{band:dialBand,dial:dialBand==='40m'?7078000:14078000}})+'" data-unavailable="Unavailable"></div><div class="cm-fido-js8-psk-data" data-pins="'+esc([ {call:'XX9XXY',title:'XX9XXY',band:'20m',position:[36,-102],detail:'20m'}, {call:'XX9XXY',title:'XX9XXY',band:'40m',position:[36,-102],detail:'40m',distance:'Approx. distance: 1009 mi / 1624 km'} ])+'"></div><details class="cm-fido-js8-who-heard"><summary>Who heard us?</summary><ul><li data-band="20m">20m</li><li data-band="40m">40m</li></ul></details>'+station('40m',7)+station('20m',7)+'</div><script src="/leaflet.js"></script><script src="/map.js"></script></body></html>';
(async () => {
    const browser = await chromium.launch({ executablePath:process.env.CHROMIUM_PATH || undefined, headless:true, args:['--no-sandbox'] });
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', e=>errors.push(e.message));
    await page.addInitScript(()=>{const original=window.setTimeout;window.setTimeout=(fn,n,...args)=>original(fn,n===30000?300: n,...args);});
    await page.route('**/*', async route => {
        const path=new URL(route.request().url()).pathname;
        if(new URL(route.request().url()).hostname!=='fixture.test') return route.abort();
        const files={'/leaflet.js':[leaflet+'/leaflet.js','application/javascript'],'/leaflet.css':[leaflet+'/leaflet.css','text/css'],'/map.js':[root+'/assets/cm-fido-js8-received.js','application/javascript'],'/map.css':[root+'/assets/cm-fido-js8-received.css','text/css']};
        if(files[path]) return route.fulfill({body:readFileSync(files[path][0]),contentType:files[path][1]});
        if (route.request().headers()['x-js8-refresh'] === '1') {
            const versions = route.request().postDataJSON();
            if (versions['7:XX9XXX:40m'] === 'fixture') {
                ++deltas;
                return route.fulfill({body:html().replace(station('40m',7),
                    '<template data-js8-card="7:XX9XXX:40m"></template>'), contentType:'text/html'});
            }
        }
        return route.fulfill({body:html(),contentType:'text/html'});
    });
    let count=0;
    const check=async (fn,label)=>{assert.ok(await fn(),label);count++;};
    const visible=()=>page.locator('.cm-fido-js8-station:not([hidden])').count();
    const color=(c)=>page.locator('path[fill="'+c+'"]').count();
    await page.goto('http://fixture.test/');
    await page.waitForSelector('path[fill="#16a34a"]');
    await check(async()=>await visible()===2,'all cards');
    await check(async()=>await color('#16a34a')===1,'one grouped marker using latest band');
    await page.locator('path[fill="#16a34a"]').click();
    await check(async()=> (await page.locator('.leaflet-popup-content').filter({hasText:'XX9XXX'}).innerText()).includes('Approx. distance: 1009 mi / 1624 km'),'local popup distance');
    await page.locator('#cm-fido-js8-psk-pins').check();
    await check(async()=>await color('#f7902b')===1,'grouped orange marker');
    await page.locator('path[fill="#f7902b"]').click();
    await check(async()=> (await page.locator('.leaflet-popup-content').filter({hasText:'XX9XXY'}).innerText()).includes('Approx. distance: 1009 mi / 1624 km'),'PSK popup distance');
    await page.locator('input[value="40m"]').uncheck();
    await page.locator('input[value="unknown"]').uncheck();
    await check(async()=>await visible()===1 && await color('#2563eb')===1,'20m filter and color');
    await check(async()=>await page.locator('.cm-fido-js8-who-heard li:not([hidden])').count()===1,'Who Heard Us filtering');
    await check(async()=>await page.locator('.cm-fido-js8-activity li[data-band="unknown"]:not([hidden])').count()===0,'unknown activity hidden');
    await check(async()=>await color('#f7902b')===1,'PSK 20m retained');
    await page.locator('path[fill="#f7902b"]').click();
    const filteredPskPopup = page.locator('.leaflet-popup-content').filter({hasText:'XX9XXY'}).filter({hasText:'20m', hasNotText:'40m'});
    await check(async()=> (await filteredPskPopup.innerText()).includes('20m') && !(await filteredPskPopup.innerText()).includes('40m'),'orange popup filter');
    await check(async()=> !(await filteredPskPopup.innerText()).includes('Approx. distance:'),'missing distance omitted');
    await page.locator('#cm-fido-js8-no-bands').click();
    await check(async()=>await visible()===0 && await color('#f7902b')===0 && await color('#a674dc')===1,'clear all retains local');
    await page.locator('#cm-fido-js8-current-only').check();
    await check(async()=>await visible()===1 && await color('#16a34a')===1,'current band follows radio');
    dialBand='20m';
    await page.waitForSelector('path[fill="#2563eb"]');
    await check(async()=>await visible()===1 && (await page.locator('#cm-fido-js8-current-label').innerText()).includes('20m'),'refresh follows changed radio');
    await page.locator('#cm-fido-js8-all-bands').click();
    await check(async()=>await visible()===2,'select all clears current-only');
    await page.locator('.cm-fido-js8-station[data-band="40m"] summary').first().click();
    await check(async()=>await page.locator('.cm-fido-js8-station[data-band="40m"] .cm-fido-js8-band-warning').isVisible(),'mismatch warning');
    await check(async()=>deltas > 0,'incremental refresh restores cached card');
    await page.reload();
    await check(async()=>await visible()===2 && await page.locator('#cm-fido-js8-psk-pins').isChecked(),'saved preferences');
    assert.deepEqual(errors,[]);
    await browser.close();
    console.log('PASS '+count+' JS8 map browser checks');
})().catch(e=>{console.error(e);process.exit(1);});
