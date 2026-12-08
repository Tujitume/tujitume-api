@verbatim
    // ── Core: API, formatting, form fields, router ────────────────────────────
    const root = document.getElementById('cc-root');
    const API = root.dataset.api;
    const CSRF = root.dataset.csrf;
    const view = document.getElementById('cc-view');
    const flashBox = document.getElementById('cc-flash');
    let me = { permissions: [], flags: {} };
    const can = (p) => (me.permissions || []).includes(p);
    /** One admin does everything (no second approver). */
    const single = () => !!me.flags.single_admin;

    const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const money = (minor, cur = 'USD') => minor === null || minor === undefined ? '—' : cur + ' ' + (Number(minor) / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    /** Cents as the value of an input. */
    const dec = (minor) => minor === null || minor === undefined ? '' : (Number(minor) / 100).toFixed(2);
    /** '1,250.50' → 125050; '' → null; anything else → undefined. */
    const toMinor = (v) => {
        const s = String(v ?? '').replace(/[\s,]/g, '');
        if (s === '') return null;
        if (!/^\d{1,10}(\.\d{1,2})?$/.test(s)) return undefined;
        const [i, f = ''] = s.split('.');
        return parseInt(i, 10) * 100 + parseInt((f + '00').slice(0, 2), 10);
    };
    const micros = (m) => m === null || m === undefined ? '—' : (Number(m) / 1e6).toFixed(4);
    const pct = (v) => v === null || v === undefined ? '—' : Number(v).toLocaleString('en-US', { maximumFractionDigits: 1 }) + '%';
    /** '1.0000' → USD 1.00, '1.1250' → USD 1.125 */
    const unit = (v) => v === null || v === undefined || v === '' ? '—' : 'USD ' + Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 4 });
    const count = (n, one, many) => num(n) + ' ' + (+n === 1 ? one : many);
    const num = (v) => v === null || v === undefined || v === '' ? '—' : Number(v).toLocaleString('en-US', { maximumFractionDigits: 2 });
    const day = (v) => { const s = String(v || '').slice(0, 10); return /^\d{4}-\d{2}-\d{2}$/.test(s) ? new Date(s + 'T00:00:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : ''; };
    const today = () => { const d = new Date(); return [d.getFullYear(), String(d.getMonth() + 1).padStart(2, "0"), String(d.getDate()).padStart(2, "0")].join("-"); };
    const lines = (s) => String(s || '').split('\n').map((x) => x.trim()).filter(Boolean);
    const badge = (s) => s ? `<span class="cc-badge cc-${esc(s.color || 'neutral')}">${esc(s.label || s.value)}</span>` : '';
    const tag = (text, color = 'neutral') => `<span class="cc-badge cc-${color}">${esc(text)}</span>`;
    const sev = (v) => tag({ block: 'Fix first', needs_approval: 'Below standard', warn: 'Check' }[v] || v, { block: 'danger', needs_approval: 'warning' }[v] || 'neutral');

    async function api(path, opts = {}) {
        let res;
        try {
            res = await fetch(API + path, { credentials: 'same-origin', ...opts, headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': CSRF, ...(opts.headers || {}) } });
        } catch (e) { throw new Error('The server could not be reached. Check your connection and try again.'); }
        let body = null; try { body = await res.json(); } catch (e) {}
        if (!res.ok) { const err = new Error(body?.message || ('Request failed (' + res.status + ')')); err.status = res.status; err.body = body; throw err; }
        return body;
    }
    const post = (p, data, method = 'POST') => api(p, { method, body: JSON.stringify(data || {}) });

    const violationList = (v) => '<ul class="mb-0 mt-2 pl-3">' + v.map((x) => `<li>${esc(x.message)}</li>`).join('') + '</ul>';
    const errorBox = (e) => {
        if (e.status === 401 || e.status === 419) return '<div class="alert alert-warning">Your session has ended. <a href="" onclick="location.reload();return false;">Reload the page</a> and sign in again.</div>';
        if (e.status === 403 && (e.body?.errors?.code || 'forbidden') === 'forbidden') return '<div class="alert alert-warning">You do not have permission for this.</div>';
        const errors = e.body?.errors || {}; const v = errors.violations;
        const fields = v || errors.code ? [] : Object.values(errors).flat().filter((x) => typeof x === 'string');
        return `<div class="alert alert-danger"><strong>${esc(e.message)}</strong>${v ? violationList(v) : ''}${fields.length ? '<ul class="mb-0 mt-2 pl-3">' + fields.map((x) => `<li>${esc(x)}</li>`).join('') + '</ul>' : ''}</div>`;
    };
    let flashAt = 0;
    const showFlash = (html) => { flashBox.innerHTML = html; flashAt = Date.now(); window.scrollTo({ top: 0 }); };
    const flash = (msg, type = 'success') => showFlash(`<div class="alert alert-${type} alert-dismissible">${esc(msg)}<button type="button" class="close" data-dismiss="alert" aria-label="Close">&times;</button></div>`);
    /** Runs an action: shows its message (or why it failed) and gives back the answer, or null. */
    async function run(fn, ok) {
        try { const r = await fn(); if (ok !== false) flash(typeof ok === 'function' ? ok(r) : (ok || r?.message || 'Done.')); return r; }
        catch (e) { showFlash(errorBox(e)); return null; }
    }
    /** The same, with the button locked while it runs. */
    async function press(button, fn, ok) {
        if (button.disabled) return null;
        button.disabled = true;
        try { return await run(fn, ok); } finally { button.disabled = false; }
    }

    const loading = () => { view.innerHTML = '<div class="text-muted p-4"><span class="spinner-border spinner-border-sm mr-2"></span>Loading…</div>'; };
    const empty = (msg) => `<div class="text-center text-muted p-4">${esc(msg)}</div>`;
    const table = (cols, rows, emptyMsg = 'Nothing here yet.') => !rows || !rows.length ? empty(emptyMsg)
        : `<div class="table-responsive"><table class="cc"><thead><tr>${cols.map((c) => `<th>${esc(c[0])}</th>`).join('')}</tr></thead><tbody>${rows.map((r) => `<tr>${cols.map((c) => `<td data-l="${esc(c[0])}">${c[1](r)}</td>`).join('')}</tr>`).join('')}</tbody></table></div>`;
    const pager = (p, hash) => !p || p.last_page <= 1 ? '' : `<div class="mt-2 small">Page ${p.current_page} of ${p.last_page} · ${p.total} in total
        ${p.current_page > 1 ? `<a class="ml-2" href="${hash}page=${p.current_page - 1}">‹ Previous</a>` : ''}${p.current_page < p.last_page ? `<a class="ml-2" href="${hash}page=${p.current_page + 1}">Next ›</a>` : ''}</div>`;
    const more = (title, html, open = false) => `<details class="cc-more" ${open ? 'open' : ''}><summary>${esc(title)}</summary><div>${html}</div></details>`;
    const dl = (rows) => `<dl class="cc-dl">${rows.filter((r) => r[1] !== null && r[1] !== undefined && r[1] !== '').map((r) => `<dt>${esc(r[0])}</dt><dd>${esc(r[1])}</dd>`).join('')}</dl>`;

    let uid = 0;
    const wrap = (id, label, control, o) => `<div class="${o.wide ? 'cc-wide' : ''}" ${o.box ? `data-box="${o.box}"` : ''}><label class="cc-l" for="${id}">${esc(label)}</label>${control}${o.hint ? `<div class="cc-sub">${o.hint}</div>` : ''}</div>`;
    const field = (name, label, value = '', o = {}) => { const id = 'cc-f' + (++uid); return wrap(id, label, `<input id="${id}" class="form-control form-control-sm" name="${name}" type="${o.type || 'text'}" value="${esc(value)}" ${o.attrs || ''}>`, o); };
    const usd = (name, label, minor, o = {}) => field(name, label, dec(minor), { ...o, attrs: 'inputmode="decimal" data-money ' + (o.attrs || '') });
    const select = (name, label, options, value = '', o = {}) => { const id = 'cc-f' + (++uid); return wrap(id, label, `<select id="${id}" class="form-control form-control-sm" name="${name}" ${o.attrs || ''}>${options.map((x) => { const [v, l] = Array.isArray(x) ? x : [x, x]; return `<option value="${esc(v)}" ${String(v) === String(value ?? '') ? 'selected' : ''}>${esc(l)}</option>`; }).join('')}</select>`, o); };
    const area = (name, label, value = '', o = {}) => { const id = 'cc-f' + (++uid); return wrap(id, label, `<textarea id="${id}" class="form-control form-control-sm" rows="${Math.min(10, Math.max(o.rows || 2, String(value || '').split('\n').length))}" name="${name}" ${o.attrs || ''}>${esc(value)}</textarea>`, { wide: true, ...o }); };
    const formData = (form) => Object.fromEntries(new FormData(form).entries());
    const onSubmit = (id, fn) => { const f = document.getElementById(id); if (f) f.onsubmit = (e) => { e.preventDefault(); fn(formData(f), f, f.querySelector('button[type=submit], button:not([type])')); }; };
    const onAct = (handlers) => view.querySelectorAll('[data-a]').forEach((b) => { b.onclick = () => handlers[b.dataset.a]?.(b); });
    /** Marks a wrong amount and says so. */
    const badAmount = (form, name) => { const i = form.elements[name]; i?.classList.add('is-invalid'); i?.focus(); flash('Enter amounts like 1250 or 1250.50.', 'danger'); };

    const CONTROLS = [['admin_approval', 'Ask the account administrator'], ['hard_stop', 'Stop AI until credits are added'], ['capped_payg', 'Continue up to a monthly cap (pay as you go)']];
    const controlLabel = (v) => (CONTROLS.find((c) => c[0] === v) || [null, '—'])[1];
    const query = () => Object.fromEntries(new URLSearchParams((location.hash.split('?')[1]) || ''));

    // Organization picker: a dropdown of organizations on Tujitume (newest first), with a search box above it that
    // narrows the list by name, owner email or #id. Empty = not linked yet (it links by itself once they have an account).
    const ORG_NONE = 'Not linked yet (links by itself once they have an account)';
    const orgPicker = (label, org) => {
        const id = 'cc-f' + (++uid); const current = org?.id ? `<option value="${esc(org.id)}" selected>${esc('#' + org.id + ' · ' + (org.name || ''))}</option>` : '';
        return wrap(id, label, `<input class="form-control form-control-sm mb-1" data-org-q type="search" placeholder="Search by name, email or #id" autocomplete="off" aria-label="Search organizations">
            <select id="${id}" class="form-control form-control-sm" name="organization" data-org data-current="${esc(org?.id || '')}"><option value="">${esc(ORG_NONE)}</option>${current}</select>`, {});
    };
    const orgId = (v) => { const m = /^#?(\d+)(?:\s|$)/.exec(String(v || '').trim()); return m ? +m[1] : null; };
    function bindOrgPicker() {
        const sel = view.querySelector('[data-org]'); const q = view.querySelector('[data-org-q]'); if (!sel) return; let t;
        const load = async () => {
            const keep = sel.value || sel.dataset.current || '';
            try {
                const r = await api('/organizations?' + new URLSearchParams({ q: (q?.value || '').replace(/^#/, '').trim() }));
                const rows = r.data.slice(); const kept = keep && !rows.some((o) => String(o.id) === String(keep)) ? sel.querySelector(`option[value="${CSS.escape(keep)}"]`) : null;
                sel.innerHTML = `<option value="">${esc(ORG_NONE)}</option>` + (kept ? kept.outerHTML : '')
                    + rows.map((o) => `<option value="${esc(o.id)}">${esc('#' + o.id + ' · ' + o.name + (o.email ? ' — ' + o.email : ''))}</option>`).join('')
                    + (rows.length ? '' : '<option value="" disabled>No organization matches</option>');
                sel.value = keep;
            } catch (e) {}
        };
        if (q) q.oninput = () => { clearTimeout(t); t = setTimeout(load, 300); };
        load();
    }

    // The customer's account: opened by their request, or their own organization
    const accountLine = (c) => {
        if (!c) return '';
        const a = c.account;
        if (c.demo) {
            if (!c.first_invoice_paid) return `${esc(c.contact_email || 'The customer')} has only a 7-day demo account. Launching emails the first invoice with a pay link (M-Pesa, no sign-in); once it is paid they get the link to open their full account, which takes over this contract by itself.`;
            const i = c.invite; const open = i && i.state === 'open'; const was = { used: 'was used', revoked: 'was cancelled', expired: 'expired' };
            return `First invoice paid. ${esc(c.contact_email || 'The customer')} opens the full account with the sign-up link`
                + (open ? ` (sent ${esc(day(i.sent_at))}, works until ${esc(day(i.expires_at))})` : i ? ` (the last one ${esc(was[i.state] || 'no longer works')}: send a new one)` : ' (not sent yet)')
                + '; the contract moves to it by itself.';
        }
        if (a && !a.claimed) return `Account opened for ${esc(a.email)}; they have not set a password yet${a.link_sent_at ? ` (link sent ${esc(day(a.link_sent_at))})` : ''}.`;
        if (c.organization) return `Uses Tujitume as <strong>${esc(c.organization.name)}</strong>.`;
        if (a) return `Uses Tujitume as ${esc(a.email)}.`;
        return `${esc(c.contact_email || 'The customer')} has no account yet.`;
    };
    const needsLink = (c) => c && c.lead_id && (c.demo ? c.first_invoice_paid : (c.account ? !c.account.claimed : !c.organization));
    const linkButton = (c) => needsLink(c) ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-invite="${esc(c.lead_id)}">${c.account?.link_sent_at || c.invite ? 'Send the link again' : 'Send the sign-up link'}</button>` : '';
    const bindLink = () => view.querySelectorAll('[data-invite]').forEach((b) => { b.onclick = () => press(b, () => post('/leads/' + b.dataset.invite + '/invite')); });

    // ── Router (#/page/id?query) ─────────────────────────────────────────────
    const routes = {};
    const TAB_OF = { leads: 'requests', calculator: 'requests', costing: 'settings', policy: 'settings' };
    let leave = null; // () => true while the page has unsaved changes
    let here = location.hash;
    async function route() {
        const [path] = location.hash.replace(/^#\//, '').split('?');
        const [tab, id] = (path || 'requests').split('/');
        document.querySelectorAll('#cc-nav .nav-link').forEach((a) => a.classList.toggle('active', a.dataset.tab === (TAB_OF[tab] || tab)));
        if (Date.now() - flashAt > 1500) flashBox.innerHTML = '';
        leave = null;
        loading();
        const at = location.hash;
        try { await (routes[tab] || routes.requests)(id); } catch (e) { if (location.hash === at) view.innerHTML = errorBox(e); }
    }
    window.addEventListener('hashchange', () => {
        if (leave && leave() && !confirm('Leave without saving your changes?')) { history.replaceState(null, '', here || '#/requests'); return; }
        here = location.hash;
        route();
    });
    window.addEventListener('beforeunload', (e) => { if (leave && leave()) { e.preventDefault(); e.returnValue = ''; } });
    const go = (hash) => { leave = null; if (location.hash === hash) route(); else location.hash = hash; };
    /** Opens a file link in a new tab (the tab is opened first, so it is not blocked). */
    async function openFile(path) {
        const w = window.open('', '_blank');
        const r = await run(() => api(path), false);
        if (r && w) w.location = r.data.url; else if (w) w.close();
    }
@endverbatim
