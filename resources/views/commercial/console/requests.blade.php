@verbatim
    // ── Requests: who has to act next, then one page per request ──────────────
    const VIEWS = [['todo', 'To do'], ['waiting', 'Waiting for the customer'], ['running', 'Running'], ['closed', 'Closed'], ['all', 'All']];
    const stepHref = (l) => {
        const s = l.next_step;
        if (s.key === 'price') return '#/calculator?lead=' + l.id;
        if (['approve', 'send', 'wait_acceptance', 'contract'].includes(s.key)) return '#/proposals/' + s.proposal_id;
        if (['launch', 'running', 'ended'].includes(s.key)) return '#/contracts/' + s.contract_id;
        return '#/leads/' + l.id;
    };

    routes.requests = routes.leads = async (id) => id ? requestPage(id) : requestList();

    async function requestList() {
        const q = query(); const v = q.view || 'todo';
        const params = { page: q.page || 1, q: q.q || '', per_page: 25 };
        if (v !== 'all') params.view = v;
        const r = await api('/leads?' + new URLSearchParams(params));
        const counts = r.data.counts || {};
        const emptyMsg = { todo: 'Nothing is waiting for you.', waiting: 'No customer is being waited for.' }[v] || 'No requests here yet. They arrive from "Start a Pilot" and "Request a Proposal" on the website.';
        view.innerHTML = `<div class="cc-card">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3"><div>${VIEWS.map(([k, label]) => `<a class="btn btn-sm mr-1 mb-1 ${k === v ? 'btn-primary' : 'btn-outline-secondary'}" href="#/requests?${new URLSearchParams({ view: k, q: q.q || '' })}">${esc(label)}${counts[k] !== undefined ? ` (${counts[k]})` : ''}</a>`).join('')}</div>
                <form id="lf" class="form-inline"><label class="sr-only" for="lq">Search</label><input id="lq" class="form-control form-control-sm mr-2" name="q" placeholder="Organization, email or reference" value="${esc(q.q || '')}" style="min-width:230px"><button class="btn btn-sm btn-outline-primary">Search</button></form></div>
            ${table([['Organization', (l) => `<a href="#/leads/${l.id}"><strong>${esc(l.org_name)}</strong></a><div class="cc-sub">${esc(l.reference)}${l.country ? ' · ' + esc(l.country) : ''}</div>`],
                ['Asked for', (l) => esc(l.source?.label)], ['Contact', (l) => `${esc(l.contact_name)}<div class="cc-sub">${esc(l.contact_email)}</div>`],
                ['Received', (l) => `${esc(day(l.created_at))}${l.form_submitted_at ? `<div class="cc-sub">Form sent ${esc(day(l.form_submitted_at))}</div>` : ''}`],
                ['Next step', (l) => v === 'todo' ? `<a class="btn btn-sm btn-success" href="${stepHref(l)}">${esc(l.next_step.label)}</a>` : `<a href="${stepHref(l)}">${esc(l.next_step.label)}</a>`]], r.data.items, emptyMsg)}
            ${pager(r.data.pagination, '#/requests?' + new URLSearchParams({ view: v, q: q.q || '' }) + '&')}
            <div class="mt-3"><a class="small" href="${API}/leads?export=csv">Download all as CSV</a></div></div>`;
        onSubmit('lf', (d) => go('#/requests?' + new URLSearchParams({ view: v, q: d.q })));
    }

    async function requestPage(id) {
        const { data: l } = await api('/leads/' + id);
        const s = l.next_step; const closed = s.key === 'closed';
        const main = {
            price: () => `<a class="btn btn-success" href="${stepHref(l)}">Check the price and send the proposal</a>`,
            approve: () => `<a class="btn btn-success" href="${stepHref(l)}">Open the proposal</a>`,
            send: () => `<a class="btn btn-success" href="${stepHref(l)}">Open the proposal and send it</a>`,
            contract: () => `<a class="btn btn-success" href="${stepHref(l)}">Open the proposal</a>`,
            launch: () => `<a class="btn btn-success" href="${stepHref(l)}">Open the contract and launch it</a>`,
            wait_form: () => `${linkButton(l.customer)} <a class="btn btn-sm btn-outline-secondary" href="#/calculator?lead=${l.id}">Price it without the form</a>`,
            wait_acceptance: () => `<a class="btn btn-sm btn-outline-secondary" href="${stepHref(l)}">Open the proposal</a>`,
            running: () => `<a class="btn btn-sm btn-outline-secondary" href="${stepHref(l)}">Open the contract</a>`,
            ended: () => `<a class="btn btn-sm btn-outline-secondary" href="${stepHref(l)}">Open the contract</a>`,
            closed: () => '<button class="btn btn-sm btn-outline-secondary" data-a="reopen">Open it again</button>',
        }[s.key]();
        const waits = ['wait_form', 'wait_acceptance', 'running', 'closed', 'ended'].includes(s.key);
        const sc = l.scope || {}; const vol = (k) => sc.volumes?.[k]?.ai_actions?.application_review ?? '';
        view.innerHTML = `<a href="#/requests">‹ Requests</a>
        <div class="cc-card cc-next ${waits ? 'cc-wait' : ''} mt-2"><div class="d-flex justify-content-between flex-wrap"><div>
                <h4 class="mb-1">${esc(l.org_name)}</h4><div class="cc-sub">${esc(l.source?.label)} · ${esc(l.reference)} · received ${esc(day(l.created_at))}${l.form_submitted_at ? ' · form sent ' + esc(day(l.form_submitted_at)) : l.draft_saved_at ? ' · draft saved ' + esc(day(l.draft_saved_at)) : ''}</div>
                <div class="mt-1">${esc(l.contact_name)}${l.contact_role ? ', ' + esc(l.contact_role) : ''} · <a href="mailto:${esc(l.contact_email)}">${esc(l.contact_email)}</a>${l.contact_phone ? ' · ' + esc(l.contact_phone) : ''}${l.country ? ' · ' + esc(l.country) : ''}</div>
                <div class="cc-sub mt-1">${accountLine(l.customer)}</div></div><div>${badge(l.status)}</div></div>
            <hr><div class="d-flex flex-wrap align-items-center" style="gap:.6rem">${s.key === 'price' && s.label.includes('expired') ? `<span>${esc(s.label)}.</span>` : waits ? `<span>${esc(closed && l.lost_reason ? 'Closed: ' + l.lost_reason : s.label)}.</span>` : ''}${main}${!waits && s.key !== 'wait_form' ? linkButton(l.customer) : ''}</div></div>
        <div class="row"><div class="col-lg-6"><div class="cc-card"><h5>What the customer asked for</h5>
                ${(l.brief.warnings || []).map((w) => `<div class="alert alert-warning py-2 small mb-2">Confirm with the customer: ${esc(w)}</div>`).join('')}
                ${l.form_submitted_at ? '' : '<div class="cc-sub mb-2">The customer has not sent the full form yet; this is what is known so far.</div>'}
                ${l.brief.sections.map((x, i) => `<details class="cc-sec" ${i < 2 ? 'open' : ''}><summary>${esc(x.label)}</summary>${dl(x.rows.map((r) => [r.label, r.value]))}</details>`).join('') || empty('No answers yet.')}</div></div>
        <div class="col-lg-6"><div class="cc-card"><h5>Scope</h5><div class="cc-sub mb-2">${sc.created_by ? 'Version ' + esc(sc.version) + ', edited by staff.' : 'Filled in from the customer’s answers.'} The customer reads the texts in the proposal.</div>
            <form id="sc"><div class="cc-grid">
                ${area('summary', 'Summary', sc.summary || '', { rows: 4 })}
                ${area('inclusions', 'Included (one per line)', (sc.inclusions || []).join('\n'), { rows: 5 })}
                ${area('exclusions', 'Not included (one per line)', (sc.exclusions || []).join('\n'), { rows: 3 })}
                ${field('n', 'AI reviews in a normal month', vol('normal'), { type: 'number', attrs: 'min="0"' })}${field('h', 'In a busy month', vol('high'), { type: 'number', attrs: 'min="0"' })}${field('x', 'In the busiest month', vol('exceptional'), { type: 'number', attrs: 'min="0"' })}
                ${select('ai_control_preference', 'When AI credits run out', [['', 'Use the standard'], ...CONTROLS], sc.ai_control_preference || '')}</div>
            <details class="cc-sec mt-2"><summary>More</summary><div class="cc-grid">${area('minimum_outcome', 'What makes it a success', sc.minimum_outcome || '')}${area('third_party_dependencies', 'Depends on others (one per line)', (sc.third_party_dependencies || []).join('\n'))}
                ${area('custom', 'Custom development, priced separately (one per line: description | hours)', (sc.custom_development_items || []).map((i) => i.description + (i.hours ? ' | ' + i.hours : '')).join('\n'))}</div></details>
            <div class="mt-3"><button class="btn btn-sm btn-success" type="submit">Save and calculate the price</button> <button class="btn btn-sm btn-outline-secondary" type="button" data-a="scope">Save only</button></div></form></div>
            ${l.proposals.length ? `<div class="cc-card"><h5>Proposals</h5>${table([['Number', (p) => `<a href="#/proposals/${p.id}">${esc(p.number)} v${p.version}</a>`], ['Status', (p) => esc(p.status.replace(/_/g, ' '))], ['Created', (p) => esc(day(p.created_at))]], l.proposals)}</div>` : ''}</div></div>
        ${more('More: contact details, notes, time, close', `<form id="lc" class="cc-grid">${field('org_name', 'Organization name', l.org_name)}${field('contact_name', 'Contact name', l.contact_name)}${field('contact_email', 'Contact email', l.contact_email, { type: 'email' })}${field('contact_phone', 'Phone', l.contact_phone || '')}
                ${field('contact_role', 'Role', l.contact_role || '')}${field('country', 'Country', l.country || '')}${field('sector', 'Sector', l.sector || '')}${orgPicker('Organization on Tujitume', l.customer?.organization)}${area('staff_notes', 'Staff notes (the customer never sees them)', l.staff_notes || '')}
                <div class="cc-wide"><button class="btn btn-sm btn-primary">Save</button></div></form><hr>
            ${closed ? '' : `<form id="lx" class="form-inline mb-3"><label class="sr-only" for="lxr">Reason</label><input id="lxr" class="form-control form-control-sm mr-2" name="lost_reason" placeholder="Reason, e.g. no budget" style="min-width:260px"><button class="btn btn-sm btn-outline-danger">Close this request</button></form>`}
            <h6>Time spent</h6>${table([['Date', (t) => esc(day(t.entry_date))], ['Type', (t) => esc(t.type.replace(/_/g, ' '))], ['Role', (t) => esc(t.role)], ['Hours', (t) => esc(t.hours)], ['Note', (t) => esc(t.note || '')]], l.time_entries, 'No time logged.')}
            <form id="te" class="cc-grid mt-2">${select('type', 'Type', [['implementation', 'Implementation'], ['support', 'Support'], ['account_management', 'Account management'], ['custom_work', 'Custom work']])}${field('role', 'Role', 'implementation')}${field('hours', 'Hours')}${field('entry_date', 'Date', today(), { type: 'date' })}
                ${select('is_recurring_custom', 'Happens every month?', [['0', 'No'], ['1', 'Yes']])}${field('note', 'Note')}<div><button class="btn btn-sm btn-outline-primary mt-3">Log time</button></div></form>`)}`;
        bindOrgPicker(); bindLink();

        const form = document.getElementById('sc'); const before = JSON.stringify(formData(form));
        const changed = () => JSON.stringify(formData(form)) !== before;
        leave = changed;
        const saveScope = async () => {
            const d = formData(form);
            // The other AI actions (documents, OCR) keep their share of the reviews
            const volume = (k, n) => {
                if (n === '' || +n <= 0) return undefined;
                const old = sc.volumes?.[k]?.ai_actions || {}; const was = +old.application_review || 0; const out = { application_review: +n };
                Object.keys(old).forEach((a) => { if (a !== 'application_review') out[a] = was ? Math.round(old[a] * +n / was) : old[a]; });
                return { ai_actions: out };
            };
            const volumes = Object.fromEntries(Object.entries({ normal: volume('normal', d.n), high: volume('high', d.h), exceptional: volume('exceptional', d.x) }).filter((e) => e[1]));
            return run(() => post('/leads/' + id + '/scopes', { summary: d.summary, minimum_outcome: d.minimum_outcome, inclusions: lines(d.inclusions), exclusions: lines(d.exclusions), third_party_dependencies: lines(d.third_party_dependencies),
                custom_development_items: lines(d.custom).map((x) => { const [description, hours] = x.split('|').map((y) => y.trim()); return hours ? { description, hours } : { description }; }),
                integrations: sc.integrations || [], volumes, ai_control_preference: d.ai_control_preference || null }), 'Scope saved.');
        };
        // A changed scope is priced again from the scope; otherwise the open draft is kept as it is
        form.onsubmit = async (e) => { e.preventDefault(); if (!changed()) return go('#/calculator?lead=' + id); const r = await saveScope(); if (r) go('#/calculator?lead=' + id + '&fresh=1'); };
        onAct({
            scope: async () => { if (await saveScope()) go(location.hash); },
            reopen: async (b) => { if (await press(b, () => post('/leads/' + id, { status: l.form_submitted_at ? 'scoping' : 'new' }, 'PATCH'), 'The request is open again.')) go(location.hash); },
        });
        onSubmit('lc', async (d, f, b) => {
            if (d.organization && !orgId(d.organization)) return flash('Choose the organization from the list.', 'danger');
            const { organization, ...rest } = d;
            if (await press(b, () => post('/leads/' + id, { ...rest, ...(orgId(organization) ? { organization_id: orgId(organization) } : {}) }, 'PATCH'), 'Saved.')) go(location.hash);
        });
        onSubmit('lx', async (d, f, b) => { if (!d.lost_reason) return flash('Write the reason first.', 'danger'); if (confirm('Close this request?') && await press(b, () => post('/leads/' + id, { status: 'lost', lost_reason: d.lost_reason }, 'PATCH'), 'The request is closed.')) go(location.hash); });
        onSubmit('te', async (d, f, b) => { if (await press(b, () => post('/time-entries', { ...d, lead_id: +id, organization_id: l.organization_id || null, is_recurring_custom: d.is_recurring_custom === '1' }), 'Time logged.')) go(location.hash); });
    }
@endverbatim
