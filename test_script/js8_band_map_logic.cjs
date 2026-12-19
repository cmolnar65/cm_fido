// Dependency-free DOM/Leaflet doubles exercise the actual map filter script.
// For real DOM and Leaflet rendering also run js8_band_map_regression.cjs.
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const path = require('node:path');
class Element {
    constructor(dataset={}) { this.dataset=dataset;this.checked=false;this.hidden=false;this.open=false;this.children=[];this.handlers={};this.innerHTML='';this.textContent=''; }
    addEventListener(type,fn){(this.handlers[type]??=[]).push(fn);}
    dispatchEvent(event){for(const fn of this.handlers[event.type]||[]) fn(event);}
    append(...children){this.children.push(...children);}
    querySelectorAll(){return [];}
    querySelector(){return null;}
    replaceChildren(...children){this.children=children;}
}
const e=(dataset)=>new Element(dataset);
const checkboxes=['20m','40m','unknown'].map((value,i)=>Object.assign(e({color:['#2563eb','#16a34a','#777777'][i]}),{value,checked:true}));
const ids=Object.fromEntries(['cm-fido-js8-map','cm-fido-js8-results','cm-fido-js8-current-only','cm-fido-js8-current-label','cm-fido-js8-psk-pins','cm-fido-js8-all-bands','cm-fido-js8-no-bands'].map(id=>[id,e()]));
const mapEl=ids['cm-fido-js8-map'];mapEl.dataset={localLat:'39',localLon:'-105',localLabel:'Local',viewStation:'View'};
const results=ids['cm-fido-js8-results'];results.id='cm-fido-js8-results';
const current=e({bands:'{"7":"40m"}',unavailable:'Unavailable'});
const psk=e({pins:JSON.stringify(['20m','40m'].map(band=>({call:'XX9XXY',title:'XX9XXY',band,position:[35,-100],detail:band,distance:band==='40m'?'Approx. distance: 1009 mi / 1624 km':''})))});
const rows=['40m','20m'].map(band=>{
    const row=e({key:'7:XX9XXX:'+band,call:'XX9XXX',grid:'DM79',band,lat:'39',lon:'-105',frequency:band,distance:band==='40m'?'Approx. distance: 1009 mi / 1624 km':''});
    row.warning=e();row.select={value:'7'};row.summary=e();
    row.querySelector=(s)=>s==='.cm-fido-js8-band-warning'?row.warning:s==='.cm-fido-js8-station-summary'?row.summary:null;
    row.querySelectorAll=(s)=>s==='select[name="port"]'?[row.select]:[];
    return row;
});
const who=['20m','40m'].map(band=>e({band}));
const legacy=e({band:'unknown'});
results.querySelector=s=>s==='.cm-fido-js8-current-data'?current:s==='.cm-fido-js8-psk-data'?psk:null;
results.querySelectorAll=s=>s.startsWith('.cm-fido-js8-station,')?[...rows,...who,legacy]:s==='.cm-fido-js8-station'?rows:[];
const map={layers:new Set(),on(){},fitBounds(){},setView(){},closePopup(){}};
const layer={layers:new Set(),clearLayers(){this.layers.clear()},getLayers(){return [...this.layers]},remove(){map.layers.delete(this)},addTo(m){m.layers.add(this);return this}};
const L={map:()=>map,tileLayer:()=>({addTo(){}}),layerGroup:()=>layer,featureGroup:()=>({getBounds(){}}),
    circleMarker(pos,style){return {pos,style,bindPopup(p){this.popup=p;return this},addTo(group){this.group=group;group.layers.add(this);return this},setLatLng(pos){this.pos=pos;return this},setStyle(style){this.style=style;return this},setPopupContent(p){this.popup=p;return this},remove(){this.group.layers.delete(this)}}}};
const storage=new Map();
const doc={getElementById:id=>ids[id]??null,querySelectorAll:s=>s==='.cm-fido-js8-band'?checkboxes:[],createElement:()=>e(),documentElement:{lang:'en'}};
const window={L,location:{pathname:'/map'},localStorage:{getItem:key=>storage.get(key)??null,setItem:(key,v)=>storage.set(key,v)},setTimeout(){},confirm:()=>false};
vm.runInNewContext(fs.readFileSync(path.resolve(__dirname,'../assets/cm-fido-js8-received.js'),'utf8'),{document:doc,L,window,Intl,Date,Map,Set,Array,Object,JSON,Number,Event:class{constructor(type){this.type=type}}});
let count=0;const check=(v,label)=>{assert.ok(v,label);count++};
const visible=()=>rows.filter(r=>!r.hidden).length;
const color=c=>[...map.layers].filter(m=>m.style?.fillColor===c).length;
const change=(node,value)=>{node.checked=value;node.dispatchEvent({type:'change'});};
check(visible()===2&&color('#16a34a')===1,'all bands grouped latest');
const localPopup=[...map.layers].find(m=>m.style?.fillColor==='#16a34a').popup;
check(localPopup.children[0].children.some(e=>e.textContent==='Approx. distance: 1009 mi / 1624 km'),'local valid distance popup');
check(!localPopup.children[1].children.some(e=>e.textContent.startsWith('Approx. distance:')),'local missing distance omitted');
change(ids['cm-fido-js8-psk-pins'],true);
check(layer.layers.size===1,'PSK grouped by call/grid');
check([...layer.layers][0].popup.children.some(p=>p.children.some(e=>e.textContent==='Approx. distance: 1009 mi / 1624 km')),'PSK distance popup');
change(checkboxes[1],false);change(checkboxes[2],false);
check(visible()===1&&color('#2563eb')===1,'20m only color');
check(who[0].hidden===false&&who[1].hidden===true&&legacy.hidden,'Who Heard Us and activity filtered');
check([...layer.layers][0].popup.children.length===1,'orange marker popup only selected band');
check(![...layer.layers][0].popup.children[0].children.some(e=>e.textContent.startsWith('Approx. distance:')),'PSK missing distance omitted after filter');
check(rows[1].warning.hidden===false,'mismatch warning');
ids['cm-fido-js8-no-bands'].dispatchEvent({type:'click'});
check(visible()===0&&layer.layers.size===0&&color('#a674dc')===1,'clear leaves local marker');
change(ids['cm-fido-js8-current-only'],true);
check(visible()===1&&color('#16a34a')===1&&rows[0].warning.hidden,'current band only');
ids['cm-fido-js8-all-bands'].dispatchEvent({type:'click'});
check(visible()===2&&!ids['cm-fido-js8-current-only'].checked,'select all resets current mode');
check(JSON.parse(storage.get('anything-goes-bbs:/map:js8-bands')).length===3,'stored selected bands');
let prevented=false;
results.dispatchEvent({type:'submit',target:{closest:()=>rows[1],querySelector:()=>rows[1].select},preventDefault:()=>{prevented=true}});
check(prevented,'mismatch confirmation cancel');
console.log('PASS '+count+' JS8 map logic checks');
