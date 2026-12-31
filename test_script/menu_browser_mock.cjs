const fs=require('fs'),vm=require('vm'),assert=require('assert/strict');
// Offline mocked DOM and keyboard events; not an actual browser or worker.
process.chdir(require('path').resolve(__dirname,'..'));
let checks=0;const check=(v,x)=>{assert.ok(v,x);console.log('PASS '+x);checks++};
class El{
 constructor(tag='div'){this.tag=tag;this.children=[];this.handlers={};this.style={setProperty(){}};this.dataset={};this.attrs={};this.value='';this.textContent='';}
 setAttribute(k,v){this.attrs[k]=v;}
 append(...els){this.children.push(...els);}
 replaceChildren(...els){this.children=els;}
 addEventListener(k,f){(this.handlers[k]??=[]).push(f);}
 fire(k,x={}){const e={preventDefault(){},stopPropagation(){},key:'',...x};for(const f of this.handlers[k]??[])f(e);}
 get childElementCount(){return this.children.length;}
 querySelector(sel){return this.q?.[sel]??null;}
 closest(){return this.parent;}
 focus(){}
 getContext(){return {fillRect(){},fillText(){},strokeRect(){},measureText(){return {width:10}}};}
 setPointerCapture(){}
 getBoundingClientRect(){return {left:0,top:0,width:800,height:400};}
}
const walk=(el,p)=>{if(!(el instanceof El))return [];return [...(p(el)?[el]:[]),...el.children.flatMap(e=>walk(e,p))]};
const form=new El('form'),json=new El('textarea'),ed=new El(),art=new El(),space=new El(),apply=new El('input'),open=new El('button'),coord=new El('input');
const conf={enabled:false,menus:{main:{title:'Main',entries:[{label:'Mail',target:'BBS',type:'command',key:'M',access:'any',help:''}]},sub:{title:'Sub',entries:[]}},rules:[{caller:'',access:'any',transport:'any',root:'main'}]};
json.value=JSON.stringify(conf);form.q={'[name=tree_json]':json,'[data-tree-editor]':ed};art.q={'[data-ansi-workspace]':space,'[name=edited_artwork]':apply,'[data-edit-ansi]':open};art.parent=new El('form');art.parent.q={'[name="layout[row]"]':coord};art.dataset={art:Buffer.from('\x1b[1;1HHELLO','binary').toString('base64'),layout:'{"row":6}'};
let doc={createElement:t=>new El(t),querySelectorAll:s=>s==='[data-menu-tree]'?[form]:[art]};
let ctx={document:doc,window:{alert(){},confirm:()=>true,prompt:()=>null},atob:s=>Buffer.from(s,'base64').toString('binary'),btoa:s=>Buffer.from(s,'binary').toString('base64')};
vm.runInNewContext(fs.readFileSync('assets/cm-fido-menu-editor.js','utf8'),ctx);
const checkbox=walk(ed,e=>e.attrs.type==='checkbox')[0];checkbox.checked=true;checkbox.fire('change');check(JSON.parse(json.value).enabled,'menu enable handler');
walk(ed,e=>e.textContent==='Preview caller')[0].fire('click');
check(walk(ed,e=>e.tag==='pre')[0].textContent.includes('Mail -> BBS'),'caller simulation shows direct packet entry');
const handle=walk(ed,e=>e.attrs.draggable==='true')[0],drop=walk(ed,e=>e.textContent==='Drop here to append')[1];
handle.fire('dragstart',{dataTransfer:{setData(){}}});drop.fire('drop');
let updated=JSON.parse(json.value);check(updated.menus.main.entries.length===0&&updated.menus.sub.entries[0].target==='BBS','drag/drop across menus updates persisted JSON');
walk(ed,e=>e.textContent==='Add profile rule')[0].fire('click');check(JSON.parse(json.value).rules.length===2,'profile rule creation');
open.fire('click');const canvas=walk(space,e=>e.tag==='canvas')[0];canvas.fire('pointerdown',{clientX:30,clientY:55,pointerId:1});canvas.fire('pointerup');canvas.fire('keydown',{key:'X'});
walk(space,e=>e.textContent==='Undo')[0].fire('click');walk(space,e=>e.textContent==='Redo')[0].fire('click');walk(space,e=>e.textContent==='Apply artwork')[0].fire('click');
const bytes=Buffer.from(apply.value,'base64').toString('binary');check(bytes.includes('HELLO')&&bytes.includes('X')&&bytes.length<=32768,'CP437 edit undo/redo and staged bounds');
check(coord.value===6,'bundled coordinates staged');
const transcript=new El('pre'),status=new El(),connect=new El(),disconnect=new El(),terminal=new El(),termForm=new El('form'),input=new El('input'),send=new El('button');
termForm.q={'input':input,'button':send};terminal.q={'[data-terminal-log]':transcript,'[data-terminal-status]':status,'[data-terminal-connect]':connect,'[data-terminal-disconnect]':disconnect,'[data-terminal-form]':termForm};
let socket={readyState:1,bufferedAmount:0,sent:[],send(x){this.sent.push(x)}};
ctx={document:{createElement:t=>new El(t),querySelector:()=>terminal},TextDecoder,TextEncoder,ResizeObserver:class{observe(){}},window:{addEventListener(){}},WebSocket:{OPEN:1},mock:socket};
let code=fs.readFileSync('assets/cm-fido-web-terminal.js','utf8').replace('    connect();\n})();','    socket=mock; ready=true; globalThis.probe={setInputMode,append,sendDoorKeys,grid:()=>doorGrid};\n})();');
vm.runInNewContext(code,ctx);ctx.probe.setInputMode('door-general');ctx.probe.append('\x1b[2J\x1b[2;4HHELLO\x1b[2;5HX');
check(ctx.probe.grid()[1].slice(0,8).map(x=>x[0]).join('')==='   HXLLO','cursor overwrite in general door grid');
input.fire('keydown',{key:'A'});input.fire('keydown',{key:'Enter'});input.fire('keydown',{key:'ArrowLeft'});input.fire('keydown',{key:'Backspace'});
check(JSON.stringify(socket.sent)===JSON.stringify(['A','\r','\x1b[D','\x7f']),'general door keyboard bytes');
ctx.probe.setInputMode('door');input.fire('keydown',{key:'A'});input.fire('keydown',{key:'1'});input.fire('keydown',{key:'Q'});
check(JSON.stringify(socket.sent.slice(-2))===JSON.stringify(['1','Q']),'legacy key filter unchanged');
ctx.probe.setInputMode('detail');
ctx.probe.append('\x1b[0;4;93;44mANSI\x1b[0mPlain');
const [mailArt,plain]=transcript.children.slice(-2);
check(mailArt.style.color==='#ffff55' && mailArt.style.backgroundColor==='#0000aa' && mailArt.className.includes('underline')
    && !plain.style.backgroundColor,'message colors and underlining reset before the prompt');
console.log(checks+' simulated DOM/keyboard checks passed');
