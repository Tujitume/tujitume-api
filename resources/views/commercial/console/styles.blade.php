@verbatim
<style>
    #cc-root .cc-card { background:#fff; border:1px solid #e5e7eb; border-radius:.6rem; padding:1rem 1.25rem; margin-bottom:1rem; }
    #cc-root .cc-card > h5 { margin-bottom:.6rem; }
    #cc-root table.cc { width:100%; font-size:13px; } #cc-root table.cc th { background:#f8fafc; font-weight:600; font-size:12px; text-transform:uppercase; color:#475569; }
    #cc-root table.cc td, #cc-root table.cc th { padding:.45rem .55rem; border-bottom:1px solid #eef2f7; vertical-align:top; }
    #cc-root .cc-badge { display:inline-block; border-radius:999px; padding:.1rem .55rem; font-size:11px; font-weight:600; }
    #cc-root .cc-success{background:#dcfce7;color:#166534} #cc-root .cc-warning{background:#fef3c7;color:#92400e} #cc-root .cc-danger{background:#fee2e2;color:#991b1b}
    #cc-root .cc-info{background:#dbeafe;color:#1e40af} #cc-root .cc-neutral{background:#f1f5f9;color:#334155}
    #cc-root .cc-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(220px,1fr)); gap:.6rem 1rem; align-items:start; }
    #cc-root .cc-wide { grid-column:1/-1; } #cc-root textarea.form-control { height:auto; min-height:2.2rem; }
    #cc-root label.cc-l { font-size:12px; color:#475569; margin-bottom:.15rem; display:block; }
    #cc-root .cc-kpis { display:grid; grid-template-columns:repeat(auto-fit,minmax(170px,1fr)); gap:.75rem; margin-bottom:1rem; }
    #cc-root .cc-kpis > div { background:#fff; border:1px solid #e5e7eb; border-radius:.6rem; padding:.7rem .9rem; }
    #cc-root .cc-kpi { font-size:20px; font-weight:700; } #cc-root .cc-sub { font-size:11.5px; color:#64748b; }
    #cc-root .cc-link { border:0; background:none; padding:0; color:#1d4ed8; font-size:11.5px; text-decoration:underline; cursor:pointer; }
    #cc-root pre.cc-json { background:#0f172a; color:#e2e8f0; padding:.75rem; border-radius:.5rem; font-size:11px; max-height:360px; overflow:auto; }
    #cc-root details.cc-more { border:1px solid #e5e7eb; border-radius:.6rem; background:#fff; margin-bottom:1rem; }
    #cc-root details.cc-more > summary { padding:.7rem 1.25rem; cursor:pointer; font-weight:600; color:#334155; }
    #cc-root details.cc-more > div { padding:.25rem 1.25rem 1rem; }
    #cc-root details.cc-sec > summary { cursor:pointer; font-weight:600; padding:.3rem 0; } #cc-root details.cc-sec { border-top:1px solid #eef2f7; }
    #cc-root dl.cc-dl { display:grid; grid-template-columns:minmax(140px,38%) 1fr; gap:.2rem .8rem; font-size:13px; margin:.2rem 0 .6rem; }
    #cc-root dl.cc-dl dt { font-weight:500; color:#64748b; } #cc-root dl.cc-dl dd { margin:0; white-space:pre-line; overflow-wrap:anywhere; }
    #cc-root .cc-next { border-left:4px solid #15803d; } #cc-root .cc-next.cc-wait { border-left-color:#94a3b8; }
    #cc-root .cc-line { display:grid; grid-template-columns:150px 1fr 130px auto; gap:.5rem; margin-bottom:.4rem; align-items:center; }
    #cc-root .cc-vol { display:grid; grid-template-columns:minmax(150px,1.4fr) repeat(3,minmax(80px,1fr)); gap:.35rem .6rem; align-items:center; font-size:13px; }
    #cc-root .cc-bar { position:sticky; bottom:0; background:#fff; border:1px solid #e5e7eb; border-radius:.6rem; padding:.7rem 1.25rem; margin-bottom:1rem; display:flex; flex-wrap:wrap; gap:.5rem; align-items:center; z-index:5; box-shadow:0 -4px 12px rgba(15,23,42,.05); }
    #cc-root .cc-tick { color:#15803d; font-weight:700; } #cc-root .cc-todo { color:#b45309; font-weight:700; }
    #cc-root .is-invalid { border-color:#dc2626; }
    @media (max-width:700px) {
        #cc-root .cc-line { grid-template-columns:1fr; border-bottom:1px solid #eef2f7; padding-bottom:.5rem; } #cc-root .cc-line [data-rm] { justify-self:start; }
        #cc-root dl.cc-dl { grid-template-columns:1fr; } #cc-root dl.cc-dl dd { margin-bottom:.4rem; }
        #cc-root table.cc thead { display:none; } #cc-root table.cc tr { display:block; padding:.5rem 0; border-bottom:1px solid #e5e7eb; } #cc-root table.cc td { display:block; border:0; padding:.15rem 0; }
        #cc-root table.cc td:empty { display:none; } #cc-root table.cc td[data-l]:not([data-l=""])::before { content:attr(data-l) ": "; color:#64748b; font-size:11.5px; }
        #cc-root .cc-bar { padding:.5rem .75rem; } #cc-root .cc-bar .btn { font-size:13px; padding:.35rem .6rem; }
    }
</style>
@endverbatim
