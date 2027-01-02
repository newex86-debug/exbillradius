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
    const width = canvas.parentElement ? canvas.parentElement.clientWidth : 600;
    canvas.style.width = width + 'px';
    canvas.style.height = heightPx + 'px';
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
   * Executive Revenue, Expense & 3-Month AI Forecast Chart (HiDPI + Interactive Hover Crosshair)
   */
  function drawSmoothCurve(ctx, pts) {
    if (!pts.length) return;
    ctx.moveTo(pts[0].x, pts[0].y);
    if (pts.length === 1) return;
    if (pts.length === 2) {
      ctx.lineTo(pts[1].x, pts[1].y);
      return;
    }
    for (let i = 0; i < pts.length - 1; i++) {
      const p0 = pts[Math.max(0, i - 1)];
      const p1 = pts[i];
      const p2 = pts[i + 1];
      const p3 = pts[Math.min(pts.length - 1, i + 2)];
      const cp1x = p1.x + (p2.x - p0.x) / 6;
      const cp1y = p1.y + (p2.y - p0.y) / 6;
      const cp2x = p2.x - (p3.x - p1.x) / 6;
      const cp2y = p2.y - (p3.y - p1.y) / 6;
      ctx.bezierCurveTo(cp1x, cp1y, cp2x, cp2y, p2.x, p2.y);
    }
  }

  function renderRevenueChart(canvas, history = [], projections = [], heightPx = 256) {
    if (!canvas || !history.length) return;

    const fullFmtRp = (v) => 'Rp ' + Math.round(Number(v || 0)).toLocaleString('id-ID');
    const labels = [...history.map(h => h.label), ...projections.map(p => p.label + ' *')];
    const revVals = [...history.map(h => Number(h.revenue || 0)), ...projections.map(() => null)];
    const expVals = [...history.map(h => Number(h.expense || 0)), ...projections.map(() => null)];
    const projVals = [
      ...history.map((h, i) => i === history.length - 1 ? Number(h.billed || h.revenue || 0) : null),
      ...projections.map(p => Number(p.predicted_revenue || 0))
    ];

    const stateRef = canvas._revChartState || { hoverIdx: -1 };
    stateRef.history = history;
    stateRef.projections = projections;
    stateRef.heightPx = heightPx;
    canvas._revChartState = stateRef;

    const paint = (hoverIdx = -1) => {
      const { ctx, width, height } = setupCanvas(canvas, heightPx);
      const allNums = [...revVals, ...expVals, ...projVals].filter(v => v !== null);
      const maxVal = Math.max(1000000, ...allNums) * 1.18;

      const pad = { top: 30, right: 20, bottom: 38, left: 58 };
      const cw = Math.max(160, width - pad.left - pad.right);
      const ch = Math.max(100, height - pad.top - pad.bottom);
      const n = labels.length;
      const slotW = cw / Math.max(1, n);
      const xAt = (i) => pad.left + slotW * i + slotW / 2;
      const yAt = (v) => pad.top + ch - Math.max(0, Math.min(1, v / maxVal)) * ch;

      stateRef.pad = pad;
      stateRef.cw = cw;
      stateRef.slotW = slotW;
      stateRef.n = n;

      ctx.clearRect(0, 0, width, height);

      // Forecast shaded backdrop zone
      if (projections.length > 0 && history.length < n) {
        const zoneX = pad.left + slotW * history.length;
        const zoneW = (pad.left + cw) - zoneX;
        const fGrad = ctx.createLinearGradient(zoneX, pad.top, zoneX, pad.top + ch);
        fGrad.addColorStop(0, 'rgba(249, 115, 22, 0.08)');
        fGrad.addColorStop(1, 'rgba(249, 115, 22, 0.015)');
        ctx.save();
        ctx.fillStyle = fGrad;
        ctx.beginPath();
        if (ctx.roundRect) ctx.roundRect(zoneX, pad.top, zoneW, ch, [10, 10, 0, 0]);
        else ctx.rect(zoneX, pad.top, zoneW, ch);
        ctx.fill();

        // Divider hairline at forecast boundary
        ctx.setLineDash([4, 4]);
        ctx.strokeStyle = 'rgba(249, 115, 22, 0.35)';
        ctx.lineWidth = 1;
        ctx.beginPath();
        ctx.moveTo(zoneX, pad.top + 4);
        ctx.lineTo(zoneX, pad.top + ch);
        ctx.stroke();
        ctx.restore();

        // Subtle zone pill
        ctx.save();
        ctx.font = '700 9.5px "JetBrains Mono", "Inter", sans-serif';
        const pillText = 'PROYEKSI';
        const pillW = ctx.measureText(pillText).width + 14;
        const pillX = Math.max(zoneX + 6, zoneX + zoneW - pillW - 8);
        ctx.fillStyle = 'rgba(249, 115, 22, 0.14)';
        ctx.beginPath();
        if (ctx.roundRect) ctx.roundRect(pillX, pad.top + 6, pillW, 18, 9);
        else ctx.rect(pillX, pad.top + 6, pillW, 18);
        ctx.fill();
        ctx.fillStyle = '#ea580c';
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.fillText(pillText, pillX + pillW / 2, pad.top + 15);
        ctx.restore();
      }

      // Horizontal Gridlines & Y Labels
      const steps = 4;
      ctx.font = '500 10.5px "JetBrains Mono", "Plus Jakarta Sans", sans-serif';
      ctx.textAlign = 'right';
      ctx.textBaseline = 'middle';
      for (let i = 0; i <= steps; i++) {
        const y = pad.top + (ch / steps) * i;
        const val = maxVal - (maxVal / steps) * i;
        ctx.strokeStyle = i === steps ? 'rgba(15, 23, 42, 0.12)' : 'rgba(15, 23, 42, 0.055)';
        ctx.lineWidth = 1;
        ctx.beginPath();
        ctx.moveTo(pad.left, y);
        ctx.lineTo(pad.left + cw, y);
        ctx.stroke();

        ctx.fillStyle = '#64748b';
        ctx.fillText(i === steps ? '0' : fmtShortRp(val), pad.left - 10, y);
      }

      // Active Hover Column Highlight
      if (hoverIdx >= 0 && hoverIdx < n) {
        const hx = xAt(hoverIdx);
        ctx.save();
        ctx.fillStyle = 'rgba(15, 23, 42, 0.035)';
        ctx.fillRect(pad.left + slotW * hoverIdx, pad.top, slotW, ch);
        ctx.setLineDash([3, 3]);
        ctx.strokeStyle = 'rgba(15, 23, 42, 0.25)';
        ctx.lineWidth = 1;
        ctx.beginPath();
        ctx.moveTo(hx, pad.top);
        ctx.lineTo(hx, pad.top + ch);
        ctx.stroke();
        ctx.restore();
      }

      // Expense Gradient Bars (Beban Ops)
      const barW = Math.min(20, Math.max(8, slotW * 0.34));
      expVals.forEach((v, i) => {
        if (v === null || v <= 0) return;
        const x = xAt(i) - barW / 2;
        const y = yAt(v);
        const bh = Math.max(2, pad.top + ch - y);
        const bGrad = ctx.createLinearGradient(0, y, 0, pad.top + ch);
        bGrad.addColorStop(0, hoverIdx === i ? 'rgba(225, 29, 72, 0.62)' : 'rgba(225, 29, 72, 0.40)');
        bGrad.addColorStop(1, 'rgba(225, 29, 72, 0.08)');
        ctx.fillStyle = bGrad;
        ctx.beginPath();
        if (ctx.roundRect) ctx.roundRect(x, y, barW, bh, [5, 5, 0, 0]);
        else ctx.rect(x, y, barW, bh);
        ctx.fill();

        // Crisp top bar cap
        ctx.fillStyle = hoverIdx === i ? '#be123c' : 'rgba(225, 29, 72, 0.72)';
        ctx.fillRect(x + 1, y, barW - 2, 2);
      });

      // Revenue Smooth Area & Line (Omzet Lunas)
      const revPoints = revVals.map((v, i) => v !== null ? { i, x: xAt(i), y: yAt(v), v } : null).filter(Boolean);
      if (revPoints.length > 0) {
        if (revPoints.length > 1) {
          const grad = ctx.createLinearGradient(0, pad.top, 0, pad.top + ch);
          grad.addColorStop(0, 'rgba(15, 23, 42, 0.16)');
          grad.addColorStop(0.75, 'rgba(15, 23, 42, 0.03)');
          grad.addColorStop(1, 'rgba(15, 23, 42, 0.00)');

          ctx.beginPath();
          drawSmoothCurve(ctx, revPoints);
          ctx.lineTo(revPoints[revPoints.length - 1].x, pad.top + ch);
          ctx.lineTo(revPoints[0].x, pad.top + ch);
          ctx.closePath();
          ctx.fillStyle = grad;
          ctx.fill();

          ctx.beginPath();
          drawSmoothCurve(ctx, revPoints);
          ctx.strokeStyle = '#0f172a';
          ctx.lineWidth = 2.6;
          ctx.lineJoin = 'round';
          ctx.lineCap = 'round';
          ctx.stroke();
        }

        revPoints.forEach((pt, idx) => {
          const isHov = hoverIdx === pt.i;
          ctx.beginPath();
          ctx.arc(pt.x, pt.y, isHov ? 5.8 : 4.0, 0, Math.PI * 2);
          ctx.fillStyle = isHov ? '#f97316' : '#0f172a';
          ctx.fill();
          ctx.strokeStyle = '#ffffff';
          ctx.lineWidth = 2;
          ctx.stroke();

          // Highlight value pill on peak historical month (only when not hovering)
          if (hoverIdx < 0 && idx === 0 || (hoverIdx < 0 && pt.v === Math.max(...revPoints.map(r => r.v)) && idx !== revPoints.length - 1)) {
            if (pt.v === Math.max(...revPoints.map(r => r.v)) && pt.v > 0) {
              ctx.save();
              ctx.font = '700 10px "JetBrains Mono", sans-serif';
              const lbl = fmtShortRp(pt.v);
              const lw = ctx.measureText(lbl).width + 10;
              ctx.fillStyle = '#0f172a';
              ctx.beginPath();
              if (ctx.roundRect) ctx.roundRect(pt.x - lw / 2, pt.y - 22, lw, 16, 6);
              else ctx.rect(pt.x - lw / 2, pt.y - 22, lw, 16);
              ctx.fill();
              ctx.fillStyle = '#ffffff';
              ctx.textAlign = 'center';
              ctx.textBaseline = 'middle';
              ctx.fillText(lbl, pt.x, pt.y - 14);
              ctx.restore();
            }
          }
        });
      }

      // Forecast Smooth Curve & Glowing Nodes (Proyeksi)
      const projPoints = projVals.map((v, i) => v !== null ? { i, x: xAt(i), y: yAt(v), v } : null).filter(Boolean);
      if (projPoints.length > 1) {
        const pGrad = ctx.createLinearGradient(0, pad.top, 0, pad.top + ch);
        pGrad.addColorStop(0, 'rgba(249, 115, 22, 0.16)');
        pGrad.addColorStop(1, 'rgba(249, 115, 22, 0.00)');

        ctx.beginPath();
        drawSmoothCurve(ctx, projPoints);
        ctx.lineTo(projPoints[projPoints.length - 1].x, pad.top + ch);
        ctx.lineTo(projPoints[0].x, pad.top + ch);
        ctx.closePath();
        ctx.fillStyle = pGrad;
        ctx.fill();

        ctx.save();
        ctx.setLineDash([6, 4]);
        ctx.beginPath();
        drawSmoothCurve(ctx, projPoints);
        ctx.strokeStyle = '#f97316';
        ctx.lineWidth = 2.6;
        ctx.lineCap = 'round';
        ctx.stroke();
        ctx.restore();

        // Anchor ring at current month billed/target
        const anchor = projPoints[0];
        ctx.beginPath();
        ctx.arc(anchor.x, anchor.y, 4.2, 0, Math.PI * 2);
        ctx.fillStyle = '#ffffff';
        ctx.fill();
        ctx.strokeStyle = '#f97316';
        ctx.lineWidth = 2.2;
        ctx.stroke();

        projPoints.slice(1).forEach((pt) => {
          const isHov = hoverIdx === pt.i;
          ctx.beginPath();
          ctx.arc(pt.x, pt.y, isHov ? 6.2 : 4.5, 0, Math.PI * 2);
          ctx.fillStyle = '#f97316';
          ctx.fill();
          ctx.strokeStyle = '#ffffff';
          ctx.lineWidth = 2;
          ctx.stroke();

          if (hoverIdx < 0) {
            ctx.save();
            ctx.font = '700 10px "JetBrains Mono", sans-serif';
            ctx.fillStyle = '#c2410c';
            ctx.textAlign = 'center';
            ctx.textBaseline = 'bottom';
            ctx.fillText(fmtShortRp(pt.v), pt.x, pt.y - 7);
            ctx.restore();
          }
        });
      }

      // X-axis labels cleanly fitted inside each column slot (zero clipping!)
      const compactLbl = slotW < 64;
      ctx.font = compactLbl ? '600 10px "Plus Jakarta Sans", "Inter", sans-serif' : '600 11px "Plus Jakarta Sans", "Inter", sans-serif';
      ctx.textAlign = 'center';
      ctx.textBaseline = 'top';
      labels.forEach((lbl, i) => {
        const isForecast = i >= history.length;
        const txt = compactLbl ? String(lbl).replace(/\s+20(\d{2})/, " '$1").replace(/\s+\*/, '*') : String(lbl);
        ctx.fillStyle = hoverIdx === i ? '#0f172a' : (isForecast ? '#c2410c' : '#64748b');
        ctx.fillText(txt, xAt(i), pad.top + ch + 11);
      });

      // Update floating HTML tooltip
      const parent = canvas.parentElement;
      if (parent) {
        let tip = parent.querySelector('.chart-hover-tip');
        if (hoverIdx >= 0 && hoverIdx < n) {
          if (!tip) {
            tip = document.createElement('div');
            tip.className = 'chart-hover-tip';
            parent.appendChild(tip);
          }
          const isForecast = hoverIdx >= history.length;
          const hItem = !isForecast ? history[hoverIdx] : null;
          const pItem = isForecast ? projections[hoverIdx - history.length] : null;
          let rowsHtml = '';
          if (hItem) {
            const rev = Number(hItem.revenue || 0);
            const exp = Number(hItem.expense || 0);
            const net = rev - exp;
            rowsHtml = `
              <div style="display:flex;justify-content:space-between;gap:14px;"><span><i style="color:#94a3b8;">●</i> Omzet Lunas</span><b class="mono">${fullFmtRp(rev)}</b></div>
              <div style="display:flex;justify-content:space-between;gap:14px;"><span><i style="color:#fb7185;">●</i> Beban Ops</span><b class="mono" style="color:#fda4af;">${fullFmtRp(exp)}</b></div>
              <div style="display:flex;justify-content:space-between;gap:14px;padding-top:4px;margin-top:4px;border-top:1px solid rgba(255,255,255,0.12);"><span>Net Profit</span><b class="mono" style="color:#34d399;">${fullFmtRp(net)}</b></div>
            `;
          } else if (pItem) {
            rowsHtml = `
              <div style="display:flex;justify-content:space-between;gap:14px;"><span><i style="color:#fb923c;">●</i> Estimasi Omzet</span><b class="mono" style="color:#fdba74;">${fullFmtRp(pItem.predicted_revenue || 0)}</b></div>
            `;
          }
          tip.innerHTML = `<div style="font-weight:700;margin-bottom:5px;font-size:11.5px;color:#fff;">${labels[hoverIdx]}${isForecast ? ' (Proyeksi)' : ''}</div>${rowsHtml}`;
          tip.style.display = 'block';
          const hx = xAt(hoverIdx);
          const placeLeft = hx > width * 0.62;
          tip.style.left = placeLeft ? 'auto' : (Math.min(width - 190, hx + 14) + 'px');
          tip.style.right = placeLeft ? (Math.max(10, width - hx + 14) + 'px') : 'auto';
          tip.style.top = '12px';
        } else if (tip) {
          tip.style.display = 'none';
        }
      }
    };

    paint(-1);

    if (!canvas._revListenersBound) {
      canvas._revListenersBound = true;
      canvas.style.cursor = 'crosshair';
      canvas.addEventListener('mousemove', (e) => {
        const s = canvas._revChartState;
        if (!s || !s.slotW) return;
        const rect = canvas.getBoundingClientRect();
        const x = e.clientX - rect.left;
        const idx = Math.floor((x - s.pad.left) / s.slotW);
        const clamped = (idx >= 0 && idx < s.n) ? idx : -1;
        if (s.hoverIdx !== clamped) {
          s.hoverIdx = clamped;
          s.paintFn(clamped);
        }
      });
      canvas.addEventListener('mouseleave', () => {
        const s = canvas._revChartState;
        if (s && s.hoverIdx !== -1) {
          s.hoverIdx = -1;
          s.paintFn(-1);
        }
      });
      window.addEventListener('resize', () => {
        if (document.body.contains(canvas) && canvas._revChartState?.paintFn) {
          canvas._revChartState.paintFn(canvas._revChartState.hoverIdx ?? -1);
        }
      });
    }
    stateRef.paintFn = paint;
  }

  /**
   * Executive Donut Chart for Package Distribution
   */
  function renderDonutChart(canvas, items = [], heightPx = 215) {
    if (!canvas || !items.length) return;
    const { ctx, width, height } = setupCanvas(canvas, heightPx);
    const light = isLight();
    const colors = ['#1e293b', '#2c5282', '#16654e', '#8a5a14', '#55457a', '#64748b'];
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

    drawSeries(rxSeries, '#1e293b', 'rgba(30, 41, 59, 0.14)');
    drawSeries(txSeries, '#16654e', 'rgba(22, 101, 78, 0.12)');

    // Legend
    ctx.font = '600 11px "Plus Jakarta Sans", "Inter", sans-serif';
    ctx.textAlign = 'left';
    ctx.fillStyle = '#1e293b';
    ctx.fillText(`● Download (RX): ${rxSeries[rxSeries.length - 1]} Mbps`, pad.left + 8, height - 10);
    ctx.fillStyle = '#16654e';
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
          <circle cx="${coreX}%" cy="${coreY}%" r="28" fill="rgba(30,41,59,0.08)" stroke="#1e293b" stroke-width="2" />
          <circle cx="${coreX}%" cy="${coreY}%" r="12" fill="#1e293b" />
          <text x="${coreX}%" y="${coreY - 8.5}%" text-anchor="middle" fill="#0f172a" font-size="11.5" font-weight="800">CORE OLT POP</text>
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
