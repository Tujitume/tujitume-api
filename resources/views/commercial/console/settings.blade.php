@verbatim
    // ── Pricing settings: the few numbers every price comes from ──────────────
    routes.settings = async () => {
        const { data: s } = await api('/pricing-settings'); const v = s.values; const edit = can('finance');
        const n = (name, label, value, hint) => field(name, label, value ?? '', { hint, attrs: 'inputmode="decimal" required ' + (edit ? '' : 'disabled') });
        view.innerHTML = `${s.missing.length ? `<div class="alert alert-warning"><strong>Still to fill in once:</strong> ${s.missing.map(esc).join(', ')}.</div>` : '<div class="alert alert-success py-2">Everything is set. New prices use these numbers.</div>'}
        <form id="sf"><div class="cc-card"><h5>What our work costs (USD)</h5><div class="cc-grid">
                ${n('implementation_hourly_cost', 'One hour of setup work', v.implementation_hourly_cost)}${n('support_hourly_cost', 'One hour of support', v.support_hourly_cost)}
                ${s.ai_costs.map((a) => field('ai_' + a.key, 'One ' + a.label.toLowerCase(), a.cost ?? '', { hint: 'What it costs us with a paid AI provider.', attrs: 'inputmode="decimal" ' + (edit ? '' : 'disabled') })).join('')}</div></div>
            <div class="cc-card"><h5>How prices are made</h5><div class="cc-grid">
                ${n('contingency_pct', 'Safety margin on costs (%)', v.contingency_pct, 'Added to every cost first.')}${n('impl_target_margin_pct', 'Margin on setup (%)', v.impl_target_margin_pct)}${n('min_gross_margin_pct', 'Lowest margin on a subscription (%)', v.min_gross_margin_pct)}${n('min_subscription', 'Lowest subscription per month (USD)', v.min_subscription)}
                ${n('max_pilot_discount_months', 'Longest pilot price (months)', v.max_pilot_discount_months)}${n('default_credit_validity_days', 'AI credits valid for (days)', v.default_credit_validity_days)}${select('default_control', 'When AI credits run out', CONTROLS, v.default_control, { attrs: edit ? '' : 'disabled' })}${n('fx_rate', 'KES for one USD', v.fx_rate, 'Refreshed every day; a rate entered here is used until then.')}</div>
            ${edit ? '<button class="btn btn-success mt-3">Save and use</button>' : '<div class="cc-sub mt-3">Changes need the finance permission.</div>'}</div></form>
        <div class="cc-card"><h5>What this means</h5>${dl([['One prepaid AI credit', unit(s.factors.credit_value)], ['One credit, pay as you go', unit(s.factors.payg_per_credit)]].concat((s.rate_card?.lines || []).map((l) => ['One ' + (s.ai_costs.find((a) => a.key === l.action_type)?.label || l.action_type).toLowerCase(), count(l.credits_per_unit, 'credit', 'credits')])).concat(s.platform_costs.map((p) => [p.name, unit(p.monthly_amount) + ' a month, shared by ' + p.allocation_driver.replace(/_/g, ' ')])))}</div>
        ${more('Advanced: cost tables and versions', '<p class="small mb-2">Rarely needed. Every save above keeps the earlier version.</p><a class="btn btn-sm btn-outline-secondary mr-1" href="#/costing?kind=cost-items">Platform costs</a><a class="btn btn-sm btn-outline-secondary mr-1" href="#/costing?kind=staff-rates">Staff rates</a><a class="btn btn-sm btn-outline-secondary mr-1" href="#/costing?kind=ai-cost-rates">AI provider rates</a><a class="btn btn-sm btn-outline-secondary mr-1" href="#/costing?kind=allocation-rules">Allocation rules</a><a class="btn btn-sm btn-outline-secondary mr-1" href="#/costing?kind=action-types">AI actions</a><a class="btn btn-sm btn-outline-secondary" href="#/policy">Policy versions and rate cards</a>')}`;
        const form = document.getElementById('sf'); const before = JSON.stringify(formData(form)); leave = () => JSON.stringify(formData(form)) !== before;
        onSubmit('sf', async (d, f, b) => {
            const clean = (x) => String(x ?? '').replace(/[\s,%]/g, ''); const body = { ai_costs: {} };
            Object.entries(d).forEach(([k, x]) => { if (k === 'default_control') body[k] = x; else if (k.startsWith('ai_')) body.ai_costs[k.slice(3)] = clean(x) || null; else if (['max_pilot_discount_months', 'default_credit_validity_days'].includes(k)) body[k] = clean(x) === '' ? null : +clean(x); else body[k] = clean(x) || null; });
            if (await press(b, () => post('/pricing-settings', body, 'PUT'))) go(location.hash);
        });
    };

    // ── Advanced: cost tables ─────────────────────────────────────────────────
    const COSTING = {
        'cost-items': { title: 'Platform costs (monthly)', cols: [['Category', (x) => esc(x.category)], ['Name', (x) => esc(x.name)], ['Monthly', (x) => esc(x.monthly_amount)], ['Shared by', (x) => esc(x.allocation_driver)], ['From', (x) => esc(day(x.effective_from))], ['To', (x) => esc(day(x.effective_to))]],
            form: () => select('category', 'Category', ['hosting', 'database', 'storage', 'monitoring', 'backup', 'security', 'communications', 'other']) + field('name', 'Name') + field('monthly_amount', 'Monthly amount (USD)') + select('allocation_driver', 'Shared by', ['applications', 'documents', 'storage_gb', 'users', 'programs', 'equal', 'fixed']) + field('effective_from', 'From', '', { type: 'date' }) + field('effective_to', 'To', '', { type: 'date' }) },
        'staff-rates': { title: 'Staff rates', cols: [['Role', (x) => esc(x.role)], ['Hourly cost', (x) => esc(x.hourly_cost)], ['From', (x) => esc(day(x.effective_from))], ['To', (x) => esc(day(x.effective_to))]],
            form: () => field('role', 'Role') + field('hourly_cost', 'Hourly cost (USD)') + field('effective_from', 'From', '', { type: 'date' }) + field('effective_to', 'To', '', { type: 'date' }) },
        'ai-cost-rates': { title: 'AI provider rates', approve: true, cols: [['v', (x) => x.version], ['Provider', (x) => esc(x.provider)], ['Model', (x) => esc(x.model)], ['Unit', (x) => esc(x.unit)], ['Per 1M units', (x) => esc(x.unit_cost_per_million)], ['Free tier', (x) => x.is_free_tier ? 'yes' : ''], ['Status', (x) => esc(x.status)], ['From', (x) => esc(day(x.effective_from))]],
            form: () => field('provider', 'Provider') + field('model', 'Model (* = any)', '*') + select('unit', 'Unit', ['input_token', 'output_token', 'ocr_page', 'document_page', 'request', 'storage_gb_month']) + field('unit_cost_per_million', 'Cost of 1,000,000 units (USD)') + select('is_free_tier', 'Free tier', [['0', 'No'], ['1', 'Yes']]) + field('effective_from', 'From', '', { type: 'date' }) },
        'allocation-rules': { title: 'Allocation rules', approve: true, cols: [['v', (x) => x.version], ['Component', (x) => esc(x.component)], ['Method', (x) => esc(x.method)], ['Value', (x) => esc(x.value)], ['Status', (x) => esc(x.status)], ['From', (x) => esc(day(x.effective_from))]],
            form: () => select('component', 'Component', ['retries_storage_monitoring', 'billing_support', 'ocr_document_tools']) + select('method', 'Method', ['pct_of_direct', 'fixed_per_unit', 'per_period']) + field('value', 'Value (% or USD)') + field('effective_from', 'From', '', { type: 'date' }) },
        'action-types': { title: 'AI actions', cols: [['Key', (x) => esc(x.key)], ['Label', (x) => esc(x.label)], ['Unit', (x) => esc(x.unit)], ['Billable', (x) => x.is_billable ? 'yes' : 'no'], ['Cost of one', (x) => esc(x.reference_loaded_cost ?? 'not set')]],
            form: () => field('key', 'Key') + field('label', 'Label') + select('unit', 'Unit', ['per_application', 'per_page', 'per_call', 'per_task']) + select('is_billable', 'Billable', [['1', 'Yes'], ['0', 'No']]) + field('reference_loaded_cost', 'Cost of one (USD)') },
    };
    const USE = () => single() ? 'Use it' : 'Request approval';
    routes.costing = async () => {
        const kind = COSTING[query().kind] ? query().kind : 'cost-items'; const k = COSTING[kind]; const r = await api('/costing/' + kind + '?per_page=100');
        view.innerHTML = `<a href="#/settings">‹ Pricing settings</a><ul class="nav nav-pills my-3">${Object.keys(COSTING).map((x) => `<li class="nav-item"><a class="nav-link ${x === kind ? 'active' : ''}" href="#/costing?kind=${x}">${esc(COSTING[x].title)}</a></li>`).join('')}</ul>
        <div class="cc-card"><h5>${esc(k.title)}</h5>${table(k.cols.concat(k.approve ? [['', (x) => x.status === 'draft' && can('finance') ? `<button class="btn btn-sm btn-outline-primary" data-req="${x.id}">${USE()}</button>` : '']] : []), r.data.items, 'Nothing here yet.')}</div>
        ${can('finance') ? `<div class="cc-card"><h6>Add</h6><form id="kf" class="cc-grid">${k.form()}<div><button class="btn btn-sm btn-primary mt-3">Save</button></div></form></div>` : ''}`;
        onSubmit('kf', async (d, f, b) => {
            ['is_free_tier', 'is_billable'].forEach((x) => { if (x in d) d[x] = d[x] === '1'; }); Object.keys(d).forEach((x) => { if (d[x] === '') d[x] = null; });
            if (await press(b, () => post('/costing/' + kind, d), 'Saved.')) go(location.hash);
        });
        view.querySelectorAll('[data-req]').forEach((b) => { b.onclick = async () => { if (await press(b, () => post('/costing/' + kind + '/' + b.dataset.req + '/request-approval'), 'Done.')) go(location.hash); }; });
    };

    // ── Advanced: policy versions and credit rate cards ───────────────────────
    routes.policy = async () => {
        const [pol, cards] = await Promise.all([api('/policies'), api('/rate-cards')]);
        const draft = pol.data.find((p) => p.status === 'draft'); const base = draft || pol.data[0] || {};
        view.innerHTML = `<a href="#/settings">‹ Pricing settings</a><div class="cc-card mt-3"><h5>Pricing policy versions</h5>
            ${table([['v', (p) => p.version], ['Status', (p) => esc(p.status)], ['Factors', (p) => `×${esc(p.prepaid_factor)} / ×${esc(p.payg_factor)} · volume ${esc(p.volume_factor_min)}–${esc(p.volume_factor_max)}`], ['Lowest subscription', (p) => p.min_subscription_minor?.USD !== undefined ? money(p.min_subscription_minor.USD) : '—'], ['Margins', (p) => `${esc(p.min_gross_margin_pct ?? '—')}% / setup ${esc(p.impl_target_margin_pct ?? '—')}% / safety ${esc(p.contingency_pct ?? '—')}%`],
                ['', (p) => p.status === 'draft' && can('finance') ? `<button class="btn btn-sm btn-outline-primary" data-preq="${p.id}">${USE()}</button>` : '']], pol.data)}</div>
        ${can('finance') ? `<div class="cc-card"><h6>${draft ? 'Edit draft v' + draft.version : 'New version (copies the newest)'}</h6><form id="pf" class="cc-grid">${field('prepaid_factor', 'Prepaid factor', base.prepaid_factor ?? '2.0000')}${field('payg_factor', 'Pay-as-you-go factor', base.payg_factor ?? '2.2500')}${field('volume_factor_min', 'Volume factor, lowest', base.volume_factor_min ?? '1.7500')}${field('volume_factor_max', 'Volume factor, highest', base.volume_factor_max ?? '2.0000')}${field('credit_value', 'Value of one credit (USD)', base.credit_value ?? '1.0000')}
            ${field('reservation_ttl_minutes', 'Credits held for a running AI action (minutes)', base.reservation_ttl_minutes ?? 30, { type: 'number' })}${field('price_rounding_increment_minor', 'Round prices up to (cents)', base.price_rounding_increment_minor ?? 100, { type: 'number' })}<div><button class="btn btn-sm btn-primary mt-3">Save draft</button></div></form></div>` : ''}
        <div class="cc-card"><h5>Credit rate cards</h5><div class="cc-sub mb-2">Made from the cost of each AI action (Pricing settings), never from free-tier cost.</div>
            ${table([['v', (c) => c.version], ['Status', (c) => esc(c.status)], ['Credits', (c) => c.lines.map((l) => `${esc(l.action_type.replace(/_/g, ' '))}: ${esc(num(l.credits_per_unit))} (cost ${micros(l.reference_loaded_cost_micros)} × ${esc(l.factor_used)})`).join('<br>')], ['', (c) => c.status === 'draft' && can('finance') ? `<button class="btn btn-sm btn-outline-primary" data-creq="${c.id}">${USE()}</button>` : '']], cards.data, 'No rate card yet.')}
            ${can('finance') ? '<button class="btn btn-sm btn-outline-primary mt-2" data-a="derive">Make a new one from the current costs</button>' : ''}</div>`;
        onSubmit('pf', async (d, f, b) => {
            ['reservation_ttl_minutes', 'price_rounding_increment_minor'].forEach((x) => { d[x] = +d[x]; });
            if (await press(b, () => draft ? post('/policies/' + draft.id, d, 'PATCH') : post('/policies', d), 'Draft saved.')) go(location.hash);
        });
        const ask = (attr, path) => view.querySelectorAll(`[data-${attr}]`).forEach((b) => { b.onclick = async () => { if (await press(b, () => post(path(b.dataset[attr]) + '/request-approval'))) go(location.hash); }; });
        ask('preq', (x) => '/policies/' + x); ask('creq', (x) => '/rate-cards/' + x);
        onAct({ derive: async (b) => { if (await press(b, () => post('/rate-cards/derive'))) go(location.hash); } });
    };
@endverbatim
