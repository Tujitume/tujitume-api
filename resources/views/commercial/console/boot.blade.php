@verbatim
    // ── Start ─────────────────────────────────────────────────────────────────
    (async () => {
        try { me = (await api('/me')).data; } catch (e) { view.innerHTML = errorBox(e); return; }
        document.getElementById('cc-me').textContent = me.name + (single() ? '' : ' · ' + (me.permissions.join(', ') || 'no commercial permission'));
        document.querySelectorAll('[data-four-eyes]').forEach((x) => x.classList.toggle('d-none', single()));
        route();
    })();
@endverbatim
