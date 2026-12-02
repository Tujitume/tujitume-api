@extends('admin.layout.mainlayout_admin')

{{--
  Commercial staff console (pricing, proposals, approvals, contracts, costing, policy, billing, reports).
  A small hash-routed page over the staff JSON API at /api/v1/commercial/admin (admin session + CSRF).
  INTERNAL: shows costs, factors and margins. Customer previews are rendered from the customer whitelist endpoint.
--}}
@section('content')
<div class="page-wrapper">
<div class="content container-fluid" id="cc-root">
    <div class="page-header d-flex align-items-center justify-content-between flex-wrap">
        <div><h3 class="page-title mb-0">Commercial</h3><div class="text-muted small">Pilot pricing, proposals, contracts, AI credits and invoices · one calculator, one approval flow</div></div>
        <div class="small text-muted" id="cc-me"></div>
    </div>
    <ul class="nav nav-tabs mb-3" id="cc-nav">
        @foreach(['leads' => 'Leads', 'calculator' => 'Calculator', 'proposals' => 'Proposals', 'approvals' => 'Approvals', 'concessions' => 'Concessions', 'contracts' => 'Contracts', 'costing' => 'Costing', 'policy' => 'Policy & rate cards', 'billing' => 'Invoices & payments', 'reports' => 'Reports', 'health' => 'Health & audit'] as $k => $label)
            <li class="nav-item"><a class="nav-link" data-tab="{{ $k }}" href="#/{{ $k }}">{{ $label }}</a></li>
        @endforeach
    </ul>
    <div id="cc-flash"></div>
    <div id="cc-view"><div class="text-muted p-4">Loading…</div></div>
</div>
</div>

<style>
    #cc-root .cc-card { background:#fff; border:1px solid #e5e7eb; border-radius:.6rem; padding:1rem 1.25rem; margin-bottom:1rem; }
    #cc-root table.cc { width:100%; font-size:13px; } #cc-root table.cc th { background:#f8fafc; font-weight:600; font-size:12px; text-transform:uppercase; color:#475569; }
    #cc-root table.cc td, #cc-root table.cc th { padding:.45rem .55rem; border-bottom:1px solid #eef2f7; vertical-align:top; }
    #cc-root .cc-badge { display:inline-block; border-radius:999px; padding:.1rem .55rem; font-size:11px; font-weight:600; }
    #cc-root .cc-success{background:#dcfce7;color:#166534} #cc-root .cc-warning{background:#fef3c7;color:#92400e} #cc-root .cc-danger{background:#fee2e2;color:#991b1b}
    #cc-root .cc-info{background:#dbeafe;color:#1e40af} #cc-root .cc-neutral{background:#f1f5f9;color:#334155}
    #cc-root .cc-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(220px,1fr)); gap:.6rem 1rem; }
    #cc-root label.cc-l { font-size:12px; color:#475569; margin-bottom:.15rem; display:block; }
    #cc-root .cc-kpi { font-size:20px; font-weight:700; } #cc-root .cc-sub { font-size:11px; color:#64748b; }
    #cc-root pre.cc-json { background:#0f172a; color:#e2e8f0; padding:.75rem; border-radius:.5rem; font-size:11px; max-height:360px; overflow:auto; }
    #cc-root .cc-rows .row { margin-bottom:.35rem; }
</style>

<script>
(function () {
    const API = '/api/v1/commercial/admin';
    const CSRF = document.querySelector('meta[name="csrf_token"]')?.content || '{{ csrf_token() }}';
    const view = document.getElementById('cc-view');
    let me = { permissions: [] };

    // ── helpers ──────────────────────────────────────────────────────────────
    const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const money = (minor, cur = 'USD') => minor === null || minor === undefined ? '—' : cur + ' ' + (Number(minor) / 100).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    const toMinor = (v) => { if (v === '' || v === null || v === undefined) return null; const [i, f = ''] = String(v).trim().split('.'); return parseInt(i || '0', 10) * 100 + parseInt((f + '00').slice(0, 2), 10); };
    const micros = (m) => m === null || m === undefined ? '—' : (Number(m) / 1e6).toFixed(4);
    const badge = (s) => s ? `<span class="cc-badge cc-${esc(s.color || 'neutral')}">${esc(s.label || s.value)}</span>` : '';
    const sev = (v) => `<span class="cc-badge cc-${v === 'block' ? 'danger' : v === 'needs_approval' ? 'warning' : 'neutral'}">${esc(v)}</span>`;
    const can = (p) => (me.permissions || []).includes(p);
    const flash = (msg, type = 'success') => { document.getElementById('cc-flash').innerHTML = `<div class="alert alert-${type} alert-dismissible">${esc(msg)}<button type="button" class="close" data-dismiss="alert">&times;</button></div>`; window.scrollTo(0, 0); };
    const loading = () => view.innerHTML = '<div class="text-muted p-4"><span class="spinner-border spinner-border-sm mr-2"></span>Loading…</div>';
    const empty = (msg) => `<div class="text-center text-muted p-4">${esc(msg)}</div>`;

    async function api(path, opts = {}) {
        const res = await fetch(API + path, { credentials: 'same-origin', ...opts, headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': CSRF, ...(opts.headers || {}) } });
        let body = null; try { body = await res.json(); } catch (e) {}
        if (!res.ok) { const err = new Error(body?.message || ('Request failed (' + res.status + ')')); err.status = res.status; err.body = body; throw err; }
        return body;
    }
    const post = (p, data, method = 'POST') => api(p, { method, body: JSON.stringify(data || {}) });
    const errorBox = (e) => {
        if (e.status === 403) return `<div class="alert alert-warning">You do not have permission for this (${esc(e.body?.errors?.code || 'forbidden')}). Ask for the commercial permission with <code>php artisan commercial:staff</code>.</div>`;
        const v = e.body?.errors?.violations; const fields = e.body?.errors;
        return `<div class="alert alert-danger"><strong>${esc(e.message)}</strong>${e.body?.errors?.code ? ` <code>${esc(e.body.errors.code)}</code>` : ''}
            ${v ? '<ul class="mb-0 mt-2">' + v.map((x) => `<li>${sev(x.severity)} <code>${esc(x.code)}</code> ${esc(x.message)}</li>`).join('') + '</ul>' : ''}
            ${fields && !v && !fields.code ? '<pre class="cc-json mt-2">' + esc(JSON.stringify(fields, null, 2)) + '</pre>' : ''}</div>`;
    };
    async function run(fn, ok) { try { const r = await fn(); if (ok) flash(typeof ok === 'function' ? ok(r) : (r?.message || ok)); return r; } catch (e) { document.getElementById('cc-flash').innerHTML = errorBox(e); window.scrollTo(0, 0); return null; } }
    const table = (cols, rows, emptyMsg = 'Nothing here yet.') => !rows || !rows.length ? empty(emptyMsg) :
        `<div class="table-responsive"><table class="cc"><thead><tr>${cols.map((c) => `<th>${esc(c[0])}</th>`).join('')}</tr></thead><tbody>${rows.map((r) => `<tr>${cols.map((c) => `<td>${c[1](r)}</td>`).join('')}</tr>`).join('')}</tbody></table></div>`;
    const pager = (p, hashBase) => !p || p.last_page <= 1 ? '' : `<div class="mt-2 small">Page ${p.current_page} of ${p.last_page} · ${p.total} total
        ${p.current_page > 1 ? `<a class="ml-2" href="${hashBase}page=${p.current_page - 1}">‹ Prev</a>` : ''}${p.current_page < p.last_page ? `<a class="ml-2" href="${hashBase}page=${p.current_page + 1}">Next ›</a>` : ''}</div>`;
    const field = (name, label, value = '', type = 'text', extra = '') => `<div><label class="cc-l">${esc(label)}</label><input class="form-control form-control-sm" name="${name}" type="${type}" value="${esc(value)}" ${extra}></div>`;
    const select = (name, label, options, value = '') => `<div><label class="cc-l">${esc(label)}</label><select class="form-control form-control-sm" name="${name}">${options.map((o) => { const [v, l] = Array.isArray(o) ? o : [o, o]; return `<option value="${esc(v)}" ${String(v) === String(value ?? '') ? 'selected' : ''}>${esc(l)}</option>`; }).join('')}</select></div>`;
    const area = (name, label, value = '') => `<div style="grid-column:1/-1"><label class="cc-l">${esc(label)}</label><textarea class="form-control form-control-sm" rows="2" name="${name}">${esc(value)}</textarea></div>`;
    const formData = (form) => Object.fromEntries(new FormData(form).entries());
    // Organization picker: type to search, choose "#id · name"
    const orgPicker = (label, org) => `<div><label class="cc-l">${esc(label)}</label><input class="form-control form-control-sm" name="organization" list="cc-orgs" data-org autocomplete="off" placeholder="Type a name or email" value="${org ? esc('#' + org.id + ' · ' + (org.name || '')) : ''}"><datalist id="cc-orgs"></datalist></div>`;
    const orgId = (v) => { const m = /^#?(\d+)(?:\s|$)/.exec((v || '').trim()); return m ? +m[1] : null; };
    function bindOrgPicker() { const i = view.querySelector('[data-org]'); if (!i) return; let t;
        const load = async () => { try { const r = await api('/organizations?' + new URLSearchParams({ q: i.value.startsWith('#') ? '' : i.value })); document.getElementById('cc-orgs').innerHTML = r.data.map((o) => `<option value="${esc('#' + o.id + ' · ' + o.name)}">${esc(o.email || '')}</option>`).join(''); } catch (e) {} };
        i.oninput = () => { clearTimeout(t); t = setTimeout(load, 300); }; i.onfocus = load; }
    const customerInfo = (c) => !c ? '' : `<div class="cc-sub mt-2">${c.organization ? `Customer organization: <strong>#${esc(c.organization.id)} ${esc(c.organization.name)}</strong>` : `${esc(c.contact_email || 'The customer')} has no organization yet. Send the sign-up link so they can register.`}${c.invite ? ` Sign-up link: ${esc(c.invite.state)}, sent ${esc((c.invite.sent_at || '').slice(0, 10))}.` : ''}</div>
        ${!c.organization && c.lead_id ? `<button type="button" class="btn btn-sm btn-outline-success mt-1" data-invite="${esc(c.lead_id)}">Send sign-up link to customer</button>` : ''}`;
    const bindInvite = () => view.querySelectorAll('[data-invite]').forEach((b) => b.onclick = async () => { if (!confirm('Email the customer a one-time link to register their organization?')) return; b.disabled = true; await run(() => post('/leads/' + b.dataset.invite + '/invite'), (x) => x.message); b.disabled = false; });
    const query = () => Object.fromEntries(new URLSearchParams((location.hash.split('?')[1]) || ''));

    // ── router ───────────────────────────────────────────────────────────────
    const routes = {
        leads: (id) => id ? leadDetail(id) : leads(), calculator: () => calculator(), proposals: (id) => id ? proposalDetail(id) : proposals(),
        approvals: () => approvals(), concessions: () => concessions(), contracts: (id) => id ? contractDetail(id) : contracts(),
        costing: () => costing(), policy: () => policy(), billing: (id) => id ? invoiceDetail(id) : billing(), reports: () => reports(), health: () => health(),
    };
    async function route() {
        const [path] = location.hash.replace(/^#\//, '').split('?');
        const [tab = 'leads', id] = path.split('/');
        document.querySelectorAll('#cc-nav .nav-link').forEach((a) => a.classList.toggle('active', a.dataset.tab === tab));
        document.getElementById('cc-flash').innerHTML = '';
        loading();
        try { await (routes[tab] || routes.leads)(id); } catch (e) { view.innerHTML = errorBox(e); }
    }
    window.addEventListener('hashchange', route);

    // ── Leads ────────────────────────────────────────────────────────────────
    const LEAD_STATUSES = ['new','contacted','discovery','scoping','costing','proposal_draft','pending_approval','proposal_sent','accepted','contracted','launched','pilot_review','renewal','lost'];
    async function leads() {
        const q = query();
        const r = await api('/leads?' + new URLSearchParams({ page: q.page || 1, status: q.status || '', q: q.q || '' }));
        view.innerHTML = `<div class="cc-card"><form id="lf" class="form-inline mb-2">
            <input class="form-control form-control-sm mr-2" name="q" placeholder="Search organization, email, reference" value="${esc(q.q || '')}" style="min-width:260px">
            <select class="form-control form-control-sm mr-2" name="status"><option value="">All statuses</option>${LEAD_STATUSES.map((s) => `<option ${q.status === s ? 'selected' : ''}>${s}</option>`).join('')}</select>
            <button class="btn btn-sm btn-outline-primary mr-2">Filter</button><a class="btn btn-sm btn-outline-secondary" href="${API}/leads?export=csv">Export CSV</a></form>
            ${table([['Reference', (l) => `<a href="#/leads/${l.id}">${esc(l.reference)}</a>`], ['Organization', (l) => `<strong>${esc(l.org_name)}</strong><div class="cc-sub">${esc(l.country || '')} ${esc(l.sector || '')}</div>`],
                ['Contact', (l) => `${esc(l.contact_name)}<div class="cc-sub">${esc(l.contact_email)}</div>`], ['Source', (l) => esc(l.source?.label)], ['Status', (l) => badge(l.status)],
                ['Proposals', (l) => l.proposals_count ?? 0], ['Received', (l) => esc((l.created_at || '').slice(0, 10))]], r.data.items, 'No leads yet. Leads arrive from the website "Start a Pilot" / "Request a Proposal" forms.')}
            ${pager(r.data.pagination, '#/leads?' + new URLSearchParams({ status: q.status || '', q: q.q || '' }) + '&')}</div>`;
        document.getElementById('lf').onsubmit = (e) => { e.preventDefault(); const d = formData(e.target); location.hash = '#/leads?' + new URLSearchParams(d); };
    }

    async function leadDetail(id) {
        const { data: l } = await api('/leads/' + id);
        const q = l.qualification || {};
        const qual = Object.keys(q).map((area) => `<div class="mb-2"><strong class="text-capitalize">${esc(area)}</strong><div class="cc-sub">${Object.entries(q[area] || {}).map(([k, v]) => `${esc(k.replace(/_/g, ' '))}: <span class="text-dark">${esc(typeof v === 'boolean' ? (v ? 'yes' : 'no') : v)}</span>`).join(' · ') || '—'}</div></div>`).join('');
        view.innerHTML = `<a href="#/leads">‹ Leads</a>
        <div class="cc-card"><div class="d-flex justify-content-between flex-wrap"><div><h4 class="mb-0">${esc(l.org_name)}</h4><div class="cc-sub">${esc(l.reference)} · ${esc(l.source?.label)} · ${esc(l.contact_name)} &lt;${esc(l.contact_email)}&gt; ${esc(l.contact_role || '')}</div></div><div>${badge(l.status)}</div></div>
            <hr>${qual || empty('No qualification answers.')}${l.notes ? `<div class="cc-sub">Notes: ${esc(l.notes)}</div>` : ''}</div>
        <div class="cc-card"><h5>Pipeline</h5><form id="ls" class="cc-grid">
            ${select('status', 'Status', LEAD_STATUSES, l.status)}${field('lost_reason', 'Lost reason (when lost)', l.lost_reason || '')}${orgPicker('Linked organization', l.organization_id ? (l.customer?.organization || { id: l.organization_id }) : null)}
            ${field('integration_tags', 'Integration tags (comma separated)', (l.integration_tags || []).join(', '))}${area('staff_notes', 'Staff notes (evidence: willingness to pay, adoption)', l.staff_notes || '')}
            <div><button class="btn btn-sm btn-primary mt-3">Save</button> <a class="btn btn-sm btn-success mt-3" href="#/calculator?lead=${l.id}">Open calculator</a></div></form>${customerInfo(l.customer)}</div>
        <div class="cc-card"><h5>Scoping (versioned)</h5>${table([['v', (s) => s.version], ['Summary', (s) => esc(s.summary || '')], ['Custom development', (s) => esc((s.custom_development_items || []).map((i) => i.description).join('; '))],
            ['Volumes', (s) => `<code class="small">${esc(JSON.stringify(s.volumes || {}))}</code>`], ['Control preference', (s) => esc(s.ai_control_preference || '')]], l.scopes, 'No scope yet.')}
            <form id="sc" class="cc-grid mt-3">${area('summary', 'Scope summary')}${area('minimum_outcome', 'Minimum pilot outcome')}${area('inclusions', 'Included (one per line)')}${area('exclusions', 'Excluded (one per line)')}
            ${area('third_party_dependencies', 'Third-party dependencies (one per line)')}${area('custom', 'Custom development items, priced separately (one per line)')}
            ${field('n_reviews', 'Normal: AI reviews / period', '', 'number')}${field('h_reviews', 'High: AI reviews / period', '', 'number')}${field('x_reviews', 'Exceptional: AI reviews / period', '', 'number')}
            ${select('ai_control_preference', 'AI control when credits run out', [['', '—'], 'admin_approval', 'hard_stop', 'capped_payg'])}<div><button class="btn btn-sm btn-outline-primary mt-3">Save new scope version</button></div></form></div>
        <div class="cc-card"><h5>Proposals</h5>${table([['Number', (p) => `<a href="#/proposals/${p.id}">${esc(p.number)} v${p.version}</a>`], ['Status', (p) => esc(p.status)], ['Created', (p) => esc((p.created_at || '').slice(0, 10))]], l.proposals, 'No proposals yet.')}</div>
        <div class="cc-card"><h5>Time entries</h5>${table([['Date', (t) => esc((t.entry_date || '').slice(0, 10))], ['Type', (t) => esc(t.type)], ['Role', (t) => esc(t.role)], ['Hours', (t) => esc(t.hours)], ['Recurring custom', (t) => t.is_recurring_custom ? 'yes' : ''], ['Note', (t) => esc(t.note || '')]], l.time_entries, 'No time logged.')}
            <form id="te" class="cc-grid mt-2">${select('type', 'Type', ['implementation', 'support', 'account_management', 'custom_work'])}${field('role', 'Role (matches a staff rate)', 'implementation')}${field('hours', 'Hours', '', 'text')}
            ${field('entry_date', 'Date', new Date().toISOString().slice(0, 10), 'date')}${select('is_recurring_custom', 'Recurring custom work?', [['0', 'No'], ['1', 'Yes']])}${field('note', 'Note')}<div><button class="btn btn-sm btn-outline-primary mt-3">Log time</button></div></form></div>`;
        const lines = (s) => (s || '').split('\n').map((x) => x.trim()).filter(Boolean);
        bindOrgPicker(); bindInvite();
        document.getElementById('ls').onsubmit = async (e) => { e.preventDefault(); const d = formData(e.target);
            if (d.organization && !orgId(d.organization)) { flash('Choose the organization from the list.', 'danger'); return; }
            await run(() => post('/leads/' + id, { status: d.status, lost_reason: d.lost_reason || null, organization_id: orgId(d.organization), staff_notes: d.staff_notes, integration_tags: d.integration_tags.split(',').map((x) => x.trim()).filter(Boolean) }, 'PATCH'), 'Lead saved.'); };
        document.getElementById('sc').onsubmit = async (e) => { e.preventDefault(); const d = formData(e.target); const vol = (n) => n ? { ai_actions: { application_review: +n } } : undefined;
            const r = await run(() => post('/leads/' + id + '/scopes', { summary: d.summary, minimum_outcome: d.minimum_outcome, inclusions: lines(d.inclusions), exclusions: lines(d.exclusions), third_party_dependencies: lines(d.third_party_dependencies),
                custom_development_items: lines(d.custom).map((x) => ({ description: x })), volumes: { normal: vol(d.n_reviews), high: vol(d.h_reviews), exceptional: vol(d.x_reviews) }, ai_control_preference: d.ai_control_preference || null }), 'Scope saved.');
            if (r) route(); };
        document.getElementById('te').onsubmit = async (e) => { e.preventDefault(); const d = formData(e.target);
            const r = await run(() => post('/time-entries', { ...d, lead_id: +id, organization_id: l.organization_id || null, is_recurring_custom: d.is_recurring_custom === '1' }), 'Time logged.'); if (r) route(); };
    }

    // ── Calculator ───────────────────────────────────────────────────────────
    let calcState = null;
    async function calculator() {
        const q = query();
        let base = {}; let proposalId = q.proposal || null; let leadId = q.lead || '';
        if (proposalId) { const { data } = await api('/proposals/' + proposalId); base = data.internal.calculator_snapshot?.input || {}; leadId = data.lead_id; }
        const s = base.subscription || {}; const b = (base.bundles || [])[0] || {}; const ct = base.credit_terms || {};
        const sc = (k) => base.ai?.scenarios?.[k]?.application_review ?? '';
        const dec = (minor) => minor === null || minor === undefined ? '' : (minor / 100).toFixed(2);
        view.innerHTML = `<div class="cc-card"><h5>${proposalId ? 'Edit proposal #' + esc(proposalId) + ' (an approved one becomes a new version)' : 'Pricing calculator'}</h5>
        <div class="cc-sub mb-2">Recommendations only — you decide the prices. Amounts in USD. Costs, factors and margins are internal and never shown to customers.</div>
        <form id="cf"><div class="cc-grid">
            ${field('lead_id', 'Lead id (needed to save)', leadId, 'number')}${select('billing_period', 'Billing period', ['monthly', 'quarterly', 'annual'], base.billing_period || 'monthly')}
            ${field('pilot_start', 'Pilot start', base.pilot_start || '', 'date')}${field('pilot_end', 'Pilot end', base.pilot_end || '', 'date')}
            ${field('impl_hours', 'Implementation hours (role:hours, comma separated)', (base.implementation?.hours || [{ role: 'implementation', hours: '' }]).map((h) => h.role + ':' + h.hours).join(', '))}
            ${field('impl_fee', 'Implementation fee (USD, your price)', dec(base.implementation_fee_minor))}
            ${field('sub_price', 'Subscription per month (USD, normal)', dec(s.proposed_minor))}${field('sub_pilot', 'Pilot price per month (USD, optional)', dec(s.pilot_minor))}
            ${field('discount_expiry_date', 'Pilot price expiry (exact date)', s.discount_expiry_date || '', 'date')}${field('included_credits', 'Included credits per period', s.included_credits || '')}
            ${field('support_hours', 'Support hours/month (role:hours)', (s.support_hours_per_month || []).map((h) => h.role + ':' + h.hours).join(', '))}
            ${field('drivers', 'Customer drivers (applications,documents,users,programs)', s.drivers ? [s.drivers.applications, s.drivers.documents, s.drivers.users, s.drivers.programs].join(',') : '')}
            ${field('bundle_credits', 'Bundle: credits', b.credits || '')}${field('bundle_factor', 'Bundle factor (2.00 standard; 1.75–2.00 volume)', b.factor || '2.00')}${field('bundle_days', 'Bundle validity days', b.validity_days || '')}
            ${select('control_mode', 'Control when credits run out', [['', '— choose —'], ['admin_approval', 'Administrator approval (recommended)'], ['hard_stop', 'Hard stop'], ['capped_payg', 'Capped pay-as-you-go']], base.control_mode || '')}
            ${field('cap', 'Monthly PAYG cap (USD)', dec(base.monthly_cap_minor))}
            ${select('usage_period', 'Credit usage period', ['monthly', 'quarterly', 'annual'], ct.usage_period || 'monthly')}${field('validity_days', 'Credit validity days', ct.validity_days || '', 'number')}
            ${select('rollover', 'Rollover', [['0', 'No'], ['1', 'Yes, once']], ct.rollover ? '1' : '0')}
            ${field('n_reviews', 'Scenario normal: reviews', sc('normal'), 'number')}${field('h_reviews', 'Scenario high: reviews', sc('high'), 'number')}${field('x_reviews', 'Scenario exceptional: reviews', sc('exceptional'), 'number')}
            ${field('prepaid_factor', 'Prepaid factor override (blank = policy)', base.prepaid_factor || '')}${field('payg_factor', 'PAYG factor override (blank = policy)', base.payg_factor || '')}
            ${area('custom', 'Custom development lines "description | USD" (one per line, priced separately)', (base.custom_development || []).map((c) => c.description + ' | ' + dec(c.price_minor)).join('\n'))}
            ${area('integrations', 'Integration lines "description | USD"', (base.integrations || []).map((c) => c.description + ' | ' + dec(c.price_minor)).join('\n'))}
            ${area('concessions', 'Concessions "violation_code | reason | expires YYYY-MM-DD | strategic reason (optional)"', (base.concessions || []).map((c) => [c.violation_code, c.reason, c.expires_at, c.strategic_reason || ''].join(' | ')).join('\n'))}
            ${area('pilot_scope', 'Customer text: pilot scope', base.content?.pilot_scope || '')}${area('renewal_method', 'Customer text: renewal method', base.content?.renewal_method || '')}
            ${field('commitment', 'Binding usage commitment (for volume pricing), e.g. 12000 credits/year', base.commitment?.text || '')}
            ${field('cc', 'Worked example: cost components direct,ocr,retries,billing (optional)', base.cost_components ? Object.values(base.cost_components).join(',') : '')}
        </div><div class="mt-3"><button class="btn btn-sm btn-primary" data-act="run">Calculate</button>
            <button class="btn btn-sm btn-success ml-2" data-act="save">${proposalId ? 'Save changes' : 'Save as proposal draft'}</button></div></form></div><div id="cr"></div>`;
        const form = document.getElementById('cf');
        const pairs = (v) => (v || '').split(',').map((x) => x.trim()).filter(Boolean).map((x) => { const [role, hours] = x.split(':'); return { role: (role || '').trim(), hours: (hours || '0').trim() }; });
        const priced = (v) => (v || '').split('\n').map((x) => x.trim()).filter(Boolean).map((x) => { const [d, p] = x.split('|'); return { description: (d || '').trim(), price_minor: toMinor((p || '0').trim()) }; });
        const input = () => { const d = formData(form); const dr = (d.drivers || '').split(',');
            const scen = {}; [['normal', d.n_reviews], ['high', d.h_reviews], ['exceptional', d.x_reviews]].forEach(([k, v]) => { if (v) scen[k] = { application_review: +v }; });
            const cc = (d.cc || '').split(',').map((x) => x.trim()).filter(Boolean);
            const out = { lead_id: d.lead_id ? +d.lead_id : undefined, currency: 'USD', billing_period: d.billing_period, pilot_start: d.pilot_start || null, pilot_end: d.pilot_end || null,
                implementation: { hours: pairs(d.impl_hours).filter((h) => +h.hours > 0) }, implementation_fee_minor: toMinor(d.impl_fee),
                subscription: { proposed_minor: toMinor(d.sub_price), pilot_minor: toMinor(d.sub_pilot), discount_expiry_date: d.discount_expiry_date || null, pilot_start: d.pilot_start || null,
                    included_credits: d.included_credits || '0', support_hours_per_month: pairs(d.support_hours), drivers: dr.length === 4 ? { applications: +dr[0] || 0, documents: +dr[1] || 0, users: +dr[2] || 0, programs: +dr[3] || 0 } : {} },
                bundles: d.bundle_credits ? [{ name: d.bundle_credits + ' credits', credits: d.bundle_credits, factor: d.bundle_factor || '2.00', validity_days: d.bundle_days ? +d.bundle_days : null }] : [],
                control_mode: d.control_mode || null, monthly_cap_minor: toMinor(d.cap), credit_terms: { usage_period: d.usage_period, validity_days: d.validity_days ? +d.validity_days : null, rollover: d.rollover === '1' },
                ai: { scenarios: scen }, custom_development: priced(d.custom), integrations: priced(d.integrations),
                concessions: (d.concessions || '').split('\n').map((x) => x.trim()).filter(Boolean).map((x) => { const [code, reason, exp, strat] = x.split('|').map((y) => (y || '').trim()); return { violation_code: code, reason, expires_at: exp || null, strategic_reason: strat || null }; }),
                content: { pilot_scope: d.pilot_scope || undefined, renewal_method: d.renewal_method || undefined }, commitment: d.commitment ? { text: d.commitment } : null };
            if (d.prepaid_factor) out.prepaid_factor = d.prepaid_factor; if (d.payg_factor) out.payg_factor = d.payg_factor;
            if (cc.length === 4) out.cost_components = { direct_provider: cc[0], ocr_document_tools: cc[1], retries_storage_monitoring: cc[2], billing_support: cc[3] };
            return out; };
        form.onclick = async (e) => {
            const act = e.target.dataset.act; if (!act) return; e.preventDefault();
            if (act === 'run') { const r = await run(() => post('/calculator/run', input())); if (r) renderCalc(r.data); }
            if (act === 'save') {
                const r = await run(() => proposalId ? post('/proposals/' + proposalId, input(), 'PATCH') : post('/proposals', input()), (x) => x.message);
                if (r) location.hash = '#/proposals/' + r.data.id;
            }
        };
    }
    function renderCalc(o) {
        const u = o.unit_economics; const im = o.implementation; const sb = o.subscription;
        document.getElementById('cr').innerHTML = `
        <div class="cc-card"><h5>Guardrails</h5>${o.violations.length ? '<ul class="mb-0">' + o.violations.map((v) => `<li>${sev(v.severity)} <code>${esc(v.code)}</code> ${esc(v.message)} ${v.severity === 'needs_approval' ? (v.covered ? '<span class="cc-badge cc-success">concession recorded</span>' : '<span class="cc-badge cc-warning">needs concession</span>') : ''}</li>`).join('') + '</ul>' : '<span class="cc-badge cc-success">No violations</span>'}
            ${o.policy.missing.length ? `<div class="alert alert-warning mt-2 mb-0">Policy v${o.policy.version} (${esc(o.policy.status)}) is missing: ${o.policy.missing.map(esc).join(', ')}. Approval is blocked until these are set and approved.</div>` : ''}</div>
        <div class="cc-grid">
            <div class="cc-card"><div class="cc-sub">Prepaid factor</div><div class="cc-kpi">×${esc(o.factors.prepaid)}</div><div class="cc-sub">${esc(o.factors.prepaid_markup_pct)}% markup = ${esc(o.factors.prepaid_margin_pct)}% margin</div></div>
            <div class="cc-card"><div class="cc-sub">PAYG factor</div><div class="cc-kpi">×${esc(o.factors.payg)}</div><div class="cc-sub">${esc(o.factors.payg_markup_pct)}% markup = ${esc(o.factors.payg_margin_pct)}% margin · ${esc(o.credits.payg_price_per_credit)} per credit</div></div>
            <div class="cc-card"><div class="cc-sub">Implementation (recommended)</div><div class="cc-kpi">${money(im.recommended_minor)}</div><div class="cc-sub">cost ${esc(im.cost)} · yours ${money(im.proposed_minor)} (${esc(im.proposed_margin_pct ?? '—')}% margin)</div></div>
            <div class="cc-card"><div class="cc-sub">Subscription floor / month</div><div class="cc-kpi">${money(sb.recommended_floor_minor)}</div><div class="cc-sub">cost base ${esc(sb.cost_base)} (platform ${esc(sb.platform_cost)}, support ${esc(sb.support_cost)}, included AI ${esc(sb.included_credits_ai_cost)}) · yours ${money(sb.proposed_minor)} (${esc(sb.proposed_margin_pct ?? '—')}%)</div></div>
            <div class="cc-card"><div class="cc-sub">First invoice</div><div class="cc-kpi">${money(o.invoices.first_minor)}</div><div class="cc-sub">with one bundle ${money(o.invoices.first_with_one_bundle_minor)} · same usage as PAYG ${money(o.invoices.first_with_equivalent_payg_minor)}</div></div>
        </div>
        ${u ? `<div class="cc-card"><h5>Unit economics (fully loaded AI cost)</h5><div>direct ${micros(u.components_micros.direct_provider)} + OCR/tools ${micros(u.components_micros.ocr_document_tools)} + retries/storage ${micros(u.components_micros.retries_storage_monitoring)} + billing/support ${micros(u.components_micros.billing_support)} = <strong>${esc(u.loaded_cost)}</strong></div>
            <div>Prepaid ${esc(u.prepaid_price)} (profit ${esc(u.prepaid_profit)}, ${esc(u.prepaid_margin_pct)}% margin) · PAYG ${esc(u.payg_price)} (profit ${esc(u.payg_profit)}, ${esc(u.payg_margin_pct)}% margin) · consumes ${esc(u.credits_consumed)} credits</div></div>` : ''}
        <div class="cc-card"><h5>Credit rate lines</h5>${table([['Action', (l) => esc(l.label)], ['Billable', (l) => l.is_billable ? 'yes' : 'no'], ['Reference loaded cost', (l) => micros(l.reference_loaded_cost_micros)], ['Credits / unit', (l) => esc(l.credits_per_unit ?? 'set reference cost')]], o.credits.rate_lines)}</div>
        <div class="cc-card"><h5>Bundles</h5>${table([['Bundle', (x) => esc(x.name)], ['Credits', (x) => esc(x.credits)], ['Factor', (x) => esc(x.factor)], ['Price', (x) => money(x.price_minor)], ['Per credit', (x) => esc(x.price_per_credit)], ['Margin', (x) => esc(x.margin_pct) + '%']], o.bundles, 'No bundle.')}</div>
        <div class="cc-card"><h5>Scenarios</h5>${table([['Scenario', (x) => esc(x[0])], ['Credits needed', (x) => esc(x[1].credits_needed)], ['Overage', (x) => esc(x[1].overage_credits)], ['AI cost (ref.)', (x) => esc(x[1].ai_cost_reference)], ['Revenue', (x) => money(x[1].revenue_minor)], ['Cost', (x) => money(x[1].cost_minor)], ['Margin', (x) => esc(x[1].margin_pct ?? '—') + '%'], ['At exhaustion', (x) => esc(x[1].at_exhaustion)]], Object.entries(o.scenarios), 'Enter scenario volumes.')}</div>`;
    }

    // ── Proposals ────────────────────────────────────────────────────────────
    async function proposals() {
        const q = query(); const r = await api('/proposals?' + new URLSearchParams({ page: q.page || 1, status: q.status || '' }));
        view.innerHTML = `<div class="cc-card">${table([['Number', (p) => `<a href="#/proposals/${p.id}">${esc(p.number)} v${p.version}</a>`], ['Organization', (p) => esc(p.org_name)], ['Status', (p) => badge(p.status)], ['Control', (p) => esc(p.control_mode || '—')], ['Valid until', (p) => esc(p.valid_until || '')], ['Created', (p) => esc((p.created_at || '').slice(0, 10))]], r.data.items, 'No proposals yet. Start from a lead → Open calculator.')}${pager(r.data.pagination, '#/proposals?')}</div>`;
    }
    async function proposalDetail(id) {
        const { data: p } = await api('/proposals/' + id);
        const st = p.status.value; const act = (a, label, cls = 'outline-primary', perm = 'manage') => can(perm) ? `<button class="btn btn-sm btn-${cls} mr-1 mb-1" data-a="${a}">${label}</button>` : '';
        const prev = p.customer_preview.map((s) => `<h6 class="mt-3">${esc(s.title)}</h6>${s.body ? `<p class="small">${esc(s.body)}</p>` : ''}
            ${(s.lines || []).map((l) => `<div class="small d-flex justify-content-between"><span>${esc(l.description)}</span><span>${esc(l.normal_price?.display)}${l.pilot_price ? ` → pilot ${esc(l.pilot_price.display)} until ${esc(l.pilot_price_expires_at)}` : ''} <span class="text-muted">${esc(l.normal_price?.kes_display || '')}</span></span></div>`).join('')}
            ${(s.items || []).map((i) => `<div class="small"><span class="text-muted">${esc(i.label)}:</span> ${esc(i.value)}</div>`).join('')}`).join('');
        view.innerHTML = `<a href="#/proposals">‹ Proposals</a>
        <div class="cc-card"><div class="d-flex justify-content-between flex-wrap"><div><h4 class="mb-0">${esc(p.number)} v${p.version} · ${esc(p.org_name)}</h4><div class="cc-sub">valid until ${esc(p.valid_until)} · prepared by #${esc(p.prepared_by)} ${p.approved_by ? '· approved by #' + esc(p.approved_by) : ''} ${p.share_url ? `· <a href="${esc(p.share_url)}" target="_blank">customer link</a>` : ''}</div></div><div>${badge(p.status)}</div></div>
        <div class="mt-3">${['draft', 'changes_requested', 'rejected', 'approved', 'sent'].includes(st) ? `<a class="btn btn-sm btn-outline-secondary mr-1 mb-1" href="#/calculator?proposal=${p.id}">Edit${['approved', 'sent'].includes(st) ? ' (new version)' : ''}</a>` : ''}
            ${['draft', 'changes_requested', 'rejected'].includes(st) ? act('submit-for-approval', 'Submit for approval', 'primary') : ''}
            ${st === 'pending_approval' ? act('approve', 'Approve', 'success', 'approve') + act('request-changes', 'Request changes', 'outline-warning', 'approve') + act('reject', 'Reject', 'outline-danger', 'approve') : ''}
            ${['approved', 'sent'].includes(st) ? act('send', st === 'sent' ? 'Resend' : 'Send to customer', 'primary') : ''}${st === 'sent' ? act('accept', 'Record acceptance', 'outline-success') : ''}
            ${st === 'accepted' ? act('contract', 'Create contract', 'success') : ''}<button class="btn btn-sm btn-outline-secondary mb-1" data-a="pdf">PDF</button></div></div>
        <div class="row"><div class="col-lg-6"><div class="cc-card"><h5>Customer preview</h5><div class="cc-sub">Exactly what the customer sees (no costs, factors or margins).</div>${prev}</div></div>
        <div class="col-lg-6"><div class="cc-card"><h5>Internal: guardrails</h5>${(p.internal.violations || []).length ? '<ul>' + p.internal.violations.map((v) => `<li>${sev(v.severity)} <code>${esc(v.code)}</code> ${esc(v.message)}</li>`).join('') + '</ul>' : '<span class="cc-badge cc-success">none</span>'}
            <h6 class="mt-3">Margin snapshot</h6><pre class="cc-json">${esc(JSON.stringify(p.internal.margin_snapshot, null, 2))}</pre>
            <h6>Concessions</h6>${table([['Type', (c) => esc(c.type)], ['Code', (c) => esc(c.violation_code)], ['Reason', (c) => esc(c.reason)], ['Expires', (c) => esc((c.expires_at || '').slice(0, 10))], ['Status', (c) => esc(c.status)]], p.internal.concessions, 'None.')}
            <h6 class="mt-3">Approvals</h6>${table([['Decision', (a) => esc(a.decision || 'open')], ['By', (a) => esc(a.decided_by || '')], ['Comment', (a) => esc(a.comment || '')], ['At', (a) => esc((a.decided_at || '').slice(0, 16))]], p.internal.approvals, 'None.')}
            <h6 class="mt-3">Versions</h6>${p.versions.map((v) => `<a class="mr-2" href="#/proposals/${v.id}">v${v.version} (${esc(v.status)})</a>`).join('')}</div></div></div>`;
        view.querySelectorAll('[data-a]').forEach((b) => b.onclick = async () => {
            const a = b.dataset.a;
            if (a === 'pdf') { const r = await run(() => api('/proposals/' + id + '/pdf')); if (r) window.open(r.data.url, '_blank'); return; }
            if (a === 'contract') { const start = prompt('Start date (YYYY-MM-DD):', new Date().toISOString().slice(0, 10)); if (!start) return;
                const r = await run(() => post('/contracts', { proposal_id: +id, start_date: start }), 'Contract created.'); if (r) location.hash = '#/contracts/' + r.data.id; return; }
            let body = {};
            if (['reject', 'request-changes'].includes(a)) { const c = prompt('Comment for the preparer (required):'); if (!c) return; body.comment = c; }
            if (a === 'approve') body.comment = prompt('Approval comment (optional):') || null;
            if (a === 'accept') { const n = prompt('Name of the person who accepted:'); if (!n) return; body = { name: n, title: prompt('Their title (optional):') || null }; }
            const r = await run(() => post('/proposals/' + id + '/' + a, body), (x) => x.message); if (r) route();
        });
    }

    // ── Approvals & concessions ─────────────────────────────────────────────
    async function approvals() {
        const r = await api('/approvals');
        view.innerHTML = `<div class="cc-card"><div class="cc-sub mb-2">Four-eyes: you cannot decide what you requested. ${can('approve') ? '' : '<strong>You need the approve permission to decide.</strong>'}</div>${table([['Type', (a) => esc(a.subject_type)], ['Subject', (a) => a.subject_type === 'proposal' ? `<a href="#/proposals/${a.subject_id}">${esc(a.subject?.number || '')} v${esc(a.subject?.version || '')}</a>` : `#${esc(a.subject_id)} ${a.subject?.version ? 'v' + esc(a.subject.version) : ''} <code class="small">${esc(a.subject?.payload ? JSON.stringify(a.subject.payload) : '')}</code>`],
            ['Requested by', (a) => '#' + esc(a.requested_by)], ['Requested', (a) => esc((a.created_at || '').slice(0, 16))],
            ['Decide', (a) => a.subject_type === 'proposal' ? `<a href="#/proposals/${a.subject_id}">Open</a>` : (can('approve') ? `<button class="btn btn-sm btn-success mr-1" data-d="approved" data-id="${a.id}">Approve</button><button class="btn btn-sm btn-outline-danger" data-d="rejected" data-id="${a.id}">Reject</button>` : '')]], r.data.items, 'Nothing awaiting approval.')}</div>`;
        view.querySelectorAll('[data-d]').forEach((b) => b.onclick = async () => { const r = await run(() => post('/approvals/' + b.dataset.id + '/decide', { decision: b.dataset.d, comment: prompt('Comment (optional):') || null }), 'Decision recorded.'); if (r) route(); });
    }
    async function concessions() {
        const r = await api('/concessions');
        view.innerHTML = `<div class="cc-card"><div class="cc-sub mb-2">Every concession below standard: recorded, time-limited, approved by someone else. One negotiation never becomes the new standard.</div>
            ${table([['Subject', (c) => `${esc(c.subject_type)} <a href="#/proposals/${c.subject_id}">#${c.subject_id}</a>`], ['Type', (c) => esc(c.type)], ['Code', (c) => esc(c.violation_code || '')], ['Standard → agreed', (c) => esc((c.standard_value || '—') + ' → ' + (c.agreed_value || '—'))],
            ['Reason', (c) => esc(c.reason) + (c.strategic_reason ? `<div class="cc-sub">Strategic: ${esc(c.strategic_reason)}</div>` : '')], ['Expires', (c) => esc((c.expires_at || '').slice(0, 10))], ['Status', (c) => esc(c.status)], ['Approved by', (c) => esc(c.approved_by || '')]], r.data.items, 'No concessions recorded.')}${pager(r.data.pagination, '#/concessions?')}</div>`;
    }

    // ── Contracts ────────────────────────────────────────────────────────────
    async function contracts() {
        const r = await api('/contracts');
        view.innerHTML = `<div class="cc-card">${table([['#', (c) => `<a href="#/contracts/${c.id}">${c.id}</a>`], ['Organization', (c) => esc(c.organization_name || c.organization_id || 'not linked yet')], ['Status', (c) => badge(c.status)], ['Start → end', (c) => esc(c.start_date + ' → ' + (c.end_date || ''))],
            ['Subscription', (c) => money(c.subscription_minor) + (c.pilot_subscription_minor !== null ? `<div class="cc-sub">pilot ${money(c.pilot_subscription_minor)} until ${esc(c.discount_expiry_date)}</div>` : '')], ['Control', (c) => esc(c.control_mode || '—')], ['Review due', (c) => esc(c.review_due_at || '')]], r.data.items, 'No contracts yet. Create one from an accepted proposal.')}${pager(r.data.pagination, '#/contracts?')}</div>`;
    }
    async function contractDetail(id) {
        const { data: c } = await api('/contracts/' + id); const d = c.detail; const st = c.status.value;
        const ledger = (await api('/contracts/' + id + '/ledger')).data;
        view.innerHTML = `<a href="#/contracts">‹ Contracts</a>
        <div class="cc-card"><div class="d-flex justify-content-between flex-wrap"><div><h4 class="mb-0">Contract #${c.id} · ${esc(c.organization_name || '')}</h4><div class="cc-sub">proposal #${esc(c.proposal_id)} · policy v${esc(c.policy_version)} · rate card v${esc(c.rate_card_version)} · ${esc(d.billing_period)}</div></div><div>${badge(c.status)}</div></div>
        <div class="mt-2">${st === 'pending' ? '<button class="btn btn-sm btn-success mr-1" data-a="launch">Launch</button>' : ''}${st === 'active' ? '<button class="btn btn-sm btn-outline-warning mr-1" data-a="suspend">Suspend</button>' : ''}${st === 'suspended' ? '<button class="btn btn-sm btn-outline-success mr-1" data-a="resume">Resume</button>' : ''}
            ${st !== 'ended' ? '<button class="btn btn-sm btn-outline-danger mr-1" data-a="end">End</button>' : ''}<button class="btn btn-sm btn-outline-primary mr-1" data-a="review">Pilot review report</button><button class="btn btn-sm btn-outline-primary" data-a="renewal">Draft renewal</button></div></div>
        <div class="row"><div class="col-lg-6"><div class="cc-card"><h5>Launch checklist</h5>${c.checklist.map((i) => `<div>${i.ok ? '✅' : '⬜'} ${esc(i.label)}</div>`).join('')}
            ${customerInfo(c.customer)}
            <form id="ce" class="cc-grid mt-3">${st === 'pending' ? orgPicker('Organization', c.organization_id ? { id: c.organization_id, name: c.organization_name } : c.customer?.organization) : ''}${field('billing_email', 'Billing email', d.billing_email || '')}${select('control_mode', 'Control', ['admin_approval', 'hard_stop', 'capped_payg'], d.control_mode)}
            ${field('cap', 'Monthly PAYG cap (USD)', d.monthly_cap_minor ? (d.monthly_cap_minor / 100).toFixed(2) : '')}${field('validity_days', 'Credit validity days', d.credit_terms?.validity_days || '', 'number')}
            ${select('rollover', 'Rollover', [['0', 'No'], ['1', 'Yes']], d.credit_terms?.rollover ? '1' : '0')}${field('end_date', 'End date', (d.end_date || '').slice(0, 10), 'date')}<div><button class="btn btn-sm btn-primary mt-3">Save</button></div></form></div>
            <div class="cc-card"><h5>Credits</h5><div class="cc-grid"><div><div class="cc-sub">Available</div><div class="cc-kpi">${esc(c.balance.available)}</div></div><div><div class="cc-sub">Reserved</div><div class="cc-kpi">${esc(c.balance.reserved)}</div></div>
                <div><div class="cc-sub">This period used</div><div class="cc-kpi">${esc(c.usage?.percent ?? '—')}%</div></div><div><div class="cc-sub">PAYG credits (month)</div><div class="cc-kpi">${esc(c.balance.payg_credits)}</div></div></div>
            ${table([['Source', (a) => esc(a.source)], ['Total', (a) => esc(a.credits_total)], ['Remaining', (a) => esc(a.credits_remaining)], ['Expires', (a) => esc((a.expires_at || '').slice(0, 10))]], d.allotments || c.detail.allotments, 'No allotments.')}
            <form id="ca" class="cc-grid mt-2">${select('source', 'Manual credits (needs a second approver)', ['goodwill', 'adjustment'])}${field('credits', 'Credits (adjustment may be negative)')}${field('expires_at', 'Expires', '', 'date')}${field('reason', 'Reason (required)')}<div><button class="btn btn-sm btn-outline-primary mt-3">Request</button></div></form></div></div>
        <div class="col-lg-6"><div class="cc-card"><h5>Ledger (append-only)</h5>${table([['When', (e) => esc((e.created_at || '').slice(0, 16))], ['Type', (e) => esc(e.entry_type)], ['Credits', (e) => esc(e.credits)], ['Balance after', (e) => esc(e.balance_after)], ['Key', (e) => `<code class="small">${esc(e.idempotency_key)}</code>`]], ledger.items, 'No entries.')}</div>
            <div class="cc-card" id="cpr"><h5>Pilot review</h5>${c.pilot_review ? `<div class="cc-sub">due ${esc((c.pilot_review.due_at || '').slice(0, 10))} · ${esc(c.pilot_review.status)}</div>` : '<div class="cc-sub">Created at launch.</div>'}</div></div></div>`;
        bindOrgPicker(); bindInvite();
        document.getElementById('ce').onsubmit = async (e) => { e.preventDefault(); const f = formData(e.target);
            if (f.organization && !orgId(f.organization)) { flash('Choose the organization from the list.', 'danger'); return; }
            const r = await run(() => post('/contracts/' + id, { ...(st === 'pending' ? { organization_id: orgId(f.organization) } : {}), billing_email: f.billing_email || null, control_mode: f.control_mode, monthly_cap_minor: toMinor(f.cap), end_date: f.end_date || null, credit_terms: { validity_days: f.validity_days ? +f.validity_days : null, rollover: f.rollover === '1' } }, 'PATCH'), 'Contract saved.'); if (r) route(); };
        document.getElementById('ca').onsubmit = async (e) => { e.preventDefault(); const f = formData(e.target); await run(() => post('/contracts/' + id + '/credits/adjust', { ...f, expires_at: f.expires_at || null }), (x) => x.message); };
        view.querySelectorAll('[data-a]').forEach((b) => b.onclick = async () => {
            const a = b.dataset.a;
            if (a === 'review') { const r = await run(() => api('/contracts/' + id + '/pilot-review')); if (r) document.getElementById('cpr').innerHTML = `<h5>Pilot review report</h5><pre class="cc-json">${esc(JSON.stringify(r.data, null, 2))}</pre>
                <form id="cpc"><textarea class="form-control form-control-sm" name="outcome_notes" placeholder="Outcome notes (required)"></textarea><button class="btn btn-sm btn-primary mt-2">Complete review</button></form>`;
                const f = document.getElementById('cpc'); if (f) f.onsubmit = async (e) => { e.preventDefault(); await run(() => post('/contracts/' + id + '/pilot-review/complete', formData(f)), 'Review completed.'); }; return; }
            if (a === 'renewal') { const r = await run(() => post('/contracts/' + id + '/renewal-draft'), (x) => x.message); if (r) location.hash = '#/proposals/' + r.data.proposal_id; return; }
            if (a !== 'launch' && !confirm('Are you sure you want to ' + a + ' this contract?')) return;
            const r = await run(() => post('/contracts/' + id + '/' + a), (x) => x.message); if (r) route();
        });
    }

    // ── Costing ──────────────────────────────────────────────────────────────
    const COSTING = {
        'cost-items': { title: 'Platform cost items (monthly)', cols: [['Category', (x) => esc(x.category)], ['Name', (x) => esc(x.name)], ['Monthly', (x) => esc(x.monthly_amount)], ['Driver', (x) => esc(x.allocation_driver)], ['From', (x) => esc((x.effective_from || '').slice(0, 10))], ['To', (x) => esc((x.effective_to || '').slice(0, 10))]],
            form: () => select('category', 'Category', ['hosting', 'database', 'storage', 'monitoring', 'backup', 'security', 'communications', 'other']) + field('name', 'Name') + field('monthly_amount', 'Monthly amount (USD)') + select('allocation_driver', 'Allocation driver', ['applications', 'documents', 'storage_gb', 'users', 'programs', 'equal', 'fixed']) + field('effective_from', 'Effective from', '', 'date') + field('effective_to', 'Effective to', '', 'date') },
        'staff-rates': { title: 'Staff cost rates', cols: [['Role', (x) => esc(x.role)], ['Hourly cost', (x) => esc(x.hourly_cost)], ['From', (x) => esc((x.effective_from || '').slice(0, 10))], ['To', (x) => esc((x.effective_to || '').slice(0, 10))]],
            form: () => field('role', 'Role') + field('hourly_cost', 'Hourly cost (USD)') + field('effective_from', 'Effective from', '', 'date') + field('effective_to', 'Effective to', '', 'date') },
        'ai-cost-rates': { title: 'AI provider cost rates (versioned, approved)', approve: true, cols: [['v', (x) => x.version], ['Provider', (x) => esc(x.provider)], ['Model', (x) => esc(x.model)], ['Unit', (x) => esc(x.unit)], ['Cost / 1M units', (x) => esc(x.unit_cost_per_million)], ['Free tier', (x) => x.is_free_tier ? 'yes' : ''], ['Status', (x) => esc(x.status)], ['From', (x) => esc((x.effective_from || '').slice(0, 10))]],
            form: () => field('provider', 'Provider') + field('model', 'Model (* = any)', '*') + select('unit', 'Unit', ['input_token', 'output_token', 'ocr_page', 'document_page', 'request', 'storage_gb_month']) + field('unit_cost_per_million', 'Cost per 1,000,000 units (USD)') + select('is_free_tier', 'Free tier', [['0', 'No'], ['1', 'Yes']]) + field('effective_from', 'Effective from', '', 'date') },
        'allocation-rules': { title: 'Allocation rules (versioned, approved)', approve: true, cols: [['v', (x) => x.version], ['Component', (x) => esc(x.component)], ['Method', (x) => esc(x.method)], ['Value', (x) => esc(x.value)], ['Status', (x) => esc(x.status)], ['From', (x) => esc((x.effective_from || '').slice(0, 10))]],
            form: () => select('component', 'Component', ['retries_storage_monitoring', 'billing_support', 'ocr_document_tools']) + select('method', 'Method', ['pct_of_direct', 'fixed_per_unit', 'per_period']) + field('value', 'Value (% or USD)') + field('effective_from', 'Effective from', '', 'date') },
        'action-types': { title: 'AI action types (reference cost → rate card)', cols: [['Key', (x) => esc(x.key)], ['Label', (x) => esc(x.label)], ['Unit', (x) => esc(x.unit)], ['Billable', (x) => x.is_billable ? 'yes' : 'no'], ['Reference loaded cost / unit', (x) => esc(x.reference_loaded_cost ?? 'not set')], ['', (x) => `<button class="btn btn-sm btn-outline-secondary" data-ref="${x.id}">Set reference cost</button>`]],
            form: () => field('key', 'Key') + field('label', 'Label') + select('unit', 'Unit', ['per_application', 'per_page', 'per_call', 'per_task']) + select('is_billable', 'Billable', [['1', 'Yes'], ['0', 'No']]) + field('reference_loaded_cost', 'Reference loaded cost per unit (USD)') },
    };
    async function costing() {
        const kind = query().kind || 'cost-items'; const k = COSTING[kind]; const r = await api('/costing/' + kind + '?per_page=100');
        view.innerHTML = `<ul class="nav nav-pills mb-3">${Object.keys(COSTING).map((x) => `<li class="nav-item"><a class="nav-link ${x === kind ? 'active' : ''}" href="#/costing?kind=${x}">${esc(COSTING[x].title.split(' (')[0])}</a></li>`).join('')}</ul>
        <div class="cc-card"><h5>${esc(k.title)}</h5>${table(k.cols.concat(k.approve ? [['', (x) => x.status === 'draft' ? `<button class="btn btn-sm btn-outline-primary" data-req="${x.id}">Request approval</button>` : '']] : []), r.data.items, 'Nothing configured yet.')}</div>
        ${can('finance') ? `<div class="cc-card"><h6>Add</h6><form id="kf" class="cc-grid">${k.form()}<div><button class="btn btn-sm btn-primary mt-3">Save</button></div></form></div>` : '<div class="alert alert-info">Changes need the finance permission.</div>'}`;
        const f = document.getElementById('kf'); if (f) f.onsubmit = async (e) => { e.preventDefault(); const d = formData(f); ['is_free_tier', 'is_billable'].forEach((b) => { if (b in d) d[b] = d[b] === '1'; }); Object.keys(d).forEach((x) => { if (d[x] === '') d[x] = null; });
            const res = await run(() => post('/costing/' + kind, d), 'Saved.'); if (res) route(); };
        view.querySelectorAll('[data-req]').forEach((b) => b.onclick = async () => { const res = await run(() => post('/costing/' + kind + '/' + b.dataset.req + '/request-approval'), 'Approval requested.'); if (res) route(); });
        view.querySelectorAll('[data-ref]').forEach((b) => b.onclick = async () => { const v = prompt('Reference loaded cost per unit (USD, paid-provider equivalent):'); if (!v) return; const res = await run(() => post('/costing/action-types/' + b.dataset.ref, { reference_loaded_cost: v }, 'PATCH'), 'Saved.'); if (res) route(); });
    }

    // ── Policy & rate cards ─────────────────────────────────────────────────
    async function policy() {
        const [pol, cards] = await Promise.all([api('/policies'), api('/rate-cards')]);
        const draft = pol.data.find((p) => p.status === 'draft');
        const pf = (p) => `${field('prepaid_factor', 'Prepaid factor', p?.prepaid_factor ?? '2.0000')}${field('payg_factor', 'PAYG factor', p?.payg_factor ?? '2.2500')}${field('volume_factor_min', 'Volume factor min', p?.volume_factor_min ?? '1.7500')}${field('volume_factor_max', 'Volume factor max', p?.volume_factor_max ?? '2.0000')}
            ${field('credit_value', 'Credit value (USD)', p?.credit_value ?? '1.0000')}${field('min_subscription_usd', 'Minimum subscription per month (USD)', p?.min_subscription_minor?.USD !== undefined ? (p.min_subscription_minor.USD / 100).toFixed(2) : '')}
            ${field('min_gross_margin_pct', 'Minimum gross margin %', p?.min_gross_margin_pct ?? '')}${field('impl_target_margin_pct', 'Implementation target margin %', p?.impl_target_margin_pct ?? '')}${field('contingency_pct', 'Contingency %', p?.contingency_pct ?? '')}
            ${field('max_pilot_discount_months', 'Max pilot discount months', p?.max_pilot_discount_months ?? 6, 'number')}${field('default_credit_validity_days', 'Default credit validity days', p?.default_credit_validity_days ?? '', 'number')}
            ${field('reservation_ttl_minutes', 'Reservation TTL (min)', p?.reservation_ttl_minutes ?? 30, 'number')}${field('price_rounding_increment_minor', 'Price rounding increment (cents)', p?.price_rounding_increment_minor ?? 100, 'number')}`;
        view.innerHTML = `<div class="cc-card"><h5>Pricing policy versions</h5><div class="cc-sub mb-2">No business number is invented: values left empty block proposal approval. A policy needs a second approver.</div>
            ${table([['v', (p) => p.version], ['Status', (p) => esc(p.status)], ['Factors', (p) => `×${esc(p.prepaid_factor)} / ×${esc(p.payg_factor)} · vol ${esc(p.volume_factor_min)}–${esc(p.volume_factor_max)}`], ['Min sub', (p) => p.min_subscription_minor?.USD !== undefined ? money(p.min_subscription_minor.USD) : '—'],
                ['Margins', (p) => `${esc(p.min_gross_margin_pct ?? '—')}% / impl ${esc(p.impl_target_margin_pct ?? '—')}% / cont ${esc(p.contingency_pct ?? '—')}%`], ['Missing', (p) => p.missing.length ? '<span class="cc-badge cc-warning">' + p.missing.map(esc).join(', ') + '</span>' : '✅'],
                ['', (p) => p.status === 'draft' && can('finance') ? `<button class="btn btn-sm btn-outline-primary" data-preq="${p.id}">Request approval</button>` : '']], pol.data)}</div>
        ${can('finance') ? `<div class="cc-card"><h6>${draft ? 'Edit draft v' + draft.version : 'New draft version (copies the newest)'}</h6><form id="pf" class="cc-grid">${pf(draft || pol.data[0])}<div><button class="btn btn-sm btn-primary mt-3">Save draft</button></div></form></div>` : ''}
        <div class="cc-card"><h5>Credit rate cards</h5><div class="cc-sub mb-2">Derived by the calculator from reference loaded costs × prepaid factor ÷ credit value (never from free-tier actual cost).</div>
            ${table([['v', (c) => c.version], ['Status', (c) => esc(c.status)], ['Lines', (c) => c.lines.map((l) => `${esc(l.action_type)}: ${esc(l.credits_per_unit)} cr (ref ${micros(l.reference_loaded_cost_micros)} × ${esc(l.factor_used)})`).join('<br>')],
                ['', (c) => c.status === 'draft' && can('finance') ? `<button class="btn btn-sm btn-outline-primary" data-creq="${c.id}">Request approval</button>` : '']], cards.data, 'No rate card yet.')}
            ${can('finance') ? '<button class="btn btn-sm btn-primary mt-2" id="derive">Derive draft rate card</button>' : ''}</div>`;
        const f = document.getElementById('pf');
        if (f) f.onsubmit = async (e) => { e.preventDefault(); const d = formData(f); const body = {};
            ['prepaid_factor', 'payg_factor', 'volume_factor_min', 'volume_factor_max', 'credit_value'].forEach((k) => body[k] = d[k]);
            ['min_gross_margin_pct', 'impl_target_margin_pct', 'contingency_pct'].forEach((k) => body[k] = d[k] === '' ? null : d[k]);
            ['max_pilot_discount_months', 'reservation_ttl_minutes', 'price_rounding_increment_minor'].forEach((k) => body[k] = +d[k]); body.default_credit_validity_days = d.default_credit_validity_days ? +d.default_credit_validity_days : null;
            body.min_subscription_minor = d.min_subscription_usd ? { USD: toMinor(d.min_subscription_usd) } : null;
            const r = await run(() => draft ? post('/policies/' + draft.id, body, 'PATCH') : post('/policies', body), 'Draft saved.'); if (r) route(); };
        view.querySelectorAll('[data-preq]').forEach((b) => b.onclick = async () => { const r = await run(() => post('/policies/' + b.dataset.preq + '/request-approval'), 'Approval requested.'); if (r) route(); });
        view.querySelectorAll('[data-creq]').forEach((b) => b.onclick = async () => { const r = await run(() => post('/rate-cards/' + b.dataset.creq + '/request-approval'), 'Approval requested.'); if (r) route(); });
        const dv = document.getElementById('derive'); if (dv) dv.onclick = async () => { const r = await run(() => post('/rate-cards/derive'), 'Draft rate card derived.'); if (r) route(); };
    }

    // ── Billing ──────────────────────────────────────────────────────────────
    async function billing() {
        const q = query(); const [inv, pay, fx] = await Promise.all([api('/invoices?' + new URLSearchParams({ page: q.page || 1, status: q.status || '' })), api('/payments'), api('/fx-rates')]);
        view.innerHTML = `<div class="cc-card"><h5>Invoices</h5>${table([['Number', (i) => `<a href="#/billing/${i.id}">${esc(i.number || 'draft #' + i.id)}</a>`], ['Org', (i) => esc(i.organization_id)], ['Kind', (i) => esc(i.kind)], ['Status', (i) => badge(i.status)], ['Total', (i) => esc(i.total.display) + `<div class="cc-sub">${esc(i.total.kes_display || '')}</div>`], ['Due', (i) => esc(i.due_date || '')], ['Balance', (i) => esc(i.balance_due.display)]], inv.data.items, 'No invoices yet.')}${pager(inv.data.pagination, '#/billing?')}</div>
        <div class="cc-card"><h5>Payments</h5>${table([['When', (p) => esc((p.created_at || '').slice(0, 16))], ['Invoice', (p) => esc(p.invoice_number || p.invoice_id)], ['Method', (p) => esc(p.method?.label)], ['Amount', (p) => esc(p.amount.display) + (p.amount_kes ? ` <span class="cc-sub">(KES ${esc(p.amount_kes)})</span>` : '')], ['Status', (p) => badge(p.status)], ['Reference', (p) => esc(p.reference || '')]], pay.data.items, 'No payments yet.')}</div>
        <div class="cc-card"><h5>FX (KES per USD)</h5>${table([['Rate', (r) => esc(r.rate)], ['Source', (r) => esc(r.source)], ['Effective', (r) => esc((r.effective_at || '').slice(0, 16))]], fx.data, 'No rate yet.')}
            ${can('finance') ? '<form id="fxf" class="form-inline mt-2"><input class="form-control form-control-sm mr-2" name="rate" placeholder="e.g. 129.50"><button class="btn btn-sm btn-outline-primary">Store manual rate</button></form>' : ''}</div>`;
        const f = document.getElementById('fxf'); if (f) f.onsubmit = async (e) => { e.preventDefault(); const r = await run(() => post('/fx-rates', formData(f)), 'Rate stored.'); if (r) route(); };
    }
    async function invoiceDetail(id) {
        const { data: i } = await api('/invoices/' + id);
        view.innerHTML = `<a href="#/billing">‹ Invoices</a><div class="cc-card"><div class="d-flex justify-content-between"><h4>${esc(i.number || 'Draft')}</h4>${badge(i.status)}</div>
            <div class="cc-sub">issued ${esc(i.issue_date || '—')} · due ${esc(i.due_date || '—')} · period ${esc(i.period_start || '')} – ${esc(i.period_end || '')} · FX ${esc(i.fx?.rate || '—')}</div>
            ${table([['Description', (l) => esc(l.description)], ['Qty', (l) => esc(l.quantity)], ['Unit', (l) => esc(l.unit_price.display)], ['Amount', (l) => esc(l.amount.display) + `<div class="cc-sub">${esc(l.amount.kes_display || '')}</div>`]], i.lines)}
            <div class="text-right mt-2"><strong>Total ${esc(i.total.display)}</strong> <span class="text-muted">${esc(i.total.kes_display || '')}</span><div>Paid ${esc(i.amount_paid.display)} · Balance ${esc(i.balance_due.display)}</div></div>
            <div class="mt-2"><button class="btn btn-sm btn-outline-secondary mr-1" data-a="pdf">PDF</button>${can('finance') && i.status.value === 'draft' ? '<button class="btn btn-sm btn-primary mr-1" data-a="issue">Issue</button>' : ''}${can('finance') && !['paid', 'void'].includes(i.status.value) ? '<button class="btn btn-sm btn-outline-danger" data-a="void">Void</button>' : ''}</div></div>
        <div class="cc-card"><h5>Payments</h5>${table([['When', (p) => esc((p.created_at || '').slice(0, 16))], ['Method', (p) => esc(p.method?.label)], ['Amount', (p) => esc(p.amount.display)], ['Status', (p) => badge(p.status)], ['Reference', (p) => esc(p.reference || '')]], i.payments, 'No payments.')}
            ${can('finance') && i.can_pay ? `<form id="rp" class="cc-grid mt-2">${field('amount', 'Amount (USD)', (i.balance_due.amount_minor / 100).toFixed(2))}${select('method', 'Method', ['bank', 'manual', 'mpesa'])}${field('reference', 'Reference')}${field('received_at', 'Received', new Date().toISOString().slice(0, 10), 'date')}<div><button class="btn btn-sm btn-primary mt-3">Record payment</button></div></form>` : ''}</div>`;
        view.querySelectorAll('[data-a]').forEach((b) => b.onclick = async () => { const a = b.dataset.a;
            if (a === 'pdf') { const r = await run(() => api('/invoices/' + id + '/pdf')); if (r) window.open(r.data.url, '_blank'); return; }
            const body = a === 'void' ? { reason: prompt('Reason for voiding (required):') } : {}; if (a === 'void' && !body.reason) return;
            const r = await run(() => post('/invoices/' + id + '/' + a, body), (x) => x.message); if (r) route(); });
        const f = document.getElementById('rp'); if (f) f.onsubmit = async (e) => { e.preventDefault(); const d = formData(f); const r = await run(() => post('/invoices/' + id + '/payments', { amount_minor: toMinor(d.amount), method: d.method, reference: d.reference || null, received_at: d.received_at }), 'Payment recorded.'); if (r) route(); };
    }

    // ── Reports ──────────────────────────────────────────────────────────────
    async function reports() {
        const q = query(); const g = q.group_by || 'customer'; const range = new URLSearchParams({ from: q.from || '', to: q.to || '' });
        const [m, uc, ft, cr] = await Promise.all([api('/reports/margin?group_by=' + g + '&' + range), api('/reports/usage-classes?' + range), api('/reports/free-tier?' + range), api('/reports/credits?' + range)]);
        view.innerHTML = `<div class="cc-card"><form id="rf" class="form-inline">${['customer', 'program', 'action'].map((x) => `<a class="btn btn-sm ${x === g ? 'btn-primary' : 'btn-outline-primary'} mr-1" href="#/reports?group_by=${x}&${range}">${x}</a>`).join('')}
            <input type="date" class="form-control form-control-sm ml-3 mr-1" name="from" value="${esc(q.from || '')}"><input type="date" class="form-control form-control-sm mr-1" name="to" value="${esc(q.to || '')}"><button class="btn btn-sm btn-outline-secondary">Apply</button>
            <a class="btn btn-sm btn-outline-secondary ml-auto" href="${API}/reports/margin?export=csv&group_by=${g}&${range}">Margin CSV</a><a class="btn btn-sm btn-outline-success ml-1" href="${API}/reports/evidence?export=csv">Evidence pack CSV</a></form></div>
        <div class="cc-card"><h5>Cost, revenue and margin by ${esc(g)}</h5><div class="alert alert-light small">${esc(m.data.note)}</div>${table([['Name', (r) => esc(r.name)], ['Events', (r) => r.events], ['Loaded cost', (r) => micros(r.loaded_cost_micros)], ['Direct cost', (r) => micros(r.direct_cost_micros)], ['Credits', (r) => esc(r.credits_charged)], ['Credit revenue', (r) => money(r.credit_revenue_minor)], ['Revenue', (r) => money(r.revenue_minor)], ['AI margin', (r) => esc(r.ai_margin_pct ?? '—') + '%'], ['Free tier', (r) => r.free_tier_flag ? '<span class="cc-badge cc-warning">free tier</span>' : '']], m.data.rows, 'No usage in this range.')}</div>
        <div class="cc-card"><h5>Customer usage vs retries / failures / internal tests</h5>${table([['Class', (r) => esc(r.usage_class)], ['Action', (r) => esc(r.action_type)], ['Events', (r) => r.events], ['Loaded cost', (r) => micros(r.loaded_cost_micros)], ['Credits charged', (r) => esc(r.credits_charged)]], uc.data, 'No usage.')}</div>
        <div class="cc-card"><h5>Free-tier cost</h5>${table([['Provider', (r) => esc(r.provider || 'local')], ['Model', (r) => esc(r.model || '')], ['Free tier', (r) => r.free_tier ? 'yes' : 'no'], ['Events', (r) => r.events], ['Tokens in/out', (r) => r.tokens_in + ' / ' + r.tokens_out], ['Direct cost', (r) => micros(r.direct_cost_micros)]], ft.data.rows, 'No usage.')}</div>
        <div class="cc-card"><h5>Credits sold vs consumed</h5>${table([['Source', (r) => esc(r.source)], ['Credits', (r) => esc(r.credits)], ['Price', (r) => money(r.price_minor)]], cr.data.allotted, 'No allotments.')}<div class="mt-2">Consumed ${esc(cr.data.consumed)} · of which PAYG ${esc(cr.data.payg)}</div></div>`;
        document.getElementById('rf').onsubmit = (e) => { e.preventDefault(); const d = formData(e.target); location.hash = '#/reports?' + new URLSearchParams({ group_by: g, ...d }); };
    }

    // ── Health & audit ───────────────────────────────────────────────────────
    async function health() {
        const [h, a] = await Promise.all([api('/health'), api('/audit')]);
        view.innerHTML = `<div class="cc-grid"><div class="cc-card"><div class="cc-sub">Module</div><div class="cc-kpi">${h.data.flags.enabled ? 'on' : 'off'}</div></div><div class="cc-card"><div class="cc-sub">Metering</div><div class="cc-kpi">${h.data.flags.metering ? 'on' : 'off'}</div></div>
            <div class="cc-card"><div class="cc-sub">Enforcement</div><div class="cc-kpi">${esc(h.data.flags.enforcement)}</div></div><div class="cc-card"><div class="cc-sub">Open metering failures</div><div class="cc-kpi">${h.data.open_failures}</div></div><div class="cc-card"><div class="cc-sub">Last usage event</div><div class="cc-kpi" style="font-size:14px">${esc(h.data.last_event_at || '—')}</div></div></div>
        <div class="cc-card"><h5>Ledger reconciliation</h5>${h.data.drift.length ? '<pre class="cc-json">' + esc(JSON.stringify(h.data.drift, null, 2)) + '</pre>' : '<span class="cc-badge cc-success">Balances agree with the ledger</span>'} ${can('finance') ? '<button class="btn btn-sm btn-outline-primary ml-2" id="rec">Reconcile now</button>' : ''}</div>
        <div class="cc-card"><h5>Metering failures (retried automatically)</h5>${table([['#', (f) => f.id], ['Key', (f) => `<code class="small">${esc(f.idempotency_key)}</code>`], ['Error', (f) => esc(f.error)], ['Attempts', (f) => f.attempts], ['At', (f) => esc((f.created_at || '').slice(0, 16))]], h.data.failures, 'No failures.')}</div>
        <div class="cc-card"><h5>Audit log (append-only)</h5>${table([['When', (x) => esc((x.created_at || '').slice(0, 16))], ['Actor', (x) => esc(x.actor_type + ' #' + (x.actor_id ?? ''))], ['Action', (x) => esc(x.action)], ['Subject', (x) => esc((x.subject_type || '') + ' #' + (x.subject_id ?? ''))], ['IP', (x) => esc(x.ip || '')]], a.data.items, 'Nothing audited yet.')}</div>`;
        const r = document.getElementById('rec'); if (r) r.onclick = async () => { const x = await run(() => post('/credits/reconcile'), (y) => y.message); if (x) route(); };
    }

    // ── boot ─────────────────────────────────────────────────────────────────
    (async () => {
        try { me = (await api('/me')).data; document.getElementById('cc-me').textContent = me.name + ' · ' + (me.permissions.join(', ') || 'no commercial permission') + ' · enforcement ' + me.flags.enforcement; }
        catch (e) { view.innerHTML = errorBox(e); return; }
        if (!location.hash) location.hash = '#/leads'; else route();
    })();
})();
</script>
@endsection
