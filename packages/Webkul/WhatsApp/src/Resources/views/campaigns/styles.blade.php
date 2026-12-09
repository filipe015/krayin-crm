{{-- Plain CSS on purpose: the Tailwind build only scans the Admin package, so classes used only here would not exist in production. --}}
<style>
    .cp{--cp-bg:#fff;--cp-fg:#111827;--cp-muted:#6b7280;--cp-border:#e5e7eb;--cp-soft:#f3f4f6;--cp-accent:#0e90d9;display:flex;flex-direction:column;gap:16px;max-width:1100px;color:var(--cp-fg);font-size:14px}
    .dark .cp{--cp-bg:#111827;--cp-fg:#e5e7eb;--cp-muted:#9ca3af;--cp-border:#1f2937;--cp-soft:#1f2937}
    .cp *{box-sizing:border-box}
    .cp h1{margin:0;font-size:18px;font-weight:600}
    .cp h2{margin:0;font-size:15px;font-weight:600}
    .cp-head{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
    .cp-card{display:flex;flex-direction:column;gap:14px;padding:16px;border:1px solid var(--cp-border);border-radius:8px;background:var(--cp-bg)}
    .cp-muted{color:var(--cp-muted);font-size:12px;margin:0}
    .cp-row{display:flex;gap:12px;flex-wrap:wrap}
    .cp-row>*{flex:1;min-width:180px}
    .cp-field{display:flex;flex-direction:column;gap:4px;font-size:12px;font-weight:600;color:var(--cp-muted)}
    .cp-field input[type=text],.cp-field input[type=number],.cp-field input[type=time],.cp-field input[type=search],.cp-field select,.cp-field textarea{width:100%;padding:8px 10px;border:1px solid var(--cp-border);border-radius:6px;background:var(--cp-bg);color:var(--cp-fg);font:inherit;font-weight:400}
    .cp-check{display:flex;align-items:flex-start;gap:8px;font-weight:400;color:var(--cp-fg)}
    .cp-choices{display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:4px 10px;max-height:180px;overflow:auto;padding:6px;border:1px solid var(--cp-border);border-radius:6px}
    .cp-choices label{display:flex;align-items:center;gap:6px;font-weight:400;color:var(--cp-fg)}
    .cp-btn{display:inline-flex;align-items:center;padding:7px 14px;border:1px solid var(--cp-border);border-radius:6px;background:var(--cp-bg);font:inherit;font-size:13px;font-weight:500;cursor:pointer;color:inherit;text-decoration:none}
    .cp-btn:hover{background:var(--cp-soft)}
    .cp-btn.is-primary{background:var(--cp-accent);border-color:var(--cp-accent);color:#fff}
    .cp-btn.is-danger{color:#b91c1c}
    .cp-btn.is-small{padding:3px 8px;font-size:12px}
    .cp-btn:disabled{opacity:.5;cursor:default}
    .cp-actions{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
    .cp-alert{padding:10px 12px;border-radius:6px;background:#fee2e2;color:#991b1b;font-size:13px;white-space:pre-line}
    .cp-ok{padding:10px 12px;border-radius:6px;background:#dcfce7;color:#14532d;font-size:13px}
    .cp-warn{padding:10px 12px;border-radius:6px;background:#fef3c7;color:#78350f;font-size:13px}
    .cp-table{width:100%;border-collapse:collapse;font-size:13px}
    .cp-table th{text-align:left;font-size:12px;font-weight:600;color:var(--cp-muted);padding:8px;border-bottom:1px solid var(--cp-border)}
    .cp-table td{padding:8px;border-bottom:1px solid var(--cp-border);vertical-align:top}
    .cp-badge{display:inline-block;padding:2px 8px;border-radius:999px;font-size:12px;background:var(--cp-soft);white-space:nowrap}
    .cp-badge.is-running{background:#dbeafe;color:#1e3a8a}
    .cp-badge.is-paused{background:#fef3c7;color:#78350f}
    .cp-badge.is-done{background:#dcfce7;color:#14532d}
    .cp-badge.is-canceled,.cp-badge.is-failed{background:#fee2e2;color:#991b1b}
    .cp-stats{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:10px}
    .cp-stat{padding:10px;border:1px solid var(--cp-border);border-radius:6px}
    .cp-stat strong{display:block;font-size:20px}
    .cp-preview{padding:10px 12px;border-radius:8px;background:var(--cp-soft);white-space:pre-wrap;font-size:13px}
    .cp-bar{height:6px;border-radius:3px;background:var(--cp-soft);overflow:hidden;min-width:120px}
    .cp-bar span{display:block;height:100%;background:var(--cp-accent)}
    .cp-link{color:var(--cp-accent);text-decoration:none}
    .cp-link:hover{text-decoration:underline}
</style>
