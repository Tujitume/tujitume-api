@verbatim
    // ── Reports ───────────────────────────────────────────────────────────────
    routes.reports = async () => {
        const q = query(); const g = q.group_by || 'customer'; const range = new URLSearchParams({ from: q.from || '', to: q.to || '' });
        const [m, uc, ft, cr] = await Promise.all([api('/reports/margin?group_by=' + g + '&' + range), api('/reports/usage-classes?' + range), api('/reports/free-tier?' + range), api('/reports/credits?' + range)]);
        view.innerHTML = `<div class="cc-card"><form id="rf" class="form-inline">${[['customer', 'By customer'], ['program', 'By program'], ['action', 'By AI action']].map(([x, label]) => `<a class="btn btn-sm ${x === g ? 'btn-primary' : 'btn-outline-primary'} mr-1" href="#/reports?group_by=${x}&${range}">${label}</a>`).join('')}
            <label class="sr-only" for="rf1">From</label><input id="rf1" type="date" class="form-control form-control-sm ml-3 mr-1" name="from" value="${esc(q.from || '')}"><label class="sr-only" for="rf2">To</label><input id="rf2" type="date" class="form-control form-control-sm mr-1" name="to" value="${esc(q.to || '')}"><button class="btn btn-sm btn-outline-secondary">Apply</button>
            <a class="btn btn-sm btn-outline-secondary ml-auto" href="${API}/reports/margin?export=csv&group_by=${g}&${range}">Margin CSV</a><a class="btn btn-sm btn-outline-success ml-1" href="${API}/reports/evidence?export=csv">Evidence pack CSV</a></form></div>
        <div class="cc-card"><h5>Cost, revenue and margin</h5><div class="alert alert-light small">${esc(m.data.note)}</div>${table([['Name', (r) => esc(r.name)], ['Events', (r) => r.events], ['Full cost', (r) => micros(r.loaded_cost_micros)], ['Direct cost', (r) => micros(r.direct_cost_micros)], ['Credits', (r) => esc(r.credits_charged)], ['Credit revenue', (r) => money(r.credit_revenue_minor)], ['Revenue', (r) => money(r.revenue_minor)], ['AI margin', (r) => pct(r.ai_margin_pct)], ['', (r) => r.free_tier_flag ? tag('free tier', 'warning') : '']], m.data.rows, 'No usage in this range.')}</div>
        <div class="cc-card"><h5>Customer use, retries, failures and tests</h5>${table([['Class', (r) => esc(r.usage_class)], ['Action', (r) => esc(r.action_type)], ['Events', (r) => r.events], ['Full cost', (r) => micros(r.loaded_cost_micros)], ['Credits charged', (r) => esc(r.credits_charged)]], uc.data, 'No usage.')}</div>
        <div class="cc-card"><h5>Free-tier use</h5>${table([['Provider', (r) => esc(r.provider || 'local')], ['Model', (r) => esc(r.model || '')], ['Free tier', (r) => r.free_tier ? 'yes' : 'no'], ['Events', (r) => r.events], ['Tokens in/out', (r) => r.tokens_in + ' / ' + r.tokens_out], ['Direct cost', (r) => micros(r.direct_cost_micros)]], ft.data.rows, 'No usage.')}</div>
        <div class="cc-card"><h5>Credits sold and used</h5>${table([['From', (r) => esc(r.source)], ['Credits', (r) => esc(r.credits)], ['Price', (r) => money(r.price_minor)]], cr.data.allotted, 'No credits given yet.')}<div class="mt-2">Used ${esc(cr.data.consumed)}, of which pay as you go ${esc(cr.data.payg)}</div></div>`;
        onSubmit('rf', (d) => go('#/reports?' + new URLSearchParams({ group_by: g, ...d })));
    };

    // ── Health ────────────────────────────────────────────────────────────────
    routes.health = async () => {
        const [h, a] = await Promise.all([api('/health'), api('/audit')]); const f = h.data.flags;
        const kpi = (label, value) => `<div><div class="cc-sub">${label}</div><div class="cc-kpi">${value}</div></div>`;
        view.innerHTML = `<div class="cc-kpis">${kpi('Module', f.enabled ? 'on' : 'off')}${kpi('Counts AI use', f.metering ? 'yes' : 'no')}${kpi('Stops AI without credits', esc({ off: 'no', warn: 'warns only', enforce: 'yes' }[f.enforcement] || f.enforcement))}${kpi('Uncounted AI actions', esc(h.data.open_failures))}${kpi('Last AI action counted', esc(day(h.data.last_event_at) || '—'))}</div>
        <div class="cc-card"><h5>Credit balances</h5>${h.data.drift.length ? '<pre class="cc-json">' + esc(JSON.stringify(h.data.drift, null, 2)) + '</pre>' : tag('Balances agree with the history', 'success')} ${can('finance') ? '<button class="btn btn-sm btn-outline-primary ml-2" data-a="rec">Check again</button>' : ''}</div>
        ${h.data.failures.length ? `<div class="cc-card"><h5>Uncounted AI actions (tried again automatically)</h5>${table([['#', (x) => x.id], ['Key', (x) => `<code class="small">${esc(x.idempotency_key)}</code>`], ['Error', (x) => esc(x.error)], ['Tries', (x) => x.attempts], ['On', (x) => esc(day(x.created_at))]], h.data.failures)}</div>` : ''}
        ${more('Audit log', table([['When', (x) => esc((x.created_at || '').slice(0, 16).replace('T', ' '))], ['Who', (x) => esc(x.actor_type + ' #' + (x.actor_id ?? ''))], ['What', (x) => esc(x.action)], ['On', (x) => esc((x.subject_type || '') + ' #' + (x.subject_id ?? ''))], ['IP', (x) => esc(x.ip || '')]], a.data.items, 'Nothing yet.'))}`;
        onAct({ rec: async (b) => { if (await press(b, () => post('/credits/reconcile'))) go(location.hash); } });
    };
@endverbatim
