<style>
    @page { size: A4; margin: 12mm 12mm; }
    * { box-sizing: border-box; }
    body { margin: 0; font: 12px/1.45 Arial, Helvetica, sans-serif; color: #000; background: #e9ecf1; }
    .acciones { max-width: 186mm; margin: 12px auto; display: flex; gap: 10px; flex-wrap: wrap; padding: 0 8px; }
    .acciones button, .acciones a { padding: 8px 16px; border: 0; border-radius: 12px; background: #ff5d2a; color: #1d0a03; font-weight: 700; text-decoration: none; cursor: pointer; font-size: 14px; }
    .acciones a { background: #5b6472; }
    .hoja { max-width: 186mm; margin: 0 auto 20px; background: #fff; padding: 8mm; }
    header.cab { display: flex; justify-content: space-between; gap: 12px; border-bottom: 2px solid #000; padding-bottom: 3mm; margin-bottom: 4mm; flex-wrap: wrap; }
    header.cab h1 { margin: 0; font-size: 18px; }
    header.cab .empresa { font-size: 15px; font-weight: 700; }
    header.cab .dato { font-size: 11px; text-align: right; }
    h2 { font-size: 13px; margin: 5mm 0 2mm; padding: 1mm 2mm; background: #eef1f5; border-left: 4px solid #000; }
    table { width: 100%; border-collapse: collapse; }
    th, td { border: 1px solid #999; padding: 1.2mm 2mm; text-align: left; vertical-align: top; }
    th { background: #f3f5f8; }
    .num { text-align: right; white-space: nowrap; }
    .grandes { display: grid; grid-template-columns: repeat(3, 1fr); gap: 2mm; }
    .grandes div { border: 1.5px solid #000; padding: 2mm; }
    .grandes span { display: block; font-size: 10.5px; }
    .grandes b { display: block; font-size: 15px; }
    .firmas { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10mm; margin-top: 18mm; }
    .firmas div { border-top: 1px solid #000; padding-top: 1mm; text-align: center; font-size: 11px; }
    p.clausula { margin: 0 0 1.5mm; text-align: justify; }
    @media print { body { background: #fff; } .acciones { display: none; } .hoja { padding: 0; max-width: none; margin: 0; } }
</style>
