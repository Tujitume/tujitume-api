@verbatim
    // ── Price calculator: opens filled in, calculates again on every change ───
    const AUTO_OF = { fee: 'implementation_fee', sub: 'subscription', credits: 'included_credits', cap: 'cap', b_credits: 'bundle', b_factor: 'bundle', b_days: 'bundle' };
    const SCENARIOS = [['normal', 'Normal month'], ['high', 'Busy month'], ['exceptional', 'Busiest month']];
    const PERIODS = [['monthly', 'Monthly'], ['quarterly', 'Quarterly'], ['annual', 'Yearly']];
    const ymd = (d) => [d.getFullYear(), String(d.getMonth() + 1).padStart(2, '0'), String(d.getDate()).padStart(2, '0')].join('-');
    const monthsLater = (s, n) => { const d = new Date(s + 'T00:00:00'); const date = d.getDate(); d.setDate(1); d.setMonth(d.getMonth() + n); d.setDate(Math.min(date, new Date(d.getFullYear(), d.getMonth() + 1, 0).getDate())); d.setDate(d.getDate() - 1); return ymd(d); };

    routes.calculator = async () => {
        const q = query(); let leadId = q.lead;
        if (!leadId && q.proposal) leadId = (await api('/proposals/' + q.proposal)).data.lead_id;
        if (!leadId) { view.innerHTML = `<div class="cc-card">${empty('Open a request and press "Check the price".')}</div>`; return; }
        const params = {}; if (q.proposal) params.proposal = q.proposal; if (q.fresh) params.fresh = 1;
        const { data } = await api('/leads/' + leadId + '/calculator-defaults?' + new URLSearchParams(params));
        calculatorPage(data, !!q.fresh);
    };

    function calculatorPage(data, fresh) {
        const c = { lead: data.lead, proposal: data.proposal, input: data.input, out: data.output, auto: new Set(data.input.auto || []), changed: fresh && !!data.proposal, seq: 0 };
        const i = c.input; const s = i.subscription || {}; const terms = i.credit_terms || {}; const bundle = (i.bundles || [])[0] || {};
        const hours = (list, role) => (list && list.length ? list : [{ role, hours: '0' }]);
        const impl = hours(i.implementation?.hours, 'implementation'); const support = hours(s.support_hours_per_month, 'support');
        const labels = Object.fromEntries((c.out.credits?.rate_lines || []).map((l) => [l.action_type, l.label]));
        const actions = [...new Set(['application_review', ...SCENARIOS.flatMap(([k]) => Object.keys(i.ai?.scenarios?.[k] || {}))])];
        const number = (name, label, value, o = {}) => field(name, label, value ?? '', { ...o, attrs: 'inputmode="decimal" ' + (o.attrs || '') });
        const lineRow = (kind, l = {}) => `<div class="cc-line" data-line><select class="form-control form-control-sm" data-k aria-label="Kind of line"><option value="integrations" ${kind === 'integrations' ? 'selected' : ''}>Integration</option><option value="custom_development" ${kind === 'custom_development' ? 'selected' : ''}>Custom work</option><option value="support_addons" ${kind === 'support_addons' ? 'selected' : ''}>Every month</option></select>
            <input class="form-control form-control-sm" data-d aria-label="Description" placeholder="Description" value="${esc(l.description || '')}"><input class="form-control form-control-sm" data-p aria-label="Price in USD" placeholder="USD" inputmode="decimal" value="${l.price_minor === undefined ? '' : dec(l.price_minor)}"><button type="button" class="btn btn-sm btn-outline-secondary" data-rm aria-label="Remove this line">×</button></div>`;

        view.innerHTML = `<a href="#/leads/${c.lead.id}">‹ ${esc(c.lead.org_name)}</a>
        <div class="d-flex justify-content-between flex-wrap align-items-end mt-2 mb-2"><div><h4 class="mb-0">Price for ${esc(c.lead.org_name)}</h4><div class="cc-sub" id="ch"></div></div>
            ${c.proposal && !fresh && !i.content?.renewal_of_contract ? `<a class="small" href="#/calculator?lead=${c.lead.id}${c.proposal.new_version ? '&proposal=' + c.proposal.id : ''}&fresh=1">Fill in again from the request</a>` : ''}</div>
        ${data.missing.length ? `<div class="alert alert-warning"><strong>Fill these in once in <a href="#/settings">Pricing settings</a> and every price fills in by itself:</strong><ul class="mb-0 pl-3">${data.missing.map((m) => `<li>${esc(m.message)}</li>`).join('')}</ul></div>` : ''}
        ${data.suggestions.length ? `<div class="alert alert-info"><strong>From the last period:</strong><ul class="mb-0 pl-3">${data.suggestions.map((x) => `<li>${esc(x)}</li>`).join('')}</ul></div>` : ''}
        <div id="ck" class="cc-kpis"></div>
        <div id="cv"></div>
        <form id="cf" autocomplete="off">
        <div class="cc-card"><h5>Prices</h5><div class="cc-grid">
            ${usd('fee', 'Setup fee, one time (USD)', i.implementation_fee_minor, { hint: '<span data-h="fee"></span>' })}
            ${usd('sub', 'Subscription per month (USD)', s.proposed_minor, { hint: '<span data-h="sub"></span>' })}
            ${usd('pilot', 'Pilot price per month (USD, optional)', s.pilot_minor, { hint: 'A lower price for the first months.' })}
            ${field('pilot_until', 'Pilot price until', s.discount_expiry_date || '', { type: 'date', box: 'pilot_until' })}
            ${number('credits', 'AI credits included per month', s.included_credits, { hint: '<span data-h="credits"></span>' })}
            ${number('review_cost', 'AI cost of one review for this customer (USD, blank = standard)', i.ai?.reference_costs_micros?.application_review ? String(i.ai.reference_costs_micros.application_review / 1e6) : '', { hint: '<span data-h="review_cost"></span>' })}
            ${field('start', 'Start', i.pilot_start || '', { type: 'date' })}${field('end', 'End', i.pilot_end || '', { type: 'date' })}
            ${select('control', 'When AI credits run out', [['', 'Choose'], ...CONTROLS], i.control_mode || '')}
            ${usd('cap', 'Monthly cap for extra AI use (USD)', i.monthly_cap_minor, { box: 'cap' })}</div>
            <h6 class="mt-3 mb-2">Extra integrations, priced on their own</h6><div id="cl">${(i.integrations || []).map((l) => lineRow('integrations', l)).join('')}${(i.custom_development || []).map((l) => lineRow('custom_development', l)).join('')}${(i.support_addons || []).filter((l) => l.is_recurring !== false).map((l) => lineRow('support_addons', l)).join('')}</div>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-add>Add a line</button>
            <div id="cn" class="mt-3"></div></div>
        ${more('Advanced (filled in automatically)', `<h6>Work and capacity</h6><div class="cc-grid">
                ${impl.map((h, n) => number('ih' + n, `Setup hours (${h.role})`, h.hours)).join('')}${support.map((h, n) => number('sh' + n, `Support hours per month (${h.role})`, h.hours)).join('')}
                ${['applications', 'documents', 'users', 'programs'].map((k) => number('dr_' + k, { applications: 'Applications in the period', documents: 'Documents in the period', users: 'Users', programs: 'Programs' }[k], s.drivers?.[k] ?? 0)).join('')}</div>
            <h6 class="mt-3">AI use per month</h6><div class="cc-vol"><span class="cc-sub">Action</span>${SCENARIOS.map(([, l]) => `<span class="cc-sub">${l}</span>`).join('')}
                ${actions.map((a) => `<span>${esc(labels[a] || a.replace(/_/g, ' '))}</span>${SCENARIOS.map(([k, l]) => `<input class="form-control form-control-sm" name="v_${k}_${esc(a)}" inputmode="decimal" aria-label="${esc((labels[a] || a) + ', ' + l)}" value="${esc(i.ai?.scenarios?.[k]?.[a] ?? '')}">`).join('')}`).join('')}</div>
            <h6 class="mt-3">AI credits</h6><div class="cc-grid">${number('b_credits', 'Credit bundle offered (credits)', bundle.credits || '', { hint: 'Leave blank for none.' })}${number('b_days', 'Bundle valid for (days)', bundle.validity_days || '')}${number('b_factor', 'Bundle factor', bundle.factor || '2.00', { hint: 'Below 2.00 is volume pricing and needs a commitment.' })}
                ${number('validity_days', 'Included credits valid for (days)', terms.validity_days || '')}${select('rollover', 'Unused included credits', [['0', 'Expire at the end of the month'], ['1', 'Roll over once']], terms.rollover ? '1' : '0')}${select('usage_period', 'Included credits renew', PERIODS, terms.usage_period || 'monthly')}
                ${number('prepaid', 'Prepaid factor (blank = standard)', i.prepaid_factor || '')}${number('payg', 'Pay-as-you-go factor (blank = standard)', i.payg_factor || '')}</div>
            <h6 class="mt-3">Terms and texts in the proposal</h6><div class="cc-grid">${select('billing_period', 'Billed', PERIODS, i.billing_period || 'monthly')}${field('valid_until', 'Offer valid until', i.valid_until || '', { type: 'date' })}${number('review_days', 'Review after (days)', i.review_after_days ?? 60)}
                ${field('t_support_level', 'Support level', i.content?.support_level || '', { wide: true })}${field('t_capacity', 'Capacity', i.content?.capacity || '', { wide: true })}${field('t_renewal_method', 'Renewal (blank = standard text)', i.content?.renewal_method || '', { wide: true })}${field('t_scope_change_process', 'Scope changes (blank = standard text)', i.content?.scope_change_process || '', { wide: true })}
                ${field('commitment', 'Binding usage commitment, e.g. 12000 credits a year', i.commitment?.text || '', { wide: true })}</div>`)}
        </form>
        <div id="cd"></div>
        <div class="cc-bar">${single() ? '<button class="btn btn-success" data-a="send">Save and send to the customer</button>' : '<button class="btn btn-success" data-a="submit">Save and submit for approval</button>'}
            <button class="btn btn-outline-primary" data-a="save">Save draft</button><button class="btn btn-outline-secondary" data-a="run">Recalculate</button><span class="cc-sub" id="cs" aria-live="polite"></span></div>`;

        const heading = () => { document.getElementById('ch').textContent = c.proposal ? c.proposal.number + ' v' + c.proposal.version + (c.proposal.new_version ? ' was already sent: saving makes a new version.' : ' (draft). Change anything; it calculates again by itself.') : 'Filled in from the request. Change anything; it calculates again by itself.'; };
        heading();
        const form = document.getElementById('cf'); const status = (t) => { document.getElementById('cs').textContent = t; };
        const box = (name) => form.querySelector(`[data-box="${name}"]`);
        leave = () => c.changed;

        /** What the form says now (null when an amount is not a number). */
        const read = () => {
            const d = formData(form); const out = JSON.parse(JSON.stringify(c.input)); let bad = null;
            const amount = (el) => { const v = toMinor(el.value); el.classList.toggle('is-invalid', v === undefined); if (v === undefined && !bad) bad = el; return v ?? null; };
            const price = (name) => amount(form.elements[name]);
            const n = (v) => String(v ?? '').replace(/[\s,]/g, '');
            out.implementation_fee_minor = price('fee');
            out.implementation = { ...out.implementation, hours: impl.map((h, x) => ({ role: h.role, hours: n(d['ih' + x]) || '0' })) };
            const pilot = price('pilot');
            out.subscription = { ...out.subscription, proposed_minor: price('sub'), pilot_minor: pilot, discount_expiry_date: pilot !== null ? d.pilot_until || null : null, pilot_start: d.start || null, included_credits: n(d.credits) || '0',
                support_hours_per_month: support.map((h, x) => ({ role: h.role, hours: n(d['sh' + x]) || '0' })),
                drivers: Object.fromEntries(['applications', 'documents', 'users', 'programs'].map((k) => [k, n(d['dr_' + k]) || '0'])) };
            out.pilot_start = d.start || null; out.pilot_end = d.end || null; out.control_mode = d.control || null; out.monthly_cap_minor = d.control === 'capped_payg' ? price('cap') : null;
            out.bundles = n(d.b_credits) ? [{ name: num(n(d.b_credits)) + ' credits', credits: n(d.b_credits), factor: n(d.b_factor) || '2.00', validity_days: n(d.b_days) ? +n(d.b_days) : null }, ...(out.bundles || []).slice(1)] : [];
            out.credit_terms = { ...out.credit_terms, usage_period: d.usage_period, validity_days: n(d.validity_days) ? +n(d.validity_days) : null, rollover: d.rollover === '1' };
            const scenarios = {}; SCENARIOS.forEach(([k]) => actions.forEach((a) => { const v = n(d[`v_${k}_${a}`]); if (v !== '') (scenarios[k] ||= {})[a] = v; }));
            // This customer's own AI cost per review (many or long documents cost more); blank keeps the standard from Pricing settings
            const own = { ...(out.ai?.reference_costs_micros || {}) }; const rc = n(d.review_cost); const rcOk = rc === '' || /^\d{0,3}(\.\d{1,6})?$/.test(rc) && +rc > 0;
            form.elements.review_cost.classList.toggle('is-invalid', !rcOk); if (!rcOk && !bad) bad = form.elements.review_cost;
            if (rc !== '' && rcOk) own.application_review = Math.round(+rc * 1e6); else delete own.application_review;
            out.ai = { ...out.ai, scenarios, reference_costs_micros: own };
            out.integrations = []; out.custom_development = []; out.support_addons = (out.support_addons || []).filter((l) => l.is_recurring === false);
            form.querySelectorAll('[data-line]').forEach((row) => { const description = row.querySelector('[data-d]').value.trim(); if (description) out[row.querySelector('[data-k]').value].push({ description, price_minor: amount(row.querySelector('[data-p]')) ?? 0 }); });
            out.billing_period = d.billing_period; out.valid_until = d.valid_until || null; out.review_after_days = n(d.review_days) ? +n(d.review_days) : null;
            out.content = { ...out.content }; ['support_level', 'capacity', 'renewal_method', 'scope_change_process'].forEach((k) => { if (d['t_' + k]) out.content[k] = d['t_' + k]; else delete out.content[k]; });
            out.commitment = d.commitment ? { text: d.commitment } : null;
            ['prepaid', 'payg'].forEach((k) => { if (n(d[k])) out[k + '_factor'] = n(d[k]); else delete out[k + '_factor']; });
            if (d.reason !== undefined) out.concession_reason = d.reason;
            // With a second approver every exception is written down by the preparer
            if (!single()) {
                const own = Object.fromEntries((out.concessions || []).map((x) => [x.violation_code, x]));
                document.querySelectorAll('[data-code]').forEach((el) => { const code = el.dataset.code; own[code] = { ...own[code], violation_code: code, reason: el.querySelector('[data-r]').value, expires_at: el.querySelector('[data-e]').value || null, strategic_reason: el.querySelector('[data-g]')?.value || null }; });
                out.concessions = Object.values(own).filter((x) => x.reason || x.expires_at);
            }
            out.auto = [...c.auto];
            if (bad) { bad.scrollIntoView({ block: 'center' }); status('Enter amounts like 1250 or 1250.50.'); return null; }
            return out;
        };
        /** The values that follow the recommendations, after a calculation. */
        const follow = () => {
            const put = (name, value) => { const el = form.elements[name]; if (el && el !== document.activeElement) el.value = value ?? ''; };
            if (c.auto.has('implementation_fee')) put('fee', dec(c.input.implementation_fee_minor));
            if (c.auto.has('subscription')) put('sub', dec(c.input.subscription.proposed_minor));
            if (c.auto.has('included_credits')) put('credits', c.input.subscription.included_credits);
            if (c.auto.has('cap')) put('cap', dec(c.input.monthly_cap_minor));
            if (c.auto.has('bundle')) { const b = (c.input.bundles || [])[0] || {}; put('b_credits', b.credits); put('b_days', b.validity_days); put('b_factor', b.factor || '2.00'); }
        };
        const calculate = async () => {
            const input = read(); if (!input) return;
            const seq = ++c.seq; status('Calculating…');
            try {
                const r = await post('/calculator/run', input);
                if (seq !== c.seq || !document.body.contains(form)) return;
                const { input: next, ...out } = r.data;
                c.input = next; c.out = out; follow(); render(); status('');
            } catch (e) { if (seq === c.seq && document.body.contains(form)) { document.getElementById('cv').innerHTML = errorBox(e); status(''); } }
        };
        let timer; const later = () => { clearTimeout(timer); timer = setTimeout(calculate, 450); };

        const render = () => {
            const o = c.out; const sb = o.subscription; const im = o.implementation; const d = formData(form);
            const sum = (list) => (list || []).reduce((t, l) => t + (l.price_minor || 0), 0); const addons = c.input.support_addons || [];
            const extra = sum(c.input.integrations) + sum(c.input.custom_development) + sum(addons.filter((l) => l.is_recurring === false));
            const monthly = sum(addons.filter((l) => l.is_recurring !== false)); const perMonth = (v) => money(v === null || v === undefined ? null : v + monthly);
            const month = sb.pilot_minor ?? sb.proposed_minor;
            const low = (v, min) => v !== null && v !== undefined && min !== null && min !== undefined && +v < +min ? 'style="color:#b45309"' : '';
            const kpi = (label, value, sub, style = '') => `<div><div class="cc-sub">${label}</div><div class="cc-kpi" ${style}>${value}</div><div class="cc-sub">${sub}</div></div>`;
            document.getElementById('ck').innerHTML = kpi('First invoice', money(o.invoices.first_minor), 'Setup, extra lines and the first ' + ({ quarterly: 'quarter', annual: 'year' }[c.input.billing_period] || 'month'))
                + kpi('Every month', perMonth(month), sb.pilot_minor !== null && sb.pilot_minor !== undefined ? `until ${esc(day(c.input.subscription.discount_expiry_date)) || '…'}, then ${perMonth(sb.proposed_minor)}` : `${esc(num(sb.included_credits))} AI credits included`)
                + kpi('Setup and extras, one time', im.proposed_minor === null ? '—' : money(im.proposed_minor + extra), extra ? `of which extras ${money(extra)}` : `${esc((im.hours || []).reduce((t, h) => t + (+h.hours || 0), 0))} hours`)
                + kpi('Subscription margin', pct(sb.proposed_margin_pct), sb.min_gross_margin_pct !== null ? `at least ${pct(sb.min_gross_margin_pct)} · cost ${money(sb.cost_base_minor)}` : 'minimum not set', low(sb.proposed_margin_pct, sb.min_gross_margin_pct))
                + kpi('Setup margin', pct(im.proposed_margin_pct), im.target_margin_pct !== null ? `target ${pct(im.target_margin_pct)} · cost ${esc(unit(im.cost))}` : 'target not set', low(im.proposed_margin_pct, im.target_margin_pct));

            const stops = o.violations.filter((v) => v.severity === 'block' && v.code !== 'policy_values_missing'); const below = o.violations.filter((v) => v.severity === 'needs_approval'); const warns = o.violations.filter((v) => v.severity === 'warn' && v.code !== 'staff_rate_missing');
            document.getElementById('cv').innerHTML = (stops.length ? `<div class="alert alert-danger"><strong>Fix before sending</strong>${violationList(stops)}</div>` : '') + (warns.length ? `<div class="alert alert-light border">${violationList(warns)}</div>` : '');

            const hint = (name, html) => { const el = form.querySelector(`[data-h="${name}"]`); if (el) el.innerHTML = html; };
            const use = (key, text, same) => c.auto.has(key) ? `${text}` : same ? text : `${text} <button type="button" class="cc-link" data-use="${key}">Use it</button>`;
            hint('fee', im.recommended_minor === null ? 'No recommendation until Pricing settings are filled in.' : use('implementation_fee', 'Recommended ' + money(im.recommended_minor), im.recommended_minor === im.proposed_minor));
            hint('sub', sb.recommended_floor_minor === null ? 'No recommendation until Pricing settings are filled in.' : use('subscription', 'Lowest that keeps the margin: ' + money(sb.recommended_floor_minor), sb.recommended_floor_minor === sb.proposed_minor));
            const need = o.scenarios?.normal?.credits_needed;
            hint('credits', need === undefined ? 'No AI use planned.' : use('included_credits', `A normal month needs ${esc(num(need))}`, +sb.included_credits >= +need));
            const rl = (o.credits?.rate_lines || []).find((l) => l.action_type === 'application_review') || {}; const apps = +String(d.dr_applications || '').replace(/[\s,]/g, ''); const docs = +String(d.dr_documents || '').replace(/[\s,]/g, '');
            hint('review_cost', `Standard ${rl.standard_cost_micros ? esc(unit(rl.standard_cost_micros / 1e6)) : 'not set'}${apps > 0 && docs > 0 ? ` · about ${esc(num(docs / apps))} documents per application` : ''}. One review = <strong>${rl.credits_per_unit ? esc(num(rl.credits_per_unit)) : '—'}</strong> credits for this customer. Set it higher when they send many or long documents.`);
            box('cap').hidden = d.control !== 'capped_payg'; box('pilot_until').hidden = !d.pilot;

            const notes = document.getElementById('cn'); const focused = notes.contains(document.activeElement);
            if (!focused) notes.innerHTML = !below.length ? '' : single()
                ? `<div class="alert alert-warning mb-0"><strong>Below the standard</strong>${violationList(below)}<div class="mt-2">${field('reason', 'Reason, kept on record (optional)', c.input.concession_reason || '', { attrs: 'maxlength="1000"' })}</div></div>`
                : below.concat(stops.filter((v) => v.code === 'volume_factor_out_of_range')).map((v) => { const own = (c.input.concessions || []).find((x) => x.violation_code === v.code) || {}; return `<div class="alert alert-warning" data-code="${esc(v.code)}"><div>${esc(v.message)} ${v.covered ? tag('recorded', 'success') : tag('needs a reason and an end date', 'warning')}</div><div class="cc-grid mt-2"><div><label class="cc-l">Reason<input class="form-control form-control-sm" data-r value="${esc(own.reason || '')}"></label></div><div><label class="cc-l">Until<input type="date" class="form-control form-control-sm" data-e value="${esc(own.expires_at || '')}"></label></div>${v.code === 'volume_factor_out_of_range' ? `<div><label class="cc-l">Strategic reason<input class="form-control form-control-sm" data-g value="${esc(own.strategic_reason || '')}"></label></div>` : ''}</div></div>`; }).join('');

            const open = document.querySelector('#cd details')?.open;
            document.getElementById('cd').innerHTML = more('How these numbers were worked out (only staff see this)', `
                ${data.assumptions.length ? `<ul class="small pl-3">${data.assumptions.map((a) => `<li>${esc(a)}</li>`).join('')}</ul>` : ''}
                <div class="small mb-2">Cost per month: platform ${esc(unit(sb.platform_cost))} + support ${esc(unit(sb.support_cost))} + included AI ${esc(unit(sb.included_credits_ai_cost))}, with a ${esc(num(sb.contingency_pct))}% safety margin = <strong>${money(sb.cost_base_minor)}</strong>. Extra credits: ${esc(unit(o.credits.credit_value))} prepaid, ${esc(unit(o.credits.payg_price_per_credit))} pay as you go.</div>
                ${table([['Month', (x) => esc((SCENARIOS.find((y) => y[0] === x[0]) || [0, x[0]])[1])], ['Credits needed', (x) => esc(num(x[1].credits_needed))], ['Beyond included', (x) => esc(num(x[1].overage_credits))], ['Revenue', (x) => money(x[1].revenue_minor)], ['Cost', (x) => money(x[1].cost_minor)], ['Margin', (x) => pct(x[1].margin_pct)], ['When credits run out', (x) => esc(x[1].at_exhaustion)]], Object.entries(o.scenarios || {}), 'No AI use planned.')}
                <div class="mt-2">${table([['AI action', (l) => esc(l.label)], ['Cost of one', (l) => l.reference_loaded_cost_micros === null ? '—' : esc(unit(l.reference_loaded_cost_micros / 1e6))], ['Credits for one', (l) => l.credits_per_unit === null || l.credits_per_unit === undefined ? 'cost not set' : esc(num(l.credits_per_unit))]], (o.credits.rate_lines || []).filter((l) => l.is_billable))}</div>`, !!open);
        };
        render();

        form.onsubmit = (e) => e.preventDefault();
        form.oninput = (e) => {
            const name = e.target.name; c.changed = true;
            if (AUTO_OF[name]) c.auto.delete(AUTO_OF[name]);
            if (name === 'pilot' && e.target.value && !form.elements.pilot_until.value) {
                const start = form.elements.start.value || today(); const last = monthsLater(start, Math.max(1, data.limits.max_pilot_discount_months || 1)); const end = form.elements.end.value;
                form.elements.pilot_until.value = end && end < last ? end : last;
            }
            later();
        };
        form.onclick = (e) => {
            if (e.target.dataset.use) { c.auto.add(e.target.dataset.use); c.changed = true; calculate(); }
            if (e.target.hasAttribute('data-add')) { document.getElementById('cl').insertAdjacentHTML('beforeend', lineRow('integrations')); document.querySelector('#cl [data-line]:last-child [data-d]').focus(); }
            if (e.target.hasAttribute('data-rm')) { e.target.closest('[data-line]').remove(); c.changed = true; later(); }
        };
        const save = async () => {
            const input = read(); if (!input) return null;
            const r = await run(() => c.proposal ? post('/proposals/' + c.proposal.id, input, 'PATCH') : post('/proposals', { ...input, lead_id: c.lead.id }), false);
            if (!r) return null;
            c.proposal = { id: r.data.id, number: r.data.number, version: r.data.version, new_version: false }; c.changed = false; heading();
            return r;
        };
        const finish = async (b, action, question) => {
            if (b.disabled || (question && !confirm(question))) return;
            clearTimeout(timer); b.disabled = true;
            try {
                const r = await save(); if (!r) return;
                if (!action) { flash('Draft saved.'); return; }
                const done = await run(() => post('/proposals/' + r.data.id + '/' + action));
                if (done) go('#/proposals/' + r.data.id);
            } finally { b.disabled = false; }
        };
        onAct({
            run: () => calculate(), save: (b) => finish(b, null),
            send: (b) => finish(b, 'approve-and-send', `Send the proposal to ${c.lead.contact_email}?`), submit: (b) => finish(b, 'submit-for-approval'),
        });
    }
@endverbatim
