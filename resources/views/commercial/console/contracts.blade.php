@verbatim
    // ── Contracts ─────────────────────────────────────────────────────────────
    routes.contracts = async (id) => id ? contractPage(id) : contractList();

    async function contractList() {
        const q = query(); const r = await api('/contracts?' + new URLSearchParams({ page: q.page || 1, status: q.status || '', per_page: 25 }));
        const FILTERS = [['', 'All'], ['pending', 'To launch'], ['active', 'Active'], ['suspended', 'Suspended'], ['ended', 'Ended']];
        view.innerHTML = `<div class="cc-card"><div class="mb-3">${FILTERS.map(([k, label]) => `<a class="btn btn-sm mr-1 mb-1 ${(q.status || '') === k ? 'btn-primary' : 'btn-outline-secondary'}" href="#/contracts?${new URLSearchParams({ status: k })}">${label}</a>`).join('')}</div>
            ${table([['Customer', (c) => `<a href="#/contracts/${c.id}"><strong>${esc(c.organization_name || c.customer_name || 'Contract ' + c.id)}</strong></a>`], ['Status', (c) => badge(c.status)], ['Per month', (c) => money(c.subscription_minor) + (c.pilot_subscription_minor !== null ? `<div class="cc-sub">pilot ${money(c.pilot_subscription_minor)} until ${esc(day(c.discount_expiry_date))}</div>` : '')],
                ['Period', (c) => `${esc(day(c.start_date))} – ${esc(day(c.end_date) || 'open')}`], ['Review due', (c) => esc(day(c.review_due_at))]], r.data.items, 'No contracts here. A contract is prepared by itself when a customer accepts a proposal.')}
            ${pager(r.data.pagination, '#/contracts?' + new URLSearchParams({ status: q.status || '' }) + '&')}</div>`;
    }

    async function contractPage(id) {
        const [{ data: c }, invoices] = await Promise.all([api('/contracts/' + id), api('/invoices?per_page=50&contract_id=' + id)]);
        const d = c.detail; const st = c.status.value; const pending = st === 'pending';
        const missing = c.checklist.filter((i) => !i.ok); const name = c.organization_name || c.customer?.organization?.name || c.customer_name || 'Contract ' + c.id;
        const canFinance = can('finance');
        const unpaid = invoices.data.items.filter((i) => i.can_pay);
        view.innerHTML = `<a href="#/contracts">‹ Contracts</a>
        <div class="cc-card cc-next ${pending || unpaid.length ? '' : 'cc-wait'} mt-2"><div class="d-flex justify-content-between flex-wrap"><div><h4 class="mb-1">${esc(name)}</h4>
                <div class="cc-sub">${c.proposal_id ? `<a href="#/proposals/${c.proposal_id}">Proposal</a> · ` : ''}${d.lead_id ? `<a href="#/leads/${d.lead_id}">Request</a> · ` : ''}${esc(day(c.start_date))} – ${esc(day(c.end_date) || 'open')} · ${money(c.subscription_minor)} per month${c.pilot_subscription_minor !== null ? ` (pilot ${money(c.pilot_subscription_minor)} until ${esc(day(c.discount_expiry_date))})` : ''}</div></div><div>${badge(c.status)}</div></div><hr>
            ${pending ? (missing.length ? `<strong>Before you can launch</strong>${missing.map((i) => `<div><span class="cc-todo">•</span> ${esc(i.label)}${i.contract_id ? ` <a href="#/contracts/${i.contract_id}">Open it</a>` : ''}</div>`).join('')}<div class="mt-2">${accountLine(c.customer)} ${linkButton(c.customer)}</div>`
                : c.customer?.demo ? `<div><span class="cc-tick">✓</span> Everything is ready. Launching emails the first invoice of ${money(c.first_invoice_minor)} to ${esc(d.billing_email || 'the billing address')} with a pay link (M-Pesa, no sign-in). Once it is paid they create their full account from that invoice page; the contract and AI credits move to it by themselves.</div>`
                : `<div><span class="cc-tick">✓</span> Everything is ready. Launching sends the first invoice of ${money(c.first_invoice_minor)}${c.detail?.signed_meta?.first_payment === 'pay_now' ? '. The customer chose to pay first: their AI credits are added when it is paid.' : ' and gives the customer 25% of their AI credits for 7 days; paying the invoice gives the rest.'}</div>`) + `<button class="btn btn-success mt-3" data-a="launch" ${missing.length ? 'disabled' : ''}>Launch</button>${missing.length === 1 && missing[0].contract_id ? ' <button class="btn btn-outline-warning mt-3" data-a="replace">End it and launch this one now</button>' : ''}`
                : unpaid.length ? `<div>${unpaid.map((i) => `<a href="#/billing/${i.id}">${esc(i.number || 'Invoice')}</a> · ${esc(i.balance_due.display)} to pay${i.due_date ? ', due ' + esc(day(i.due_date)) : ''} ${badge(i.status)}`).join('<br>')}</div><div class="cc-sub mt-1">M-Pesa payments are recorded by themselves. Record a bank transfer below when it arrives.</div>`
                : `<div>${{ active: 'Running. Nothing to do now.', suspended: 'Suspended: AI is paused and no new invoices are made.', ended: 'Ended.' }[st] || ''}</div>`}</div>
        ${invoices.data.items.length ? `<div class="cc-card"><h5>Invoices</h5>${table([['Number', (i) => `<a href="#/billing/${i.id}">${esc(i.number || 'Draft')}</a>`], ['Status', (i) => badge(i.status)], ['Total', (i) => esc(i.total.display)], ['To pay', (i) => esc(i.balance_due.display)], ['Due', (i) => esc(day(i.due_date))], ['', (i) => canFinance && i.can_pay ? `<button class="btn btn-sm btn-outline-success" data-pay="${i.id}" data-amount="${i.balance_due.amount_minor}">Record payment</button>` : '']], invoices.data.items)}<div id="pay"></div></div>` : ''}
        ${pending ? '' : `<div class="cc-kpis"><div><div class="cc-sub">AI credits left</div><div class="cc-kpi">${esc(num(c.balance.available))}</div></div><div><div class="cc-sub">Used in this period</div><div class="cc-kpi">${c.usage?.percent !== undefined && c.usage?.percent !== null ? pct(c.usage.percent) : '—'}</div></div><div><div class="cc-sub">Reserved now</div><div class="cc-kpi">${esc(num(c.balance.reserved))}</div></div><div><div class="cc-sub">Pay as you go this month</div><div class="cc-kpi">${esc(num(c.balance.payg_credits))}</div></div></div>`}
        ${more(pending ? 'Change details (filled in from the accepted proposal)' : 'Change details', `<form id="ce" class="cc-grid">${pending ? orgPicker('Organization', c.organization_id ? { id: c.organization_id, name: c.organization_name } : c.customer?.organization) : ''}${field('billing_email', 'Invoices go to', d.billing_email || '', { type: 'email' })}
            ${pending ? field('start_date', 'Start', c.start_date || '', { type: 'date' }) : ''}${field('end_date', 'End', c.end_date || '', { type: 'date' })}${select('control_mode', 'When AI credits run out', CONTROLS, d.control_mode)}${usd('cap', 'Monthly cap for extra AI use (USD)', d.monthly_cap_minor, { box: 'cap' })}
            ${field('validity_days', 'Included credits valid for (days)', d.credit_terms?.validity_days || '', { type: 'number', attrs: 'min="1"' })}${select('rollover', 'Unused included credits', [['0', 'Expire at the end of the period'], ['1', 'Roll over once']], d.credit_terms?.rollover ? '1' : '0')}<div class="cc-wide"><button class="btn btn-sm btn-primary">Save</button></div></form>`, pending && missing.length > 0)}
        ${pending ? '' : more('Credits: give, correct, history', `${table([['From', (a) => esc(a.source.replace(/_/g, ' '))], ['Given', (a) => esc(num(a.credits_total))], ['Left', (a) => esc(num(a.credits_remaining))], ['Until', (a) => esc(day(a.expires_at))]], d.allotments, 'No credits yet.')}
            <form id="ca" class="cc-grid mt-3">${select('source', 'Kind', [['goodwill', 'Goodwill credits'], ['adjustment', 'Correction (may be negative)']])}${field('credits', 'Credits')}${field('reason', 'Reason', '', { attrs: 'required' })}${field('expires_at', 'Valid until (optional)', '', { type: 'date' })}<div><button class="btn btn-sm btn-outline-primary mt-3">${single() ? 'Apply' : 'Ask for approval'}</button></div></form>
            <h6 class="mt-3">History</h6><div id="lg"><button type="button" class="btn btn-sm btn-outline-secondary" data-a="ledger">Show every movement</button></div>`)}
        ${pending ? '' : more('Pilot review and renewal', `<div id="cpr">${c.pilot_review ? `<div class="mb-2">Review due ${esc(day(c.pilot_review.due_at))} (${esc(c.pilot_review.status)}).</div>` : ''}<button type="button" class="btn btn-sm btn-outline-primary mr-1" data-a="review">Open the review report</button><button type="button" class="btn btn-sm btn-outline-success" data-a="renewal">Prepare the renewal proposal</button></div>`)}
        ${st === 'ended' ? '' : more('Suspend or end', `${st === 'active' ? '<button class="btn btn-sm btn-outline-warning mr-1" data-a="suspend">Suspend</button>' : ''}${st === 'suspended' ? '<button class="btn btn-sm btn-outline-success mr-1" data-a="resume">Resume</button>' : ''}<button class="btn btn-sm btn-outline-danger" data-a="end">End the contract</button>`)}`;
        bindOrgPicker(); bindLink(); bindPay();
        const form = document.getElementById('ce'); const capBox = form.querySelector('[data-box="cap"]');
        const showCap = () => { capBox.hidden = form.elements.control_mode.value !== 'capped_payg'; }; showCap(); form.elements.control_mode.onchange = showCap;
        onSubmit('ce', async (f, el, b) => {
            if (f.organization && !orgId(f.organization)) return flash('Choose the organization from the list.', 'danger');
            const cap = toMinor(f.cap); if (cap === undefined) return badAmount(el, 'cap');
            const body = { billing_email: f.billing_email || null, control_mode: f.control_mode, monthly_cap_minor: f.control_mode === 'capped_payg' ? cap : null, end_date: f.end_date || null, credit_terms: { validity_days: f.validity_days ? +f.validity_days : null, rollover: f.rollover === '1' } };
            if (pending) { body.start_date = f.start_date || null; if (orgId(f.organization)) body.organization_id = orgId(f.organization); }
            if (await press(b, () => post('/contracts/' + id, body, 'PATCH'), 'Saved.')) go(location.hash);
        });
        onSubmit('ca', async (f, el, b) => { if (await press(b, () => post('/contracts/' + id + '/credits/adjust', { ...f, expires_at: f.expires_at || null }))) go(location.hash); });
        const status = (action, question) => async (b) => { if (confirm(question) && await press(b, () => post('/contracts/' + id + '/' + action))) go(location.hash); };
        onAct({
            launch: async (b) => { if (await press(b, () => post('/contracts/' + id + '/launch'))) go(location.hash); },
            replace: async (b) => { if (confirm('End the contract the customer has now and launch this one today?') && await press(b, () => post('/contracts/' + id + '/launch', { end_current: true }))) go(location.hash); },
            suspend: status('suspend', 'Suspend this contract? AI stops and no new invoices are made.'), resume: status('resume', 'Resume this contract?'), end: status('end', 'End this contract? This cannot be undone.'),
            renewal: async (b) => { const r = await press(b, () => post('/contracts/' + id + '/renewal-draft')); if (r) go('#/calculator?proposal=' + r.data.proposal_id); },
            ledger: async () => { const r = await run(() => api('/contracts/' + id + '/ledger?per_page=50'), false); if (r) document.getElementById('lg').innerHTML = table([['When', (e) => esc(day(e.created_at))], ['What', (e) => esc(e.entry_type.replace(/_/g, ' '))], ['Credits', (e) => esc(num(e.credits))], ['Balance after', (e) => esc(num(e.balance_after))]], r.data.items, 'No movements.'); },
            review: async () => {
                const r = await run(() => api('/contracts/' + id + '/pilot-review'), false); if (!r) return; const x = r.data;
                document.getElementById('cpr').innerHTML = `${dl([['Months so far', x.months_elapsed], ['Included credits per period', num(x.scope.contracted_included_credits_per_period)], ['Credits used', num(x.usage.credits_used) + ' of ' + num(x.usage.credits_allotted)], ['Average per month', num(x.usage.avg_credits_per_month)], ['Support hours per month', num(x.support.actual_hours_per_month) + ' (planned ' + num(x.support.assumed_hours_per_month) + ')'], ['AI margin', pct(x.ai_economics.margin_pct)], ['Pilot price ends', day(x.pilot_discount.expiry) || 'no pilot price']])}
                    ${table([['AI action', (a) => esc(a.action_type.replace(/_/g, ' '))], ['Times', (a) => esc(a.events)], ['Credits', (a) => esc(num(a.credits))]], x.usage.by_action, 'No AI use yet.')}
                    <form id="cpc" class="mt-3">${area('outcome_notes', 'Outcome', c.pilot_review?.outcome_notes || '', { attrs: 'required' })}<button class="btn btn-sm btn-primary mt-2">Complete the review</button></form>`;
                onSubmit('cpc', async (f, el, b) => { if (await press(b, () => post('/contracts/' + id + '/pilot-review/complete', f), 'Review completed.')) go(location.hash); });
            },
        });
    }
@endverbatim
