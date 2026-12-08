{{-- The app's one PDF report look (same as the dashboard exports, src/components/dashboard/list/reportPdf.js): the
     Tujitume logo and the title, a band in the brand colour with the key facts, bordered tables with a grey header row,
     and on every page Printed at · Page x of y · Powered by Tujitume (drawn by Pdf::render). No decorative colour. --}}
<style>
    @page { margin: 12mm 12mm 20mm 12mm; }
    * { font-family: "DejaVu Sans", sans-serif; }
    body { font-size: 9.5px; color: #0f172a; margin: 0; }
    .head { width: 100%; border-collapse: collapse; margin-bottom: 5mm; }
    .head td { border: 0; padding: 0; vertical-align: middle; }
    .head img { height: 13mm; }
    .title { text-align: right; font-size: 17px; font-weight: bold; color: #005749; }
    .band { background: #005749; color: #ffffff; border-radius: 4px; padding: 2.5mm 4mm; margin-bottom: 7mm; }
    .band table { width: 100%; border-collapse: collapse; }
    .band td { border: 0; padding: 1px 0; color: #ffffff; font-size: 8.5px; width: 50%; vertical-align: top; }
    .band b { display: inline-block; min-width: 26mm; }
    h2 { font-size: 11px; font-weight: bold; color: #0f172a; margin: 6mm 0 2mm; page-break-after: avoid; }
    p { margin: 0 0 2mm; line-height: 1.45; }
    .muted { color: #64748b; }
    table.grid { width: 100%; border-collapse: collapse; margin-bottom: 2mm; page-break-inside: auto; }
    table.grid th, table.grid td { border: 0.6px solid #cbd5e1; padding: 1.6mm 2mm; text-align: left; vertical-align: top; }
    table.grid th { background: #e5e9f0; font-weight: bold; font-size: 8.5px; }
    table.grid tr { page-break-inside: avoid; }
    table.grid td.label { width: 38%; color: #64748b; }
    .right { text-align: right !important; }
    .kes { color: #64748b; font-size: 8px; }
    tr.total td { background: #f1f5f9; font-weight: bold; }
    /* Accepted seal: straight and clean, two thin concentric rings in the success green. Sizes are explicit (dompdf does
       not size an absolute box from left + right), and the text sits in a table cell so it is centred both ways. */
    .stamp { position: absolute; top: -6mm; right: 42mm; width: 25mm; height: 25mm; border: 0.5mm solid #15803d;
             border-radius: 13mm; color: #15803d; background: #ffffff; }
    .stamp .ring { position: absolute; top: 1mm; left: 1mm; width: 22.6mm; height: 22.6mm; border: 0.2mm solid #15803d; border-radius: 11.5mm; }
    .stamp table.seal { position: absolute; top: 0; left: 0; width: 25mm; height: 25mm; border-collapse: collapse; }
    .stamp table.seal td { width: 25mm; height: 25mm; padding: 0; text-align: center; vertical-align: middle; }
    .stamp .top { font-size: 4.2px; font-weight: bold; letter-spacing: 1px; color: #475569; }
    .stamp .word { font-size: 7.5px; font-weight: bold; letter-spacing: 0.5px; margin-top: 0.6mm; }
    .stamp .rule { width: 10mm; height: 0.2mm; background: #15803d; margin: 1.2mm auto 1mm; font-size: 0; line-height: 0; }
    .stamp .who { font-size: 4.6px; color: #475569; }
    .note { margin-top: 6mm; color: #64748b; font-size: 8.5px; }
</style>
