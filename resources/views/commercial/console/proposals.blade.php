@verbatim
    // ── Proposals ─────────────────────────────────────────────────────────────
    routes.proposals = async (id) => id ? proposalPage(id) : proposalList();

    async function proposalList() {
        const q = query(); const r = await api('/proposals?' + new URLSearchParams({ page: q.page || 1, status: q.status || '', per_page: 25 }));
        const FILTERS = [['', 'All'], ['draft,changes_requested,rejected,pending_approval,approved', 'Not sent'], ['sent', 'Sent'], ['accepted', 'Accepted'], ['expired', 'Expired']];
        view.innerHTML = `<div class="cc-card"><div class="mb-3">${FILTERS.map(([k, label]) => `<a class="btn btn-sm mr-1 mb-1 ${(q.status || '') === k ? 'btn-primary' : 'btn-outline-secondary'}" href="#/proposals?${new URLSearchParams({ status: k })}">${label}</a>`).join('')}</div>
            ${table([['Number', (p) => `<a href="#/proposals/${p.id}">${esc(p.number)} v${p.version}</a>`], ['Organization', (p) => p.lead_id ? `<a href="#/leads/${p.lead_id}">${esc(p.org_name)}</a>` : esc(p.org_name)], ['Status', (p) => badge(p.status)], ['Sent', (p) => esc(day(p.sent_at))], ['Valid until', (p) => esc(day(p.valid_until))], ['Created', (p) => esc(day(p.created_at))]], r.data.items, 'No proposals here. Start from a request.')}
            ${pager(r.data.pagination, '#/proposals?' + new URLSearchParams({ status: q.status || '' }) + '&')}</div>`;
    }

    // What the customer reads, laid out like the proposal PDF: logo and title, the brand band, grid tables, and the app's
    // round stamp laid over the corner (it takes no space) once accepted.
    const previewHtml = (p) => {
        const facts = [['Prepared for', p.org_name], ['Proposal', p.number], ['Version', p.version], ['Valid until', day(p.valid_until)], ['Prices in', p.currency], ['Kind', p.pilot ? 'Pilot' : 'Full account']];
        const price = (m) => m ? `${esc(m.display)}${m.kes_display ? `<div class="cc-sub">${esc(m.kes_display)}</div>` : ''}` : '—';
        const stamp = p.status.value === 'accepted' ? `<div class="cc-stamp" title="${esc([day(p.accepted_at), p.accepted_by].filter(Boolean).join(' · '))}"><i class="cc-ring"></i>
            <div><div class="t">PROPOSAL</div><div class="w">ACCEPTED</div><div class="r"></div><div class="t">${esc(day(p.accepted_at))}</div></div></div>` : '';
        return `<div class="cc-doc">${stamp}
            <div class="cc-doc-head"><img src="/images/logo.png" alt="Tujitume"><span>Proposal</span></div>
            <div class="cc-band">${facts.map(([k, v]) => `<div><span>${esc(k)}</span><b>${esc(v ?? '—')}</b></div>`).join('')}</div>
            ${p.customer_preview.map((s) => `<h6>${esc(s.title)}</h6>${s.body ? `<p class="small mb-2" style="white-space:pre-line">${esc(s.body)}</p>` : ''}
                ${s.lines?.length ? `<table class="cc-gt"><thead><tr><th>Item</th><th class="text-right">Normal price</th><th class="text-right">${p.pilot ? 'Pilot price' : 'Introductory price'}</th></tr></thead><tbody>
                    ${s.lines.map((l) => `<tr><td>${esc(l.description)}</td><td class="text-right text-nowrap">${price(l.normal_price)}</td><td class="text-right text-nowrap">${l.pilot_price ? `${price(l.pilot_price)}<div class="cc-sub">until ${esc(day(l.pilot_price_expires_at))}</div>` : '—'}</td></tr>`).join('')}</tbody></table>` : ''}
                ${s.items?.length ? `<table class="cc-gt">${s.items.map((i) => `<tr><td class="k">${esc(i.label)}</td><td style="white-space:pre-line">${esc(i.value ?? '')}</td></tr>`).join('')}</table>` : ''}`).join('')}
        </div>`;
    };

    async function proposalPage(id) {
        const { data: p } = await api('/proposals/' + id);
        const st = p.status.value; const draft = ['draft', 'changes_requested', 'rejected'].includes(st);
        const btn = (a, label, cls = 'outline-secondary') => `<button class="btn btn-sm btn-${cls}" data-a="${a}">${esc(label)}</button>`;
        const edit = (label) => `<a class="btn btn-sm btn-outline-secondary" href="#/calculator?lead=${p.lead_id}&proposal=${p.id}">${esc(label)}</a>`;
        const buttons = [];
        if (single() && (draft || ['pending_approval', 'approved'].includes(st))) buttons.push(btn('approve-and-send', 'Approve and send to the customer', 'success'));
        if (!single() && draft) buttons.push(btn('submit-for-approval', 'Submit for approval', 'success'));
        if (!single() && st === 'pending_approval' && can('approve')) buttons.push(btn('approve', 'Approve', 'success'), btn('request-changes', 'Ask for changes', 'outline-warning'), btn('reject', 'Reject', 'outline-danger'));
        if (!single() && st === 'approved') buttons.push(btn('send', 'Send to the customer', 'success'));
        if (st === 'sent') buttons.push(btn('copy', 'Copy the customer’s link', 'primary'), btn('send', 'Send it again'));
        if (draft || (single() && st === 'pending_approval')) buttons.push(edit('Edit'));
        if (['approved', 'sent', 'expired'].includes(st)) buttons.push(edit(st === 'expired' ? 'Price it again' : 'Change it (new version)'));
        if (st === 'accepted') buttons.push(p.contract ? `<a class="btn btn-sm btn-success" href="#/contracts/${p.contract.id}">${p.contract.status === 'pending' ? 'Open the contract and launch it' : 'Open the contract'}</a>` : btn('contract', 'Create the contract', 'success'));
        buttons.push(btn('pdf', 'PDF'));
        const said = { draft: 'Not sent yet.', changes_requested: 'Changes were asked for.', rejected: 'It was rejected.', pending_approval: single() ? 'Not sent yet.' : 'Waiting for approval.', approved: 'Approved, not sent yet.',
            sent: `Sent ${day(p.sent_at)} to ${p.contact.email || 'the customer'}. Waiting for them to accept; nothing to do now.`, accepted: `Accepted ${day(p.accepted_at)}.`, expired: 'It expired before the customer accepted.', superseded: 'A newer version replaced this one.' }[st] || '';
        const internal = p.internal; const violations = (internal.violations || []).filter((v) => v.severity !== 'warn' || v.code !== 'staff_rate_missing');
        view.innerHTML = `<a href="#/proposals">‹ Proposals</a>
        <div class="cc-card cc-next ${['sent', 'superseded'].includes(st) ? 'cc-wait' : ''} mt-2"><div class="d-flex justify-content-between flex-wrap"><div><h4 class="mb-1">${esc(p.number)} v${p.version} · <a href="#/leads/${p.lead_id}">${esc(p.org_name)}</a></h4><div>${esc(said)}</div><div class="cc-sub">Valid until ${esc(day(p.valid_until))}</div></div><div>${badge(p.status)}</div></div>
            <div class="d-flex flex-wrap mt-3" style="gap:.5rem">${buttons.join('')}</div>
            ${st === 'sent' ? `<details class="cc-sec mt-3"><summary>They accepted another way (email, signed PDF)?</summary><form id="ac" class="cc-grid mt-2">${field('name', 'Who accepted', p.contact.name || '', { attrs: 'required' })}${field('title', 'Their role', p.contact.role || '')}${field('email', 'Their email', p.contact.email || '', { type: 'email' })}${select('first_payment', 'How they start', [['trial', 'Trial: part of the credits until the first invoice is paid'], ['pay_now', 'Pay the first invoice first, credits after']], 'trial')}<div><button class="btn btn-sm btn-success mt-3">Record the acceptance</button></div></form></details>` : ''}</div>
        <div class="cc-split"><div class="cc-pane"><div class="cc-card"><h5>What the customer reads</h5>${previewHtml(p)}</div></div>
        <div class="cc-pane">
            ${violations.length ? `<div class="cc-card"><h5>Price checks</h5>${violations.map((v) => `<div class="small mb-1">${sev(v.severity)} ${esc(v.message)}</div>`).join('')}</div>` : ''}
            ${more('Internal details (staff only)', `${dl([['Subscription margin', pct(internal.margin_snapshot?.subscription)], ['Pilot price margin', internal.margin_snapshot?.pilot_subscription ? pct(internal.margin_snapshot.pilot_subscription) : null], ['Setup margin', pct(internal.margin_snapshot?.implementation)], ['When AI credits run out', controlLabel(p.control_mode)]])}
                ${internal.concessions?.length ? '<h6>Exceptions on record</h6>' + internal.concessions.map((c) => `<div class="small mb-1"><strong>${esc((c.violation_code || c.type).replace(/_/g, ' '))}</strong>: ${esc(c.reason)}${c.strategic_reason ? ' ' + esc(c.strategic_reason) : ''} <span class="cc-sub">until ${esc(day(c.expires_at))}${single() ? '' : ' · ' + esc(c.status)}</span></div>`).join('') : ''}
                ${!single() && internal.approvals?.length ? '<h6 class="mt-3">Approvals</h6>' + table([['Decision', (a) => esc(a.decision || 'open')], ['Comment', (a) => esc(a.comment || '')], ['On', (a) => esc(day(a.decided_at))]], internal.approvals) : ''}
                <h6 class="mt-3">Versions</h6>${p.versions.map((v) => `<a class="mr-2" href="#/proposals/${v.id}">v${v.version} (${esc(v.status.replace(/_/g, ' '))})</a>`).join('')}`)}</div></div>`;
        const call = (action, body) => async (b) => { if (await press(b, () => post('/proposals/' + id + '/' + action, body))) go(location.hash); };
        const withComment = (action) => (b) => { const comment = prompt('What should the preparer know? (required)'); if (comment) call(action, { comment })(b); };
        onAct({
            'approve-and-send': (b) => confirm(`Send the proposal to ${p.contact.email || 'the customer'}?`) && call('approve-and-send')(b),
            'submit-for-approval': call('submit-for-approval'), approve: call('approve'), reject: withComment('reject'), 'request-changes': withComment('request-changes'),
            send: (b) => confirm(`Send the proposal to ${p.contact.email || 'the customer'}?`) && call('send')(b),
            contract: async (b) => { const r = await press(b, () => post('/contracts', { proposal_id: +id }), 'The contract is ready.'); if (r) go('#/contracts/' + r.data.id); },
            pdf: () => openFile('/proposals/' + id + '/pdf'),
            copy: async () => { try { await navigator.clipboard.writeText(p.share_url); flash('Link copied.'); } catch (e) { prompt('Copy this link:', p.share_url); } },
        });
        onSubmit('ac', async (d, f, b) => { if (await press(b, () => post('/proposals/' + id + '/accept', { name: d.name, title: d.title || null, email: d.email || null, first_payment: d.first_payment || 'trial' }))) go(location.hash); });
    }

    // ── With a second approver only ───────────────────────────────────────────
    routes.approvals = async () => {
        const r = await api('/approvals');
        view.innerHTML = `<div class="cc-card"><div class="cc-sub mb-2">You cannot decide what you asked for yourself. ${can('approve') ? '' : '<strong>You need the approve permission to decide.</strong>'}</div>${table([['Type', (a) => esc(a.subject_type.replace(/_/g, ' '))], ['Subject', (a) => a.subject_type === 'proposal' ? `<a href="#/proposals/${a.subject_id}">${esc(a.subject?.number || '')} v${esc(a.subject?.version || '')}</a>` : `#${esc(a.subject_id)} ${a.subject?.version ? 'v' + esc(a.subject.version) : ''} <code class="small">${esc(a.subject?.payload ? JSON.stringify(a.subject.payload) : '')}</code>`],
            ['Requested', (a) => esc(day(a.created_at))], ['Decide', (a) => a.subject_type === 'proposal' ? `<a href="#/proposals/${a.subject_id}">Open</a>` : can('approve') ? `<button class="btn btn-sm btn-success mr-1" data-d="approved" data-id="${a.id}">Approve</button><button class="btn btn-sm btn-outline-danger" data-d="rejected" data-id="${a.id}">Reject</button>` : '']], r.data.items, 'Nothing is waiting for approval.')}</div>`;
        view.querySelectorAll('[data-d]').forEach((b) => { b.onclick = async () => { if (await press(b, () => post('/approvals/' + b.dataset.id + '/decide', { decision: b.dataset.d, comment: prompt('Comment (optional):') || null }), 'Decision recorded.')) go(location.hash); }; });
    };
    routes.concessions = async () => {
        const r = await api('/concessions');
        view.innerHTML = `<div class="cc-card"><div class="cc-sub mb-2">Everything agreed below the standard, with its reason and end date. One negotiation never becomes the new standard.</div>
            ${table([['Proposal', (c) => `<a href="#/proposals/${c.subject_id}">#${c.subject_id}</a>`], ['What', (c) => esc((c.violation_code || c.type).replace(/_/g, ' '))], ['Reason', (c) => esc(c.reason) + (c.strategic_reason ? `<div class="cc-sub">${esc(c.strategic_reason)}</div>` : '')], ['Until', (c) => esc(day(c.expires_at))], ['Status', (c) => esc(c.status)]], r.data.items, 'Nothing recorded.')}${pager(r.data.pagination, '#/concessions?')}</div>`;
    };
@endverbatim
