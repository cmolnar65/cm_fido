(() => {
    const panel = document.querySelector('#axip-maintenance');
    if (!panel) return;
    const get = selector => panel.querySelector(selector);
    const form = get('form');
    const status = get('[role=status]');
    let current = {}, pending = false;
    function button(label, click) {
        const b = document.createElement('button');
        b.className = 'button';
        b.textContent = label;
        b.onclick = click;
        return b;
    }
    function report(id, page, rows) {
        const box = get('[data-rows]');
        const table = document.createElement('table');
        table.className = 'widefat striped';
        const fields = ['id','session','peer','kind','status','reason','decision','stored','proposals'];
        const header = table.insertRow();
        fields.forEach(key => header.insertCell().textContent = key);
        rows.forEach(item => {
            const row = table.insertRow();
            fields.forEach(key => row.insertCell().textContent = item[key] ?? '');
        });
        box.replaceChildren(table);
        if (page) box.append(button('Previous', () => send('report',{id,page:page-1})));
        if (rows.length === 50) box.append(button('Next', () => send('report',{id,page:page+1})));
    }
    function show(job) {
        if (job.id !== current.id) get('[data-rows]').replaceChildren();
        current = job;
        const active = ['queued','scanning','preview','approved','waiting'].includes(job.state);
        form.querySelector('button').disabled = active;
        get('[data-approve]').hidden = job.state !== 'preview' || !job.total;
        get('[data-approve]').textContent = job.operation === 'delete' ? 'Permanently delete archived files' : 'Apply preview';
        get('[data-cancel]').hidden = !active;
        get('[data-report]').hidden = !job.scanned || ['scanning','queued'].includes(job.state);
        status.textContent = job.id ? job.operation+' · '+job.mode+' · '+job.state+' · '+job.scanned+
            ' scanned · '+job.total+' eligible '+(job.operation === 'recover' ? 'sessions' : 'files')+
            ' · '+job.done+' completed · '+job.skipped+' skipped' : 'No queued job';
        get('progress').max = job.total || 1;
        get('progress').value = (job.done || 0)+(job.skipped || 0);
        get('[data-counts]').textContent = Object.entries(job.counts || {}).map(([k,v]) => k+'  '+v).join('\n');
    }
    async function send(command, values={}) {
        if (pending) return;
        pending = true;
        try {
            const body = new URLSearchParams({...values,command,action:'cm_fido_axip_maintenance',_ajax_nonce:form.elements._ajax_nonce.value});
            const response = await fetch(window.ajaxurl,{method:'POST',body});
            const {success,data} = await response.json();
            if (!success) throw Error(data || 'Request refused');
            show(data.job);
            if (data.rows) report(values.id,values.page,data.rows);
            if (data.history) {
                const history = get('[data-history]');
                history.replaceChildren();
                data.history.forEach(j => {
                    const line = document.createElement('p');
                    line.textContent = new Date(j.updated*1000).toLocaleString()+' · user '+j.actor+' · '+j.operation+' · '+j.state+' · '+j.done+' completed · '+j.skipped+' skipped ';
                    if (j.scanned) line.append(button('Inventory',()=>send('report',{id:j.id,page:0})));
                    if (j.operation === 'archive' && j.done) line.append(button('Preview rollback',()=>send('start',{operation:'restore',mode:'idle',rollback:j.id})));
                    history.append(line);
                });
            }
        } catch (e) { status.textContent = e.message; }
        finally { pending = false; }
    }
    form.onsubmit = e => { e.preventDefault(); send('start',Object.fromEntries(new FormData(form))); };
    get('[data-approve]').onclick = () => {
        const deleting = current.operation === 'delete';
        const message = deleting ? 'Permanently delete '+current.total+' archived files? This cannot be undone.' :
            'Apply this action to '+current.total+' items? '+(current.operation === 'recover' ? 'Mail storage cannot be undone here.' : '');
        if (window.confirm(message)) send('approve',{id:current.id,confirm_delete:deleting ? '1' : ''});
    };
    get('[data-cancel]').onclick = () => send('cancel',{id:current.id});
    get('[data-report]').onclick = () => send('report',{id:current.id,page:0});
    send('status');
    setInterval(() => {
        if (['queued','scanning','approved','waiting','preview'].includes(current.state)) send('status');
    },3000);
})();
