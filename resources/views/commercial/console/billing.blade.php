@verbatim
    // ── Invoices & payments ───────────────────────────────────────────────────
    routes.billing = async (id) => id ? invoicePage(id) : invoiceList();

    /** "Record payment" next to an invoice: a small form, filled in with what is still to pay. */
    const payForm = (amountMinor) => `<form id="rp" class="cc-grid mt-3">${usd('amount', 'Amount received (USD)', amountMinor)}${select('method', 'How', [['bank', 'Bank transfer'], ['mpesa', 'M-Pesa'], ['manual', 'Other']])}${field('reference', 'Reference (optional)')}${field('received_at', 'Received', today(), { type: 'date' })}<div><button class="btn btn-sm btn-success mt-3">Record payment</button></div></form>`;
    const bindPayForm = (invoiceId) => onSubmit('rp', async (d, f, b) => {
        const amount = toMinor(d.amount); if (!amount) return badAmount(f, 'amount');
        if (await press(b, () => post('/invoices/' + invoiceId + '/payments', { amount_minor: amount, method: d.method, reference: d.reference || null, received_at: d.received_at || null }))) go(location.hash);
    });
    const bindPay = () => view.querySelectorAll('[data-pay]').forEach((b) => { b.onclick = () => { const box = document.getElementById('pay'); box.innerHTML = payForm(+b.dataset.amount); bindPayForm(b.dataset.pay); box.querySelector('input').focus(); }; });

    async function invoiceList() {
        const q = query(); const status = q.status ?? 'issued,overdue';
        const [inv, pay] = await Promise.all([api('/invoices?' + new URLSearchParams({ page: q.page || 1, status, per_page: 25 })), api('/payments?per_page=15')]);
        const FILTERS = [['issued,overdue', 'To be paid'], ['paid', 'Paid'], ['', 'All']];
        view.innerHTML = `<div class="cc-card"><div class="mb-3">${FILTERS.map(([k, label]) => `<a class="btn btn-sm mr-1 mb-1 ${status === k ? 'btn-primary' : 'btn-outline-secondary'}" href="#/billing?${new URLSearchParams({ status: k })}">${label}</a>`).join('')}</div>
            ${table([['Invoice', (i) => `<a href="#/billing/${i.id}">${esc(i.number || 'Draft')}</a>`], ['Customer', (i) => esc(i.organization_name || '')], ['Status', (i) => badge(i.status)], ['Total', (i) => esc(i.total.display) + `<div class="cc-sub">${esc(i.total.kes_display || '')}</div>`], ['To pay', (i) => esc(i.balance_due.display)], ['Due', (i) => esc(day(i.due_date))],
                ['', (i) => can('finance') && i.can_pay ? `<button class="btn btn-sm btn-outline-success" data-pay="${i.id}" data-amount="${i.balance_due.amount_minor}">Record payment</button>` : '']], inv.data.items, status === 'issued,overdue' ? 'Nothing is waiting to be paid.' : 'No invoices here.')}<div id="pay"></div>
            ${pager(inv.data.pagination, '#/billing?' + new URLSearchParams({ status }) + '&')}</div>
        <div class="cc-card"><h5>Latest payments</h5>${table([['When', (p) => esc(day(p.received_at || p.created_at))], ['Customer', (p) => esc(p.organization_name || '')], ['Invoice', (p) => `<a href="#/billing/${p.invoice_id}">${esc(p.invoice_number || 'Open')}</a>`], ['How', (p) => esc(p.method?.label)], ['Amount', (p) => esc(p.amount.display) + (p.amount_kes ? ` <span class="cc-sub">(KES ${esc(p.amount_kes)})</span>` : '')], ['Status', (p) => badge(p.status)], ['Reference', (p) => esc(p.reference || '')]], pay.data.items, 'No payments yet.')}</div>`;
        bindPay();
    }

    async function invoicePage(id) {
        const { data: i } = await api('/invoices/' + id); const st = i.status.value;
        view.innerHTML = `<a href="#/billing">‹ Invoices</a><div class="cc-card mt-2"><div class="d-flex justify-content-between"><div><h4 class="mb-1">${esc(i.number || 'Draft')}</h4><div class="cc-sub">${esc(i.organization_name || '')}${i.contract_id ? ` · <a href="#/contracts/${i.contract_id}">Contract</a>` : ''} · issued ${esc(day(i.issue_date) || 'not yet')} · due ${esc(day(i.due_date) || '—')}</div></div><div>${badge(i.status)}</div></div>
            ${table([['Description', (l) => esc(l.description)], ['Quantity', (l) => esc(l.quantity)], ['Price', (l) => esc(l.unit_price.display)], ['Amount', (l) => esc(l.amount.display) + `<div class="cc-sub">${esc(l.amount.kes_display || '')}</div>`]], i.lines)}
            <div class="text-right mt-2"><strong>Total ${esc(i.total.display)}</strong> <span class="text-muted">${esc(i.total.kes_display || '')}</span><div>Paid ${esc(i.amount_paid.display)} · To pay ${esc(i.balance_due.display)}</div></div>
            <div class="mt-2"><button class="btn btn-sm btn-outline-secondary mr-1" data-a="pdf">PDF</button>${can('finance') && st === 'draft' ? '<button class="btn btn-sm btn-primary mr-1" data-a="issue">Issue</button>' : ''}${can('finance') && !['paid', 'void'].includes(st) ? '<button class="btn btn-sm btn-outline-danger" data-a="void">Cancel this invoice</button>' : ''}</div>
            ${can('finance') && i.can_pay ? payForm(i.balance_due.amount_minor) : ''}</div>
        ${i.payments.length ? `<div class="cc-card"><h5>Payments</h5>${table([['When', (p) => esc(day(p.received_at || p.created_at))], ['How', (p) => esc(p.method?.label)], ['Amount', (p) => esc(p.amount.display)], ['Status', (p) => badge(p.status)], ['Reference', (p) => esc(p.reference || '')]], i.payments)}</div>` : ''}`;
        bindPayForm(id);
        onAct({
            pdf: () => openFile('/invoices/' + id + '/pdf'),
            issue: async (b) => { if (await press(b, () => post('/invoices/' + id + '/issue'))) go(location.hash); },
            void: async (b) => { const reason = prompt('Why is it cancelled? (required)'); if (reason && await press(b, () => post('/invoices/' + id + '/void', { reason }))) go(location.hash); },
        });
    }
@endverbatim
