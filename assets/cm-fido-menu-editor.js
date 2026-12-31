(() => {
    'use strict';
    const make = (tag, text = '', attrs = {}) => {
        const el = document.createElement(tag);
        el.textContent = text;
        Object.entries(attrs).forEach(([key, value]) => el.setAttribute(key, value));
        return el;
    };
    const button = (text, fn) => {
        const el = make('button', text, {type: 'button', class: 'button'});
        el.addEventListener('click', fn);
        return el;
    };
    const field = (label, value, change, options) => {
        const wrap = make('label', label + ' ');
        const input = make(options ? 'select' : 'input');
        if (options) for (const option of options) input.append(make('option', option, {value: option}));
        input.value = value;
        input.addEventListener('input', () => change(input.value));
        wrap.append(input, ' ');
        return wrap;
    };
    const access = ['any', 'guest', 'pending', 'approved', 'verified', 'sysop'];
    document.querySelectorAll('[data-menu-tree]').forEach(form => {
        const json = form.querySelector('[name=tree_json]');
        const editor = form.querySelector('[data-tree-editor]');
        const template = form.querySelector('[data-guide-template]');
        let config = JSON.parse(json.value);
        let dragged = null;
        const expanded = new Set([config.rules[0]?.root || Object.keys(config.menus)[0]]);
        const sync = () => { json.value = JSON.stringify(config); };
        const render = () => {
            editor.replaceChildren();
            const enabled = make('input', '', {type: 'checkbox'}); enabled.checked = config.enabled;
            enabled.addEventListener('change', () => { config.enabled = enabled.checked; sync(); });
            const label = make('label'); label.append(enabled, ' Enable custom menus');
            editor.append(label);
            if (template) {
                editor.append(button('Load shared main menu', () => {
                    if (!window.confirm('Replace the working copy with the shared menu? Save to apply. Staff shortcuts in this copy are sysop-only.')) return;
                    config = JSON.parse(template.value);
                    expanded.clear();
                    expanded.add('home');
                    sync();
                    render();
                }));
            }
            const sample = {role:'approved', transport:'web', caller:''};
            const preview = make('pre', '', {'aria-live':'polite'});
            editor.append(make('h3','Simulate navigation before saving'),
                field('Profile',sample.role,v=>sample.role=v,access.slice(1)),
                field('Connection',sample.transport,v=>sample.transport=v,['web','ssh','telnet','rf']),
                field('User ID',sample.caller,v=>sample.caller=v),
                button('Preview user', () => {
                    const allows = a => a==='any' || a===sample.role ||
                        (a==='approved' && ['verified','sysop'].includes(sample.role)) ||
                        (a==='verified' && sample.role==='sysop');
                    const rule = config.rules.find(r=>(!r.caller || r.caller===sample.caller.trim()) &&
                        (r.transport==='any' || r.transport===sample.transport) && allows(r.access));
                    const lines = ['Preview only. Native permissions and service availability still apply.'];
                    const seen = new Set();
                    function visit(id, parents) {
                        if (parents.includes(id)) { lines.push('Circular link to '+id); return; }
                        if (seen.has(id)) return;
                        seen.add(id);
                        if (!Object.hasOwn(config.menus,id)) { lines.push('Missing menu '+id); return; }
                        const menu = config.menus[id];
                        lines.push(menu.title);
                        const children = [];
                        const keys = new Set();
                        for (const entry of menu.entries.filter(e=>allows(e.access))) {
                            if (entry.key && keys.has(entry.key)) lines.push('Duplicate shortcut '+entry.key);
                            if (entry.key) keys.add(entry.key);
                            lines.push('  '+entry.label+' -> '+entry.target);
                            if (entry.type==='menu') children.push(entry.target);
                        }
                        children.forEach(child=>visit(child,[...parents,id]));
                    }
                    if (config.enabled && rule) visit(rule.root,[]);
                    else lines.push('Built-in navigation');
                    preview.textContent = lines.join('\n');
                }),preview);
            const ids = Object.keys(config.menus);
            const move = (from, index, to, before) => {
                if (!config.menus[from] || !config.menus[to] || !config.menus[from].entries[index]) return;
                const [entry] = config.menus[from].entries.splice(index, 1);
                if (from === to && index < before) before--;
                config.menus[to].entries.splice(before, 0, entry);
                sync(); render();
            };
            const drop = (element, id, index) => {
                element.addEventListener('dragover', e => { if (dragged) e.preventDefault(); });
                element.addEventListener('drop', e => {
                    if (!dragged) return;
                    e.preventDefault(); e.stopPropagation();
                    const {from, position} = dragged; dragged = null; move(from, position, id, index);
                });
            };
            const panels = new Map();
            for (const id of ids) {
                const panel = make('details');
                const heading = make('summary', config.menus[id].title + ' (' + id + ')');
                panels.set(id, panel);
                panel.open = expanded.has(id);
                panel.addEventListener('toggle', () => {
                    if (panel.open) expanded.add(id);
                    else expanded.delete(id);
                });
                panel.append(heading);
                const menu = config.menus[id], card = make('fieldset');
                card.style.cssText = 'border:1px solid #a7aaad;margin:12px 0;padding:12px';
                card.append(make('legend', 'Menu: ' + id), field('Title', menu.title, v => { menu.title = v; heading.textContent = v + ' (' + id + ')'; sync(); }));
                card.append(button('Remove menu', () => {
                    if (ids.length === 1 || config.rules.some(r => r.root === id) ||
                        Object.values(config.menus).some(m => m.entries.some(e => e.type === 'menu' && e.target === id))) {
                        window.alert('Remove profile assignments and links to this menu first. Keep at least one menu.'); return;
                    }
                    if (window.confirm('Remove this menu and its entries?')) { delete config.menus[id]; sync(); render(); }
                }));
                menu.entries.forEach((entry, position) => {
                    const row = make('div'); row.style.cssText = 'border:1px solid #c3c4c7;padding:8px;margin:6px 0;background:#fff';
                    const handle = make('span', '↕ Drag entry ', {draggable: 'true', title: 'Drag to another menu or entry'});
                    handle.style.cursor = 'grab';
                    handle.addEventListener('dragstart', e => { dragged = {from: id, position}; e.dataTransfer.setData('text/plain', id); e.dataTransfer.effectAllowed = 'move'; });
                    handle.addEventListener('dragend', () => { dragged = null; });
                    drop(row, id, position);
                    row.append(handle, field('Label', entry.label, v => { entry.label = v; sync(); }),
                        field('Type', entry.type, v => { entry.type = v; entry.target = v === 'menu' ? (ids.find(x => x !== id) || '') : ''; sync(); render(); }, ['command', 'menu', 'door']),
                        field('Target', entry.target, v => { entry.target = v; sync(); }, entry.type === 'menu' ? ['', ...ids.filter(x => x !== id)] : undefined),
                        field('Shortcut', entry.key, v => { entry.key = v.toUpperCase(); sync(); }),
                        field('Context', entry.context || 'node', v => { entry.context = v; sync(); }, ['node','packet','fido','files','doors']),
                        field('Access', entry.access, v => { entry.access = v; sync(); }, access),
                        field('Help', entry.help, v => { entry.help = v; sync(); }));
                    const dest = make('select', '', {'aria-label': 'Move entry to menu'});
                    for (const name of ids) dest.append(make('option', name, {value: name})); dest.value = id;
                    row.append(button('Up', () => move(id, position, id, Math.max(0, position - 1))),
                        button('Down', () => move(id, position, id, Math.min(menu.entries.length, position + 2))),
                        dest, button('Move to end', () => move(id, position, dest.value, config.menus[dest.value].entries.length)),
                        button('Remove entry', () => { menu.entries.splice(position, 1); sync(); render(); }));
                    if (entry.type === 'menu') row.append(button('Open submenu', () => {
                        const child = panels.get(entry.target);
                        if (!child) return;
                        child.open = true;
                        child.firstElementChild.focus();
                        child.firstElementChild.scrollIntoView();
                    }));
                    card.append(row);
                });
                const end = make('div', 'Drop here to append'); end.style.cssText = 'border:1px dashed #777;padding:8px;margin:6px 0';
                drop(end, id, menu.entries.length);
                card.append(end, button('Add entry', () => {
                    menu.entries.push({label:'New entry',type:'command',target:'INFO',context:'node',key:'',access:'any',help:''}); sync(); render();
                }));
                panel.append(card);
                editor.append(panel);
            }
            editor.append(button('Add menu', () => {
                const id = window.prompt('Unique menu ID (lowercase letters, numbers, hyphens)');
                if (!id || !/^[a-z][a-z0-9-]{0,31}$/.test(id) || Object.hasOwn(config.menus,id)) return;
                expanded.add(id); config.menus[id] = {title:id,entries:[]}; sync(); render();
            }), make('h3','User profile assignments (first match wins)'));
            config.rules.forEach((rule, i) => {
                const row = make('p');
                row.append(field('User ID',rule.caller,v=>{rule.caller=v;sync();}),
                    field('Access',rule.access,v=>{rule.access=v;sync();},access),
                    field('Transport',rule.transport,v=>{rule.transport=v;sync();},['any','telnet','ssh','web','rf']),
                    field('Root menu',rule.root,v=>{rule.root=v;sync();},ids),
                    button('Up',()=>{if(i){[config.rules[i-1],config.rules[i]]=[config.rules[i],config.rules[i-1]];sync();render();}}),
                    button('Down',()=>{if(i+1<config.rules.length){[config.rules[i+1],config.rules[i]]=[config.rules[i],config.rules[i+1]];sync();render();}}),
                    button('Remove rule',()=>{config.rules.splice(i,1);sync();render();}));
                editor.append(row);
            });
            editor.append(button('Add profile rule',()=>{config.rules.push({caller:'',access:'any',transport:'any',root:ids[0]});sync();render();}));
        };
        render();
    });

    const high = Array.from('ÇüéâäàåçêëèïîìÄÅÉæÆôöòûùÿÖÜ¢£¥₧ƒáíóúñÑªº¿⌐¬½¼¡«»░▒▓│┤╡╢╖╕╣║╗╝╜╛┐└┴┬├─┼╞╟╚╔╩╦╠═╬╧╨╤╥╙╘╒╓╫╪┘┌█▄▌▐▀αßΓπΣσµτΦΘΩδ∞φε∩≡±≥≤⌠⌡÷≈°∙·√ⁿ²■ ');
    const palette = ['#000000','#aa0000','#00aa00','#aa5500','#0000aa','#aa00aa','#00aaaa','#aaaaaa','#555555','#ff5555','#55ff55','#ffff55','#5555ff','#ff55ff','#55ffff','#ffffff'];
    const decode = n => n < 128 ? String.fromCharCode(n) : high[n-128];
    const encode = ch => ch.length === 1 && ch.charCodeAt(0)>=32 && ch.charCodeAt(0)<127 ? ch.charCodeAt(0) : high.includes(ch) ? high.indexOf(ch)+128 : -1;
    const blank = () => [32,7,0];
    const fresh = () => Array.from({length:2000}, blank);
    // Interpret the same display-only ANSI subset accepted by the PHP validator.
    function parse(raw) {
        const grid = fresh(); let r=0,c=0,f=7,b=0,saved=[0,0];
        const bounded = () => {r=Math.max(0,Math.min(24,r));c=Math.max(0,Math.min(79,c));};
        for (const m of raw.replace(/\r\n|\r/g,'\n').matchAll(/\x1b\[([0-9;]*)([mHfABCDEFGdJKsu])|\{[A-Z_]+(?::[1-9][0-9]?)?\}|[\s\S]/g)) {
            if (m[2]) {
                const p=m[1].split(';').map(Number), n=p[0]||1, op=m[2];
                if(op==='m') for(const k of p) {
                    if(k===0){f=7;b=0;} else if(k===1)f|=8; else if(k===22)f&=7;
                    else if(k>=30&&k<=37)f=(f&8)+k-30; else if(k>=90&&k<=97)f=k-90+8;
                    else if(k>=40&&k<=47)b=k-40; else if(k>=100&&k<=107)b=k-100+8;
                    else if(k===39)f=7; else if(k===49)b=0; else if(k===7)[f,b]=[b,f];
                }
                else if(op==='H'||op==='f'){r=n-1;c=(p[1]||1)-1;}
                else if(op==='A')r-=n; else if(op==='B')r+=n; else if(op==='C')c+=n; else if(op==='D')c-=n;
                else if(op==='E'){r+=n;c=0;} else if(op==='F'){r-=n;c=0;} else if(op==='G')c=n-1; else if(op==='d')r=n-1;
                else if(op==='s')saved=[r,c]; else if(op==='u')[r,c]=saved;
                else if(op==='J'||op==='K')for(let i=0;i<2000;i++){
                    if(op==='K'&&Math.floor(i/80)!==r)continue;
                    if(p[0]===2||(p[0]===0&&i>=r*80+c)||(p[0]===1&&i<=r*80+c))grid[i]=[32,f,b];
                }
                bounded(); continue;
            }
            if(m[0]==='\n'){r++;c=0;bounded();continue;}
            if(m[0].startsWith('{')&&m[0].length>1){
                const width=Math.min(80-c,Number(m[0].match(/:(\d+)\}/)?.[1]||m[0].length));
                grid[r*80+c]=[32,f,b,m[0],width];
                for(let x=1;x<width;x++)grid[r*80+c+x]=[32,f,b,'',-x];
                c+=width;
            }else{
                const k=m[0].charCodeAt(0); if(k>=32&&k!==127)grid[r*80+c]=[k,f,b]; c++;
            }
            if(c>=80){c=0;r++;} bounded();
        }
        return grid;
    }
    function serialize(grid) {
        let result='\x1b[0m\x1b[2J';
        for(let i=0;i<2000;){
            const [ch,f,b,token,w]=grid[i]; if(w<0){i++;continue;}
            const row=Math.floor(i/80),col=i%80;
            result+='\x1b['+(row+1)+';'+(col+1)+'H\x1b[0;'+(f<8?30+f:90+f-8)+';'+(b<8?40+b:100+b-8)+'m';
            if(token){result+=token;i+=w;continue;}
            let j=i;
            while(j<(row+1)*80&&grid[j][1]===f&&grid[j][2]===b&&!grid[j][3]&&!(grid[j][4]<0))result+=String.fromCharCode(grid[j++][0]);
            i=j;
        }
        return result+'\x1b[0m';
    }
    document.querySelectorAll('[data-ansi-editor]').forEach(container=>{
        const workspace=container.querySelector('[data-ansi-workspace]'), output=container.querySelector('[name=edited_artwork]');
        container.querySelector('[data-edit-ansi]').addEventListener('click',()=>{
            if(workspace.childElementCount){workspace.hidden=!workspace.hidden;return;}
            let grid=parse(atob(container.dataset.art)),fg=7,bg=0,brush=219,mode='draw',cursor=0,down=false,anchor=0;
            const history=[],redo=[]; const snapshot=()=>{history.push(grid.map(a=>a.slice()));if(history.length>30)history.shift();redo.length=0;};
            const canvas=make('canvas','',{width:800,height:400,tabindex:0,'aria-label':'ANSI 80 by 25 artwork grid'});
            canvas.style.cssText='max-width:100%;height:auto;touch-action:none;border:1px solid #777;cursor:crosshair';
            const ctx=canvas.getContext('2d'); ctx.font='16px monospace';ctx.textBaseline='top';
            const paint=()=>{
                grid.forEach(([ch,f,b,token,w],i)=>{const x=i%80*10,y=Math.floor(i/80)*16;ctx.fillStyle=palette[b];ctx.fillRect(x,y,10,16);ctx.fillStyle=palette[f];ctx.fillText(token?token[0]:w<0?' ':decode(ch),x,y);});
                grid.forEach((cell,i)=>{if(cell[3]){ctx.fillStyle=palette[cell[1]];ctx.fillText(cell[3].slice(0,cell[4]),i%80*10,Math.floor(i/80)*16);}});
                ctx.strokeStyle='#ff8800';ctx.strokeRect(cursor%80*10+.5,Math.floor(cursor/80)*16+.5,9,15);
            };
            const eraseToken=i=>{
                const w=grid[i][4];if(w<0)i+=w;
                if(grid[i][3]){const width=grid[i][4];for(let j=0;j<width;j++)grid[i+j]=blank();}
            };
            const set=(i,ch)=>{eraseToken(i);grid[i]=[ch,fg,bg];};
            const cell=e=>{const r=canvas.getBoundingClientRect();return Math.min(1999,Math.max(0,Math.floor((e.clientY-r.top)*25/r.height)*80+Math.min(79,Math.max(0,Math.floor((e.clientX-r.left)*80/r.width)))));};
            const line=(a,z)=>{
                let x=a%80,y=Math.floor(a/80),x2=z%80,y2=Math.floor(z/80);
                const dx=Math.abs(x2-x),dy=-Math.abs(y2-y),sx=x<x2?1:-1,sy=y<y2?1:-1;
                let err=dx+dy;for(;;){set(y*80+x,brush);if(x===x2&&y===y2)break;
                    const e=2*err;if(e>=dy){err+=dy;x+=sx;}if(e<=dx){err+=dx;y+=sy;}}
            };
            const flood=i=>{
                const source=grid[i].slice(0,3).join(',');const seen=new Set(),queue=[i];
                while(queue.length){const n=queue.pop();if(seen.has(n)||grid[n][3]||grid[n][4]<0||grid[n].slice(0,3).join(',')!==source)continue;
                    seen.add(n);set(n,brush);if(n%80>0)queue.push(n-1);if(n%80<79)queue.push(n+1);if(n>=80)queue.push(n-80);if(n<1920)queue.push(n+80);}
            };
            canvas.addEventListener('pointerdown',e=>{cursor=anchor=cell(e);canvas.focus();if(mode!=='text'){snapshot();down=true;canvas.setPointerCapture(e.pointerId);
                if(mode==='fill'){flood(cursor);down=false;}else if(mode==='draw'||mode==='erase')set(cursor,mode==='erase'?32:brush);}paint();});
            canvas.addEventListener('pointermove',e=>{if(down){cursor=cell(e);if(mode==='draw'||mode==='erase')set(cursor,mode==='erase'?32:brush);paint();}});
            canvas.addEventListener('pointerup',()=>{
                if(down&&mode==='line')line(anchor,cursor);
                if(down&&mode==='box'){
                    const a=Math.floor(anchor/80)*80+cursor%80,z=Math.floor(cursor/80)*80+anchor%80;
                    line(anchor,a);line(a,cursor);line(cursor,z);line(z,anchor);
                }
                down=false;paint();
            });canvas.addEventListener('pointercancel',()=>{down=false;});
            canvas.addEventListener('keydown',e=>{
                const moves={ArrowLeft:-1,ArrowRight:1,ArrowUp:-80,ArrowDown:80};
                if(Object.hasOwn(moves,e.key)){e.preventDefault();cursor=Math.max(0,Math.min(1999,cursor+moves[e.key]));paint();return;}
                if(e.ctrlKey||e.altKey||e.metaKey)return;
                const ch=e.key==='Backspace'||e.key==='Delete'?32:encode(e.key);
                if(ch>=0){e.preventDefault();snapshot();set(cursor,ch);cursor=Math.min(1999,cursor+1);paint();}
            });
            const toolbar=make('p');
            toolbar.append(field('Tool',mode,v=>{mode=v;},['draw','erase','text','line','box','fill']),field('Foreground','7',v=>{fg=Number(v);},palette.map((_,i)=>String(i))),
                field('Background','0',v=>{bg=Number(v);},palette.map((_,i)=>String(i))));
            const chars=make('div');
            for(const ch of [' ',...high.filter(x=>/[░▒▓│┤╡╢╖╕╣║╗╝╜╛┐└┴┬├─┼╞╟╚╔╩╦╠═╬╧╨╤╥╙╘╒╓╫╪┘┌█▄▌▐▀■]/u.test(x))]){
                chars.append(button(ch===' '?'Space':ch,()=>{brush=encode(ch);mode='draw';canvas.focus();}));
            }
            toolbar.append(button('Undo',()=>{if(history.length){redo.push(grid);grid=history.pop();paint();}}),
                button('Redo',()=>{if(redo.length){history.push(grid);grid=redo.pop();paint();}}),
                button('Clear',()=>{if(window.confirm('Clear artwork?')){snapshot();grid=fresh();paint();}}));
            toolbar.append(button('Insert placeholder',()=>{
                const token=window.prompt('Placeholder, e.g. {CALLER_NAME:20}');
                if(!token||!/^\{[A-Z_]+:[1-9][0-9]?\}$/.test(token))return;
                const width=Number(token.match(/:(\d+)/)[1]);if(cursor%80+width>80){window.alert('Placeholder must fit on this row.');return;}
                snapshot();for(let x=0;x<width;x++)eraseToken(cursor+x);
                grid[cursor]=[32,fg,bg,token,width];for(let x=1;x<width;x++)grid[cursor+x]=[32,fg,bg,'',-x];paint();
            }));
            workspace.append(toolbar,chars,canvas,make('p','Use the grid to draw or type. Orange outline marks the cursor. Dynamic menu entries and prompts are drawn separately; keep their rectangles clear. Select Apply before saving the screen.'));
            workspace.append(button('Apply artwork',()=>{
                const bytes=serialize(grid);
                if(bytes.length>32768){window.alert('Artwork exceeds 32 KiB. Reduce the color changes.');return;}
                output.value=btoa(bytes);
                const form=container.closest('form'), layout=JSON.parse(container.dataset.layout);
                for(const [key,value] of Object.entries(layout)){const input=form.querySelector('[name="layout['+key+']"]');if(input && !container.dataset.applied)input.value=value;}
                container.dataset.applied='1';
                const clear=form.querySelector('[name=clear_artwork]');if(clear)clear.checked=false;
                notice.textContent='Artwork staged. Save screen to commit it.';
            }));
            const notice=make('p');workspace.append(notice);paint();
        });
    });

    // Expand nested editors on direct links and after WordPress save redirects.
    const screens = document.querySelector?.('.cm-terminal-screens');
    if (screens) {
        const reveal = () => {
            const target = document.getElementById(window.location.hash.slice(1));
            if (!target || !screens.contains(target) || target.tagName !== 'SUMMARY') return;
            for (let panel = target.closest('details'); panel; panel = panel.parentElement.closest('details')) {
                panel.open = true;
            }
            target.focus({preventScroll: true});
            target.scrollIntoView();
        };
        window.addEventListener('hashchange', reveal);
        screens.addEventListener('click', event => {
            const link = event.target.closest('a[href^="#"]');
            if (link && link.hash === window.location.hash) reveal();
        });
        reveal();
    }
})();
