/**
 * NexaBill ISP Pro — Bespoke HiDPI Canvas & SVG Telemetry Charts
 * Zero external CDN dependencies — crisp on Retina/4K displays, works 100% offline.
 */

window.NexaCharts = (() => {
  const fmtShortRp = (v) => {
    if (v >= 1e9) return (v / 1e9).toFixed(1) + 'M';
    if (v >= 1e6) return (v / 1e6).toFixed(1) + 'Jt';
    if (v >= 1e3) return (v / 1e3).toFixed(0) + 'Rb';
    return String(v);
  };

  function setupCanvas(canvas, heightPx = 250) {
    const dpr = window.devicePixelRatio || 1;
    canvas.style.width = '100%';
    canvas.style.height = heightPx + 'px';
    const width = canvas.clientWidth || 600;
    canvas.width = Math.floor(width * dpr);
    canvas.height = Math.floor(heightPx * dpr);
    const ctx = canvas.getContext('2d');
    ctx.scale(dpr, dpr);
    return { ctx, width, height: heightPx };
  }

  function isLight() {
    return true;
  }

  /**
   * Revenue vs Expense + Optional AI Forecast Chart
   */
  function renderRevenueChart(canvas, history = [], projections = [], heightPx = 265) {
    if (!canvas || !history.length) return;
    const { ctx, width, height } = setupCanvas(canvas, heightPx);
    const light = isLight();

    const labels = [...history.map(h => h.label), ...projections.map(p => p.label + ' *')];
    const revVals = [...history.map(h => Number(h.revenue || 0)), ...projections.map(() => null)];
    const expVals = [...history.map(h => Number(h.expense || 0)), ...projections.map(() => null)];
    const projVals = [
      ...history.map((h, i) => i === history.length - 1 ? Number(h.billed || h.revenue || 0) : null),
      ...projections.map(p => Number(p.predicted_revenue || 0))
    ];

    const allNums = [...revVals, ...expVals, ...projVals].filter(v => v !== null);
    const maxVal = Math.max(1000000, ...allNums) * 1.15;

    const pad = { top: 24, right: 20, bottom: 34, left: 56 };
    const cw = width - pad.left - pad.right;
    const ch = height - pad.top - pad.bottom;

    ctx.clearRect(0, 0, width, height);

    // Gridlines
    const steps = 4;
    ctx.font = '11px "Plus Jakarta Sans", "Inter", sans-serif';
    ctx.textAlign = 'right';
    ctx.textBaseline = 'middle';
    for (let i = 0; i <= steps; i++) {
      const y = pad.top + (ch / steps) * i;
      const val = maxVal - (maxVal / steps) * i;
      ctx.strokeStyle = 'rgba(15,23,42,0.06)';
      ctx.lineWidth = 1;
      ctx.beginPath();
      ctx.moveTo(pad.left, y);
      ctx.lineTo(width - pad.right, y);
      ctx.stroke();

      ctx.fillStyle = '#64748b';
      ctx.fillText(fmtShortRp(val), pad.left - 8, y);
    }

    const n = labels.length;
    const xAt = (i) => pad.left + (n > 1 ? (cw / (n - 1)) * i : cw / 2);
    const yAt = (v) => pad.top + ch - (v / maxVal) * ch;

    // Expense Bars
    const barW = Math.min(22, cw / (n * 2.6));
    expVals.forEach((v, i) => {
      if (v === null) return;
      const x = xAt(i) - barW / 2;
      const y = yAt(v);
      const bh = pad.top + ch - y;
      ctx.fillStyle = 'rgba(225, 29, 72, 0.16)';
      ctx.beginPath();
      ctx.roundRect(x, y, barW, bh, [4, 4, 0, 0]);
      ctx.fill();
    });

    const lineColor = '#ea580c';
    // Revenue Area Gradient
    const revPoints = revVals.map((v, i) => v !== null ? { x: xAt(i), y: yAt(v), v } : null).filter(Boolean);
    if (revPoints.length > 1) {
      const grad = ctx.createLinearGradient(0, pad.top, 0, pad.top + ch);
      grad.addColorStop(0, 'rgba(249, 115, 22, 0.20)');
      grad.addColorStop(1, 'rgba(249, 115, 22, 0.0)');

      ctx.beginPath();
      ctx.moveTo(revPoints[0].x, pad.top + ch);
      revPoints.forEach(pt => ctx.lineTo(pt.x, pt.y));
      ctx.lineTo(revPoints[revPoints.length - 1].x, pad.top + ch);
      ctx.closePath();
      ctx.fillStyle = grad;
      ctx.fill();

      ctx.beginPath();
      revPoints.forEach((pt, idx) => idx === 0 ? ctx.moveTo(pt.x, pt.y) : ctx.lineTo(pt.x, pt.y));
      ctx.strokeStyle = lineColor;
      ctx.lineWidth = 2.4;
      ctx.stroke();

      revPoints.forEach(pt => {
        ctx.beginPath();
        ctx.arc(pt.x, pt.y, 3.6, 0, Math.PI * 2);
        ctx.fillStyle = lineColor;
        ctx.fill();
        ctx.strokeStyle = light ? '#ffffff' : '#0b1120';
        ctx.lineWidth = 1.8;
        ctx.stroke();
      });
    }

    // Forecast Dashed Line
    const projPoints = projVals.map((v, i) => v !== null ? { x: xAt(i), y: yAt(v), v } : null).filter(Boolean);
    if (projPoints.length > 1) {
      ctx.save();
      ctx.setLineDash([6, 5]);
      ctx.beginPath();
      projPoints.forEach((pt, idx) => idx === 0 ? ctx.moveTo(pt.x, pt.y) : ctx.lineTo(pt.x, pt.y));
      ctx.strokeStyle = '#eab308';
      ctx.lineWidth = 2.4;
      ctx.stroke();
      ctx.restore();

      projPoints.slice(1).forEach(pt => {
        ctx.beginPath();
        ctx.arc(pt.x, pt.y, 4.5, 0, Math.PI * 2);
        ctx.fillStyle = '#eab308';
        ctx.fill();
      });
    }

    // X-axis labels (auto-compact on narrow widths so adjacent months never overlap)
    const compactLbl = (cw / Math.max(1, n)) < 58;
    ctx.font = compactLbl ? '10px "Plus Jakarta Sans", "Inter", sans-serif' : '11px "Plus Jakarta Sans", "Inter", sans-serif';
    ctx.textAlign = 'center';
    ctx.textBaseline = 'top';
    ctx.fillStyle = light ? '#64748b' : '#94a3b8';
    labels.forEach((lbl, i) => {
      const txt = compactLbl ? String(lbl).replace(/\s+20\d{2}/, '').replace(/\s+\*/, '*') : String(lbl);
      const halfLabel = ctx.measureText(txt).width / 2;
      const labelX = Math.max(halfLabel, Math.min(xAt(i), width - halfLabel));
      ctx.fillText(txt, labelX, pad.top + ch + 10);
    });
  }

  /**
   * Executive Donut Chart for Package Distribution
   */
  function renderDonutChart(canvas, items = [], heightPx = 215) {
    if (!canvas || !items.length) return;
    const { ctx, width, height } = setupCanvas(canvas, heightPx);
    const light = isLight();
    const colors = ['#ea580c', '#0f172a', '#10b981', '#f59e0b', '#0284c7', '#64748b'];
    const total = items.reduce((a, b) => a + Number(b.total_customers || 0), 0) || 1;
    const stacked = width < 310;

    const cx = stacked ? (width / 2) : Math.min(width * 0.27, 94);
    const cy = stacked ? Math.min(72, height * 0.34) : (height / 2);
    const outerR = stacked ? Math.min(54, cy - 8) : Math.min(cy - 14, 76);
    const innerR = outerR * 0.64;

    let startAngle = -Math.PI / 2;
    items.forEach((item, idx) => {
      const val = Number(item.total_customers || 0);
      const slice = (val / total) * Math.PI * 2;
      ctx.beginPath();
      ctx.arc(cx, cy, outerR, startAngle, startAngle + slice);
      ctx.arc(cx, cy, innerR, startAngle + slice, startAngle, true);
      ctx.closePath();
      ctx.fillStyle = colors[idx % colors.length];
      ctx.fill();
      ctx.strokeStyle = '#ffffff';
      ctx.lineWidth = 2;
      ctx.stroke();
      startAngle += slice;
    });

    // Center label
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.fillStyle = light ? '#0f172a' : '#f8fafc';
    ctx.font = stacked ? '800 18px "Plus Jakarta Sans", "Inter", sans-serif' : '800 22px "Plus Jakarta Sans", "Inter", sans-serif';
    ctx.fillText(String(total), cx, cy - 6);
    ctx.fillStyle = light ? '#64748b' : '#94a3b8';
    ctx.font = stacked ? '600 9.5px "Plus Jakarta Sans", "Inter", sans-serif' : '600 10.5px "Plus Jakarta Sans", "Inter", sans-serif';
    ctx.fillText('PELANGGAN', cx, cy + 10);

    if (stacked) {
      const startY = cy + outerR + 18;
      const colW = width / 2;
      items.slice(0, 6).forEach((item, idx) => {
        const col = idx % 2;
        const row = Math.floor(idx / 2);
        const x = col * colW + 4;
        const y = startY + row * 24;
        if (y > height - 10) return;
        ctx.fillStyle = colors[idx % colors.length];
        ctx.beginPath();
        ctx.roundRect(x, y - 4, 8, 8, 2);
        ctx.fill();
        ctx.textAlign = 'left';
        ctx.textBaseline = 'middle';
        ctx.fillStyle = light ? '#0f172a' : '#e2e8f0';
        ctx.font = '600 10.5px "Plus Jakarta Sans", "Inter", sans-serif';
        const nm = (item.name || '').length > 12 ? item.name.slice(0, 11) + '…' : (item.name || '-');
        ctx.fillText(`${nm} (${item.total_customers})`, x + 12, y);
      });
      return;
    }

    // Legend on right
    const lx = cx + outerR + 26;
    const startY = Math.max(22, cy - (items.length * 26) / 2);
    ctx.textAlign = 'left';
    items.forEach((item, idx) => {
      const y = startY + idx * 27;
      ctx.fillStyle = colors[idx % colors.length];
      ctx.beginPath();
      ctx.roundRect(lx, y - 5, 10, 10, 3);
      ctx.fill();

      ctx.fillStyle = light ? '#0f172a' : '#e2e8f0';
      ctx.font = '600 12px "Plus Jakarta Sans", "Inter", sans-serif';
      const label = (item.name || '').length > 23 ? item.name.slice(0, 22) + '…' : item.name;
      ctx.fillText(label, lx + 16, y);

      ctx.fillStyle = light ? '#64748b' : '#94a3b8';
      ctx.font = '500 11px "Plus Jakarta Sans", "Inter", sans-serif';
      ctx.fillText(`${item.total_customers} org`, lx + 16, y + 13);
    });
  }

  /**
   * Real-time NOC Traffic Oscilloscope (Download RX vs Upload TX)
   */
  function renderLiveTrafficChart(canvas, rxSeries = [], txSeries = [], heightPx = 210) {
    if (!canvas || !rxSeries.length) return;
    const { ctx, width, height } = setupCanvas(canvas, heightPx);
    const light = isLight();
    const pad = { top: 18, right: 16, bottom: 26, left: 52 };
    const cw = width - pad.left - pad.right;
    const ch = height - pad.top - pad.bottom;

    const maxV = Math.max(500, ...rxSeries, ...txSeries) * 1.18;
    ctx.clearRect(0, 0, width, height);

    for (let i = 0; i <= 4; i++) {
      const y = pad.top + (ch / 4) * i;
      const val = Math.round(maxV - (maxV / 4) * i);
      ctx.strokeStyle = light ? 'rgba(15,23,42,0.08)' : 'rgba(148,163,184,0.1)';
      ctx.beginPath();
      ctx.moveTo(pad.left, y);
      ctx.lineTo(width - pad.right, y);
      ctx.stroke();

      ctx.fillStyle = light ? '#64748b' : '#94a3b8';
      ctx.font = '10.5px "JetBrains Mono", monospace';
      ctx.textAlign = 'right';
      ctx.textBaseline = 'middle';
      ctx.fillText(val + 'M', pad.left - 8, y);
    }

    const drawSeries = (series, strokeColor, fillTop) => {
      const n = series.length;
      const xAt = (i) => pad.left + (n > 1 ? (cw / (n - 1)) * i : cw);
      const yAt = (v) => pad.top + ch - (v / maxV) * ch;

      const grad = ctx.createLinearGradient(0, pad.top, 0, pad.top + ch);
      grad.addColorStop(0, fillTop);
      grad.addColorStop(1, 'rgba(0,0,0,0)');

      ctx.beginPath();
      ctx.moveTo(xAt(0), pad.top + ch);
      series.forEach((v, i) => ctx.lineTo(xAt(i), yAt(v)));
      ctx.lineTo(xAt(n - 1), pad.top + ch);
      ctx.closePath();
      ctx.fillStyle = grad;
      ctx.fill();

      ctx.beginPath();
      series.forEach((v, i) => i === 0 ? ctx.moveTo(xAt(i), yAt(v)) : ctx.lineTo(xAt(i), yAt(v)));
      ctx.strokeStyle = strokeColor;
      ctx.lineWidth = 2.2;
      ctx.stroke();
    };

    drawSeries(rxSeries, '#ea580c', 'rgba(249, 115, 22, 0.16)');
    drawSeries(txSeries, '#10b981', 'rgba(16, 185, 129, 0.14)');

    // Legend
    ctx.font = '600 11px "Plus Jakarta Sans", "Inter", sans-serif';
    ctx.textAlign = 'left';
    ctx.fillStyle = '#ea580c';
    ctx.fillText(`● Download (RX): ${rxSeries[rxSeries.length - 1]} Mbps`, pad.left + 8, height - 10);
    ctx.fillStyle = '#059669';
    ctx.fillText(`● Upload (TX): ${txSeries[txSeries.length - 1]} Mbps`, pad.left + 195, height - 10);
  }

  /**
   * Interactive FTTH OLT -> ODP Fiber Network Topology Map (SVG)
   */
  function renderFtthMap(container, odps = [], selectedId = null, onSelect = null) {
    if (!container) return;
    const coreX = 50, coreY = 48;

    const statusColor = (st) => st === 'critical' ? '#f43f5e' : (st === 'warning' ? '#f59e0b' : '#10b981');

    let linesSvg = '';
    let nodesSvg = '';

    odps.forEach((o) => {
      const x = Number(o.map_x || 50);
      const y = Number(o.map_y || 50);
      const color = statusColor(o.status);
      const isSel = Number(selectedId) === Number(o.id);

      linesSvg += `
        <line x1="${coreX}%" y1="${coreY}%" x2="${x}%" y2="${y}%"
              stroke="${color}" stroke-opacity="${isSel ? '0.95' : '0.42'}"
              stroke-width="${isSel ? '2.8' : '1.7'}" stroke-dasharray="6 4" />`;

      nodesSvg += `
        <g class="ftth-node" data-odp-id="${o.id}" style="cursor:pointer;">
          <circle cx="${x}%" cy="${y}%" r="${isSel ? 22 : 16}" fill="${color}" fill-opacity="0.18" stroke="${color}" stroke-width="${isSel ? 2.5 : 1.5}" />
          <circle cx="${x}%" cy="${y}%" r="6" fill="${color}" />
          <text x="${x}%" y="${y + 7.5}%" text-anchor="middle" fill="#0f172a" font-size="11" font-weight="700">${o.code}</text>
          <text x="${x}%" y="${y + 11.5}%" text-anchor="middle" fill="#64748b" font-size="9.5">${o.used_ports}/${o.total_ports} Port • ${o.avg_rx_dbm} dBm</text>
        </g>`;
    });

    container.innerHTML = `
      <svg width="100%" height="100%" style="display:block;">
        ${linesSvg}
        <g>
          <circle cx="${coreX}%" cy="${coreY}%" r="28" fill="rgba(249,115,22,0.12)" stroke="#ea580c" stroke-width="2" />
          <circle cx="${coreX}%" cy="${coreY}%" r="12" fill="#ea580c" />
          <text x="${coreX}%" y="${coreY - 8.5}%" text-anchor="middle" fill="#c2410c" font-size="11.5" font-weight="800">CORE OLT POP</text>
          <text x="${coreX}%" y="${coreY + 10.5}%" text-anchor="middle" fill="#475569" font-size="10">10G Uplink Backbone</text>
        </g>
        ${nodesSvg}
      </svg>
      <div style="position:absolute;top:14px;left:16px;display:flex;gap:12px;background:rgba(255,255,255,0.92);padding:7px 12px;border-radius:10px;border:1px solid #e2e8f0;font-size:11.5px;color:#334155;box-shadow:0 2px 8px rgba(15,23,42,0.06);">
        <span><b style="color:#10b981;">●</b> Healthy</span>
        <span><b style="color:#f59e0b;">●</b> Warning / High Load</span>
        <span><b style="color:#f43f5e;">●</b> Critical (&lt;-25 dBm)</span>
      </div>
    `;

    if (typeof onSelect === 'function') {
      container.querySelectorAll('.ftth-node').forEach(el => {
        el.addEventListener('click', () => onSelect(Number(el.getAttribute('data-odp-id'))));
      });
    }
  }

  return { renderRevenueChart, renderDonutChart, renderLiveTrafficChart, renderFtthMap };
})();
