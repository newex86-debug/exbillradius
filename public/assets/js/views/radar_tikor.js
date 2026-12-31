/**
 * VizBill — Radar Tikor GPS (ODP, Pelanggan, Belum Bayar & Pencari Terdekat)
 * Interactive HiDPI Web Mercator Geo-Radar Canvas + Optional OSM Tile Underlay + Haversine Nearest Engine
 */
import {
  api,
  fmtRp,
  esc,
  escJs,
  statusBadge,
  opticalBadge,
  toast,
  openModal,
  closeModal,
  navigate,
  parseGeoCoordPair,
} from './shared.js?v=11.76';

const _tileCache = new Map();
let _radarRaf = null;

const _radarState = {
  data: null,
  lastPopKey: '__init__',
  zoom: 13.5,
  viewLat: -6.2615,
  viewLng: 106.8195,
  centerLat: -6.2615,
  centerLng: 106.8195,
  centerLabel: 'Pusat Jaringan POP',
  radiusM: 2000, // 0 = semua
  area: 'all',
  q: '',
  missingOnly: false,
  osmMode: false,
  pickMode: false,
  rightTab: 'odp', // 'odp' | 'unpaid' | 'all'
  layers: {
    odp: true,
    paid: true,
    unpaid: true,
    links: true,
  },
  selected: null, // { type: 'odp'|'customer', id: number }
  hovered: null,
  lastClickLat: null,
  lastClickLng: null,
  hitBoxes: [],
  el: null,
};

function haversineM(lat1, lng1, lat2, lng2) {
  const R = 6371000;
  const toRad = d => (d * Math.PI) / 180;
  const dLat = toRad(lat2 - lat1);
  const dLng = toRad(lng2 - lng1);
  const a = Math.sin(dLat / 2) ** 2
    + Math.cos(toRad(lat1)) * Math.cos(toRad(lat2)) * (Math.sin(dLng / 2) ** 2);
  return R * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(Math.max(0, 1 - a)));
}

function fmtDist(m) {
  if (m === null || m === undefined || !Number.isFinite(m)) return '-';
  if (m < 1000) return `${Math.round(m)} m`;
  return `${(m / 1000).toFixed(2)} km`;
}

function parseCoordInput(raw) {
  const res = parseGeoCoordPair(raw);
  return res ? { lat: Number(res.lat.toFixed(7)), lng: Number(res.lng.toFixed(7)) } : null;
}

function lngToWorldX(lng, zoom) {
  return ((lng + 180) / 360) * 256 * Math.pow(2, zoom);
}

function latToWorldY(lat, zoom) {
  const clamped = Math.max(-85.05, Math.min(85.05, lat));
  const rad = (clamped * Math.PI) / 180;
  const merc = Math.log(Math.tan(Math.PI / 4 + rad / 2));
  return (0.5 - merc / (2 * Math.PI)) * 256 * Math.pow(2, zoom);
}

function worldToLngLat(wx, wy, zoom) {
  const ws = 256 * Math.pow(2, zoom);
  const lng = (wx / ws) * 360 - 180;
  const n = Math.PI - (2 * Math.PI * wy) / ws;
  const lat = (180 / Math.PI) * Math.atan(0.5 * (Math.exp(n) - Math.exp(-n)));
  return { lat: Number(lat.toFixed(7)), lng: Number(lng.toFixed(7)) };
}

function projectPt(lat, lng, width, height) {
  const cx = lngToWorldX(_radarState.viewLng, _radarState.zoom);
  const cy = latToWorldY(_radarState.viewLat, _radarState.zoom);
  return {
    x: width / 2 + (lngToWorldX(lng, _radarState.zoom) - cx),
    y: height / 2 + (latToWorldY(lat, _radarState.zoom) - cy),
  };
}

function unprojectPx(sx, sy, width, height) {
  const cx = lngToWorldX(_radarState.viewLng, _radarState.zoom);
  const cy = latToWorldY(_radarState.viewLat, _radarState.zoom);
  return worldToLngLat(cx + (sx - width / 2), cy + (sy - height / 2), _radarState.zoom);
}

function metersPerPx(lat, zoom) {
  return (156543.03392 * Math.cos((lat * Math.PI) / 180)) / Math.pow(2, zoom);
}

function getFilteredDataset() {
  const d = _radarState.data;
  if (!d) return { odps: [], customers: [], nearestOdps: [], nearestUnpaid: [], nearestAll: [], missingCusts: [] };

  const q = _radarState.q.toLowerCase().trim();
  const area = _radarState.area;
  const cLat = _radarState.centerLat;
  const cLng = _radarState.centerLng;
  const radLimit = _radarState.radiusM > 0 ? _radarState.radiusM : Infinity;

  const matchText = (fields) => !q || fields.some(v => String(v || '').toLowerCase().includes(q));
  const matchArea = (a) => area === 'all' || String(a || '').toLowerCase() === area.toLowerCase();

  const odps = (d.odps || []).filter(o =>
    matchArea(o.area) && matchText([o.code, o.name, o.area, o.address, o.olt_name, o.odc_code])
  ).map(o => {
    const dist = o.has_gps ? haversineM(cLat, cLng, Number(o.lat), Number(o.lng)) : null;
    return { ...o, _dist: dist, _est_cable: dist !== null ? Math.round(dist * 1.15) : null };
  });

  const allCustomers = (d.customers || []).filter(c => {
    if (!matchArea(c.area)) return false;
    if (_radarState.missingOnly && c.has_gps) return false;
    return matchText([c.full_name, c.customer_code, c.phone, c.area, c.address, c.odp_code, c.pppoe_username, c.ont_serial, c.ont_name]);
  }).map(c => {
    const hasPos = c.lat !== null && c.lat !== undefined && c.lat !== '' && c.lng !== null && c.lng !== undefined && c.lng !== '' && Number.isFinite(Number(c.lat)) && Number.isFinite(Number(c.lng));
    const dist = hasPos ? haversineM(cLat, cLng, Number(c.lat), Number(c.lng)) : null;
    return { ...c, _hasPos: hasPos, _dist: dist };
  });

  const nearestOdps = odps
    .filter(o => o.has_gps && o._dist !== null && o._dist <= radLimit)
    .sort((a, b) => a._dist - b._dist);

  const nearestUnpaid = allCustomers
    .filter(c => c.needs_billing && c._hasPos && c._dist !== null && c._dist <= radLimit)
    .sort((a, b) => a._dist - b._dist);

  const nearestAll = allCustomers
    .filter(c => c._hasPos && c._dist !== null && c._dist <= radLimit)
    .sort((a, b) => a._dist - b._dist);

  const missingCusts = allCustomers.filter(c => !c.has_gps);

  return { odps, customers: allCustomers, nearestOdps, nearestUnpaid, nearestAll, missingCusts };
}

function radarFitBounds(preserveCenter = true, maxClusterKm = 0) {
  const ds = getFilteredDataset();
  let pts = [];
  ds.odps.forEach(o => { if (o.has_gps) pts.push({ lat: Number(o.lat), lng: Number(o.lng) }); });
  ds.customers.forEach(c => { if (c._hasPos) pts.push({ lat: Number(c.lat), lng: Number(c.lng) }); });
  if (maxClusterKm > 0 && dCenterValid() && pts.length > 0) {
    const nearby = pts.filter(p => haversineM(_radarState.centerLat, _radarState.centerLng, p.lat, p.lng) <= maxClusterKm * 1000);
    if (nearby.length > 0) pts = nearby;
  }
  if (!pts.length) {
    if (dCenterValid()) {
      _radarState.viewLat = _radarState.centerLat;
      _radarState.viewLng = _radarState.centerLng;
      _radarState.zoom = 14.2;
    }
    drawRadarCanvas();
    return;
  }
  let minLat = 90, maxLat = -90, minLng = 180, maxLng = -180;
  pts.forEach(p => {
    if (p.lat < minLat) minLat = p.lat;
    if (p.lat > maxLat) maxLat = p.lat;
    if (p.lng < minLng) minLng = p.lng;
    if (p.lng > maxLng) maxLng = p.lng;
  });
  if (!preserveCenter) {
    _radarState.centerLat = Number(((minLat + maxLat) / 2).toFixed(6));
    _radarState.centerLng = Number(((minLng + maxLng) / 2).toFixed(6));
    const badge = document.getElementById('radarCenterCoordBadge');
    if (badge) badge.textContent = `${_radarState.centerLabel} (${_radarState.centerLat.toFixed(5)}, ${_radarState.centerLng.toFixed(5)})`;
    renderRightSidebar();
  }
  _radarState.viewLat = (minLat + maxLat) / 2;
  _radarState.viewLng = (minLng + maxLng) / 2;

  // True Web Mercator pixel fit against rendered canvas size
  const canvas = document.getElementById('radarCanvas');
  const rect = canvas?.getBoundingClientRect?.() || { width: 760, height: 520 };
  const availW = Math.max(260, (rect.width || 760) - 96);
  const availH = Math.max(220, (rect.height || 520) - 96);
  const dxZ0 = Math.max(1e-6, Math.abs(lngToWorldX(maxLng, 0) - lngToWorldX(minLng, 0)));
  const dyZ0 = Math.max(1e-6, Math.abs(latToWorldY(minLat, 0) - latToWorldY(maxLat, 0)));
  let z = 14.2;
  if (pts.length > 1 && (dxZ0 > 1e-5 || dyZ0 > 1e-5)) {
    const zx = Math.log2(availW / dxZ0);
    const zy = Math.log2(availH / dyZ0);
    z = Math.max(6.0, Math.min(16.2, Math.min(zx, zy) - 0.15));
  }
  _radarState.zoom = Number(z.toFixed(2));
  drawRadarCanvas();
}

function dCenterValid() {
  return Number.isFinite(_radarState.centerLat) && Number.isFinite(_radarState.centerLng);
}

function loadOsmTile(z, tx, ty) {
  const maxT = Math.pow(2, z);
  const wx = ((tx % maxT) + maxT) % maxT;
  if (ty < 0 || ty >= maxT) return null;
  const key = `${z}/${wx}/${ty}`;
  const cached = _tileCache.get(key);
  if (cached) return cached;
  const img = new Image();
  const entry = { img, status: 'loading' };
  _tileCache.set(key, entry);
  const sub = ['a', 'b', 'c'][(wx + ty) % 3];
  img.onload = () => {
    entry.status = 'ok';
    drawRadarCanvas();
  };
  img.onerror = () => {
    entry.status = 'err';
  };
  img.src = `https://${sub}.tile.openstreetmap.org/${z}/${wx}/${ty}.png`;
  return entry;
}

function drawRoundedRect(ctx, x, y, w, h, r) {
  ctx.beginPath();
  ctx.moveTo(x + r, y);
  ctx.arcTo(x + w, y, x + w, y + h, r);
  ctx.arcTo(x + w, y + h, x, y + h, r);
  ctx.arcTo(x, y + h, x, y, r);
  ctx.arcTo(x, y, x + w, y, r);
  ctx.closePath();
}

function drawRadarCanvas(ts = 0) {
  const canvas = document.getElementById('radarCanvas');
  if (!canvas) return;
  const rect = canvas.getBoundingClientRect();
  if (rect.width < 20 || rect.height < 20) return;

  const dpr = Math.min(window.devicePixelRatio || 1, 2);
  const cw = Math.round(rect.width * dpr);
  const ch = Math.round(rect.height * dpr);
  if (canvas.width !== cw || canvas.height !== ch) {
    canvas.width = cw;
    canvas.height = ch;
  }

  const ctx = canvas.getContext('2d');
  ctx.save();
  ctx.scale(dpr, dpr);
  const W = rect.width;
  const H = rect.height;

  // 1. Backdrop (dark engineering geo-radar OR OSM map tiles)
  const bgGrad = ctx.createRadialGradient(W / 2, H / 2, 20, W / 2, H / 2, Math.max(W, H) * 0.75);
  bgGrad.addColorStop(0, '#0f1c33');
  bgGrad.addColorStop(1, '#081020');
  ctx.fillStyle = bgGrad;
  ctx.fillRect(0, 0, W, H);

  if (_radarState.osmMode) {
    const tz = Math.max(5, Math.min(18, Math.round(_radarState.zoom)));
    const scaleFactor = Math.pow(2, _radarState.zoom - tz);
    const tileScreenSize = 256 * scaleFactor;
    const centerWX = lngToWorldX(_radarState.viewLng, tz);
    const centerWY = latToWorldY(_radarState.viewLat, tz);
    const topLeftWX = centerWX - (W / 2) / scaleFactor;
    const topLeftWY = centerWY - (H / 2) / scaleFactor;
    const minTX = Math.floor(topLeftWX / 256);
    const maxTX = Math.floor((topLeftWX + W / scaleFactor) / 256);
    const minTY = Math.floor(topLeftWY / 256);
    const maxTY = Math.floor((topLeftWY + H / scaleFactor) / 256);

    let anyTileDrawn = false;
    for (let tx = minTX; tx <= maxTX; tx++) {
      for (let ty = minTY; ty <= maxTY; ty++) {
        const t = loadOsmTile(tz, tx, ty);
        if (t && t.status === 'ok') {
          const sx = (tx * 256 - topLeftWX) * scaleFactor;
          const sy = (ty * 256 - topLeftWY) * scaleFactor;
          ctx.drawImage(t.img, sx, sy, tileScreenSize + 0.5, tileScreenSize + 0.5);
          anyTileDrawn = true;
        }
      }
    }
    if (anyTileDrawn) {
      ctx.fillStyle = 'rgba(15, 23, 42, 0.24)';
      ctx.fillRect(0, 0, W, H);
    }
  }

  // Subtle geo-grid overlay
  ctx.strokeStyle = _radarState.osmMode ? 'rgba(255,255,255,0.08)' : 'rgba(56, 189, 248, 0.08)';
  ctx.lineWidth = 1;
  const gridStep = 64;
  for (let gx = (W / 2) % gridStep; gx < W; gx += gridStep) {
    ctx.beginPath(); ctx.moveTo(gx, 0); ctx.lineTo(gx, H); ctx.stroke();
  }
  for (let gy = (H / 2) % gridStep; gy < H; gy += gridStep) {
    ctx.beginPath(); ctx.moveTo(0, gy); ctx.lineTo(W, gy); ctx.stroke();
  }

  const ds = getFilteredDataset();
  const centerPt = projectPt(_radarState.centerLat, _radarState.centerLng, W, H);
  const mpp = metersPerPx(_radarState.centerLat, _radarState.zoom);

  // 2. Concentric Radar Rings around center
  const ringMaxM = _radarState.radiusM > 0 ? _radarState.radiusM : 3000;
  const ringSteps = [0.25, 0.5, 0.75, 1];
  let lastRingLblPx = -999;
  ringSteps.forEach((f, idx) => {
    const rMeters = ringMaxM * f;
    const rPx = rMeters / mpp;
    if (rPx < 10 || rPx > Math.max(W, H) * 2.2) return;
    ctx.save();
    ctx.beginPath();
    ctx.arc(centerPt.x, centerPt.y, rPx, 0, Math.PI * 2);
    ctx.setLineDash(idx === ringSteps.length - 1 ? [6, 4] : [3, 5]);
    ctx.strokeStyle = idx === ringSteps.length - 1
      ? 'rgba(99, 102, 241, 0.65)'
      : 'rgba(56, 189, 248, 0.28)';
    ctx.lineWidth = idx === ringSteps.length - 1 ? 1.8 : 1;
    ctx.stroke();
    if (idx === ringSteps.length - 1) {
      ctx.fillStyle = 'rgba(79, 70, 229, 0.05)';
      ctx.fill();
    }
    ctx.setLineDash([]);
    if (rPx >= 24 && (rPx - lastRingLblPx) >= 20) {
      lastRingLblPx = rPx;
      const lbl = fmtDist(rMeters);
      ctx.font = '600 10px ui-monospace, SFMono-Regular, Menlo, monospace';
      ctx.fillStyle = 'rgba(186, 230, 253, 0.9)';
      ctx.fillText(lbl, centerPt.x + 5, centerPt.y - rPx + 12);
    }
    ctx.restore();
  });

  // Subtle radar sweep beam
  const sweepAngle = ((ts || performance.now()) * 0.00055) % (Math.PI * 2);
  const sweepR = Math.min(Math.max(60, ringMaxM / mpp), Math.max(W, H) * 0.6);
  const sweepGrad = ctx.createRadialGradient(centerPt.x, centerPt.y, 4, centerPt.x, centerPt.y, sweepR);
  sweepGrad.addColorStop(0, 'rgba(34, 211, 238, 0.16)');
  sweepGrad.addColorStop(1, 'rgba(34, 211, 238, 0.0)');
  ctx.save();
  ctx.beginPath();
  ctx.moveTo(centerPt.x, centerPt.y);
  ctx.arc(centerPt.x, centerPt.y, sweepR, sweepAngle - 0.38, sweepAngle);
  ctx.closePath();
  ctx.fillStyle = sweepGrad;
  ctx.fill();
  ctx.restore();

  // 3. Dropcore Fiber Links (customer -> parent ODP)
  if (_radarState.layers.links) {
    ds.customers.forEach(c => {
      if (!c._hasPos || !c.odp_lat || !c.odp_lng) return;
      if (c.needs_billing && !_radarState.layers.unpaid) return;
      if (!c.needs_billing && !_radarState.layers.paid) return;
      const p1 = projectPt(Number(c.lat), Number(c.lng), W, H);
      const p2 = projectPt(Number(c.odp_lat), Number(c.odp_lng), W, H);
      ctx.save();
      ctx.beginPath();
      ctx.moveTo(p1.x, p1.y);
      ctx.lineTo(p2.x, p2.y);
      ctx.setLineDash([4, 4]);
      ctx.lineWidth = 1.2;
      ctx.strokeStyle = c.needs_billing
        ? 'rgba(244, 63, 94, 0.45)'
        : (c.rx_power_dbm <= -25 ? 'rgba(245, 158, 11, 0.45)' : 'rgba(16, 185, 129, 0.36)');
      ctx.stroke();
      ctx.restore();
    });
  }

  // Sightline to #1 nearest available ODP & #1 nearest Unpaid customer
  const firstReadyOdp = ds.nearestOdps.find(o => o.free_ports > 0 && o.effective_status !== 'maintenance') || ds.nearestOdps[0];
  if (firstReadyOdp) {
    const pt = projectPt(Number(firstReadyOdp.lat), Number(firstReadyOdp.lng), W, H);
    ctx.save();
    ctx.beginPath();
    ctx.moveTo(centerPt.x, centerPt.y);
    ctx.lineTo(pt.x, pt.y);
    ctx.setLineDash([7, 5]);
    ctx.lineWidth = 2;
    ctx.strokeStyle = 'rgba(34, 211, 238, 0.85)';
    ctx.stroke();
    ctx.restore();
  }
  const firstUnpaid = ds.nearestUnpaid[0];
  if (firstUnpaid && _radarState.layers.unpaid) {
    const pt = projectPt(Number(firstUnpaid.lat), Number(firstUnpaid.lng), W, H);
    ctx.save();
    ctx.beginPath();
    ctx.moveTo(centerPt.x, centerPt.y);
    ctx.lineTo(pt.x, pt.y);
    ctx.setLineDash([5, 5]);
    ctx.lineWidth = 1.8;
    ctx.strokeStyle = 'rgba(251, 113, 133, 0.78)';
    ctx.stroke();
    ctx.restore();
  }

  const hitBoxes = [];
  const pulse = 0.5 + 0.5 * Math.sin((ts || performance.now()) * 0.006);

  // 4. Paid / Active Customers
  if (_radarState.layers.paid) {
    ds.customers.forEach(c => {
      if (c.needs_billing || !c._hasPos) return;
      const pt = projectPt(Number(c.lat), Number(c.lng), W, H);
      if (pt.x < -30 || pt.x > W + 30 || pt.y < -30 || pt.y > H + 30) return;
      const isSel = _radarState.selected && _radarState.selected.type === 'customer' && _radarState.selected.id === c.id;
      const isHov = _radarState.hovered && _radarState.hovered.type === 'customer' && _radarState.hovered.id === c.id;
      const r = isSel ? 8 : (isHov ? 7 : 5.5);

      ctx.save();
      if (c.coord_source === 'odp_estimate') {
        ctx.beginPath();
        ctx.arc(pt.x, pt.y, r + 3.5, 0, Math.PI * 2);
        ctx.setLineDash([2.5, 2.5]);
        ctx.strokeStyle = 'rgba(52, 211, 153, 0.6)';
        ctx.lineWidth = 1.2;
        ctx.stroke();
        ctx.setLineDash([]);
      }
      if (isSel) {
        ctx.beginPath();
        ctx.arc(pt.x, pt.y, r + 6, 0, Math.PI * 2);
        ctx.strokeStyle = '#ffffff';
        ctx.lineWidth = 2;
        ctx.stroke();
      }
      ctx.beginPath();
      ctx.arc(pt.x, pt.y, r, 0, Math.PI * 2);
      ctx.fillStyle = c.is_online ? '#10b981' : '#94a3b8';
      ctx.fill();
      ctx.lineWidth = 1.8;
      ctx.strokeStyle = '#0f172a';
      ctx.stroke();

      if (_radarState.zoom >= 14.3 || isSel || isHov) {
        ctx.font = '600 10.5px Plus Jakarta Sans, Inter, sans-serif';
        ctx.fillStyle = '#e2e8f0';
        ctx.shadowColor = 'rgba(0,0,0,0.9)';
        ctx.shadowBlur = 4;
        ctx.fillText(c.full_name, pt.x + r + 5, pt.y + 3.5);
      }
      ctx.restore();
      hitBoxes.push({ type: 'customer', item: c, x: pt.x, y: pt.y, r: r + 7 });
    });
  }

  // 5. Unpaid / Overdue / Isolated Customers (highlighted pulsing beacon)
  if (_radarState.layers.unpaid) {
    ds.customers.forEach(c => {
      if (!c.needs_billing || !c._hasPos) return;
      const pt = projectPt(Number(c.lat), Number(c.lng), W, H);
      if (pt.x < -40 || pt.x > W + 40 || pt.y < -40 || pt.y > H + 40) return;
      const isSel = _radarState.selected && _radarState.selected.type === 'customer' && _radarState.selected.id === c.id;
      const isHov = _radarState.hovered && _radarState.hovered.type === 'customer' && _radarState.hovered.id === c.id;
      const r = isSel ? 9.5 : (isHov ? 8.5 : 7.2);

      ctx.save();
      // Pulsing outer alert ring
      ctx.beginPath();
      ctx.arc(pt.x, pt.y, r + 4 + pulse * 6, 0, Math.PI * 2);
      ctx.strokeStyle = `rgba(244, 63, 94, ${0.72 - pulse * 0.45})`;
      ctx.lineWidth = 2;
      ctx.stroke();

      ctx.beginPath();
      ctx.arc(pt.x, pt.y, r, 0, Math.PI * 2);
      ctx.fillStyle = c.is_isolated ? '#dc2626' : '#f43f5e';
      ctx.fill();
      ctx.lineWidth = isSel ? 2.5 : 2;
      ctx.strokeStyle = '#ffffff';
      ctx.stroke();

      // Exclamation mark inside beacon
      ctx.font = '800 9.5px Plus Jakarta Sans, sans-serif';
      ctx.fillStyle = '#ffffff';
      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      ctx.fillText('!', pt.x, pt.y + 0.5);
      ctx.textAlign = 'left';
      ctx.textBaseline = 'alphabetic';

      if (_radarState.zoom >= 13.0 || isSel || isHov) {
        const tag = `${c.full_name} • ${c.unpaid_amount > 0 ? fmtRp(c.unpaid_amount) : 'ISOLIR'}`;
        ctx.font = '700 10.5px Plus Jakarta Sans, Inter, sans-serif';
        const tw = ctx.measureText(tag).width + 12;
        ctx.fillStyle = 'rgba(153, 27, 27, 0.9)';
        drawRoundedRect(ctx, pt.x + r + 5, pt.y - 10, tw, 18, 5);
        ctx.fill();
        ctx.strokeStyle = 'rgba(251, 113, 133, 0.75)';
        ctx.lineWidth = 1;
        ctx.stroke();
        ctx.fillStyle = '#fff1f2';
        ctx.fillText(tag, pt.x + r + 11, pt.y + 3);
      }
      ctx.restore();
      hitBoxes.push({ type: 'customer', item: c, x: pt.x, y: pt.y, r: r + 8 });
    });
  }

  // 6. ODP Nodes
  if (_radarState.layers.odp) {
    ds.odps.forEach(o => {
      if (!o.has_gps) return;
      const pt = projectPt(Number(o.lat), Number(o.lng), W, H);
      if (pt.x < -45 || pt.x > W + 45 || pt.y < -45 || pt.y > H + 45) return;
      const isSel = _radarState.selected && _radarState.selected.type === 'odp' && _radarState.selected.id === o.id;
      const isHov = _radarState.hovered && _radarState.hovered.type === 'odp' && _radarState.hovered.id === o.id;
      const color = o.effective_status === 'maintenance'
        ? '#f97316'
        : (o.effective_status === 'full' ? '#6366f1' : '#06b6d4');

      ctx.save();
      const sz = isSel ? 13 : (isHov ? 12 : 10.5);
      if (isSel) {
        ctx.strokeStyle = '#fde047';
        ctx.lineWidth = 2.5;
        drawRoundedRect(ctx, pt.x - sz - 3, pt.y - sz - 3, (sz + 3) * 2, (sz + 3) * 2, 7);
        ctx.stroke();
      }
      drawRoundedRect(ctx, pt.x - sz, pt.y - sz, sz * 2, sz * 2, 5.5);
      ctx.fillStyle = color;
      ctx.fill();
      ctx.lineWidth = 2;
      ctx.strokeStyle = '#f8fafc';
      ctx.stroke();

      // Inner port ratio glyph
      ctx.font = '800 8.5px ui-monospace, monospace';
      ctx.fillStyle = '#081020';
      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      ctx.fillText(`${o.free_ports}`, pt.x, pt.y + 0.5);
      ctx.textAlign = 'left';
      ctx.textBaseline = 'alphabetic';

      // ODP code pill
      const badge = `${o.code} (${o.used_ports}/${o.total_ports})`;
      ctx.font = '700 10.5px ui-monospace, SFMono-Regular, monospace';
      const bw = ctx.measureText(badge).width + 10;
      ctx.fillStyle = 'rgba(15, 23, 42, 0.88)';
      drawRoundedRect(ctx, pt.x - bw / 2, pt.y + sz + 4, bw, 17, 5);
      ctx.fill();
      ctx.strokeStyle = color;
      ctx.lineWidth = 1;
      ctx.stroke();
      ctx.fillStyle = '#e0f2fe';
      ctx.textAlign = 'center';
      ctx.fillText(badge, pt.x, pt.y + sz + 15.5);
      ctx.textAlign = 'left';
      ctx.restore();

      hitBoxes.push({ type: 'odp', item: o, x: pt.x, y: pt.y, r: sz + 8 });
    });
  }

  // 7. Radar Center Pin (Target / My GPS / Clicked Point)
  ctx.save();
  ctx.beginPath();
  ctx.arc(centerPt.x, centerPt.y, 12 + pulse * 5, 0, Math.PI * 2);
  ctx.strokeStyle = 'rgba(250, 204, 21, 0.72)';
  ctx.lineWidth = 1.6;
  ctx.stroke();

  ctx.beginPath();
  ctx.moveTo(centerPt.x - 14, centerPt.y); ctx.lineTo(centerPt.x + 14, centerPt.y);
  ctx.moveTo(centerPt.x, centerPt.y - 14); ctx.lineTo(centerPt.x, centerPt.y + 14);
  ctx.strokeStyle = '#facc15';
  ctx.lineWidth = 1.5;
  ctx.stroke();

  ctx.beginPath();
  ctx.arc(centerPt.x, centerPt.y, 6, 0, Math.PI * 2);
  ctx.fillStyle = '#facc15';
  ctx.fill();
  ctx.lineWidth = 2;
  ctx.strokeStyle = '#0f172a';
  ctx.stroke();
  ctx.restore();

  // 8. Bottom-right metric scale bar
  const barPx = 90;
  const barMeters = barPx * mpp;
  ctx.save();
  ctx.fillStyle = 'rgba(15, 23, 42, 0.8)';
  drawRoundedRect(ctx, W - 122, H - 34, 110, 24, 6);
  ctx.fill();
  ctx.strokeStyle = '#38bdf8';
  ctx.lineWidth = 2;
  ctx.beginPath();
  ctx.moveTo(W - 110, H - 18); ctx.lineTo(W - 110 + 70, H - 18);
  ctx.moveTo(W - 110, H - 22); ctx.lineTo(W - 110, H - 14);
  ctx.moveTo(W - 110 + 70, H - 22); ctx.lineTo(W - 110 + 70, H - 14);
  ctx.stroke();
  ctx.font = '700 10px ui-monospace, monospace';
  ctx.fillStyle = '#e0f2fe';
  ctx.fillText(fmtDist((70 * mpp)), W - 110, H - 23);
  ctx.restore();

  ctx.restore();
  _radarState.hitBoxes = hitBoxes;
}

function startRadarAnimation() {
  if (_radarRaf) cancelAnimationFrame(_radarRaf);
  const tick = (ts) => {
    if (!document.getElementById('radarCanvas')) {
      _radarRaf = null;
      return;
    }
    drawRadarCanvas(ts);
    _radarRaf = requestAnimationFrame(tick);
  };
  _radarRaf = requestAnimationFrame(tick);
}

function buildSelectedOverlayHtml() {
  const sel = _radarState.selected;
  const d = _radarState.data;
  if (!sel || !d) return '';
  if (sel.type === 'odp') {
    const o = (d.odps || []).find(x => Number(x.id) === Number(sel.id));
    if (!o) return '';
    const dist = o.has_gps ? haversineM(_radarState.centerLat, _radarState.centerLng, Number(o.lat), Number(o.lng)) : null;
    const mapsUrl = o.has_gps ? `https://maps.google.com/?q=${o.lat},${o.lng}` : '';
    return `
      <div class="radar-sel-card">
        <div class="radar-sel-head">
          <div>
            <span class="badge badge-info" style="font-size:10px;">ODP FTTH</span>
            <strong style="font-size:13.5px;margin-left:6px;">${esc(o.code)} — ${esc(o.name)}</strong>
          </div>
          <button type="button" class="btn btn-ghost btn-xs" onclick="Views.radarSelectNode(null, 0)">✕</button>
        </div>
        <div class="radar-sel-meta">
          <span>Port Kosong: <b style="color:${o.free_ports > 0 ? '#10b981' : '#f43f5e'};">${o.free_ports}/${o.total_ports}</b></span>
          <span>Avg Rx: <b>${o.avg_rx_dbm} dBm</b></span>
          <span>Tunggakan Area ODP: <b style="color:${o.unpaid_count > 0 ? '#f43f5e' : '#10b981'};">${o.unpaid_count} Plg (${fmtRp(o.unpaid_amount)})</b></span>
          ${dist !== null ? `<span>Jarak Radar: <b>${fmtDist(dist)}</b> (Kabel ±${Math.round(dist * 1.15)}m)</span>` : ''}
        </div>
        <div class="radar-sel-actions">
          ${o.has_gps ? `<button type="button" class="btn btn-primary btn-xs" onclick="Views.radarSetCenter(${o.lat}, ${o.lng}, '${escJs(o.code)}')">🎯 Pusatkan Radar</button>` : ''}
          ${mapsUrl ? `<a class="btn btn-ghost btn-xs" target="_blank" rel="noopener" href="${esc(mapsUrl)}">📍 Buka Google Maps</a>` : ''}
          <button type="button" class="btn btn-ghost btn-xs" onclick="Views.openRadarCoordModal('odp', ${o.id})">✎ Set Tikor ODP</button>
          <button type="button" class="btn btn-ghost btn-xs" onclick="App.navigate('ftth')">🔌 Kelola Port</button>
        </div>
      </div>`;
  }

  const c = (d.customers || []).find(x => Number(x.id) === Number(sel.id));
  if (!c) return '';
  const hasPos = c.lat !== null && c.lng !== null;
  const dist = hasPos ? haversineM(_radarState.centerLat, _radarState.centerLng, Number(c.lat), Number(c.lng)) : null;
  const mapsUrl = hasPos ? `https://maps.google.com/?q=${c.lat},${c.lng}` : '';
  return `
    <div class="radar-sel-card ${c.needs_billing ? 'unpaid' : ''}">
      <div class="radar-sel-head">
        <div>
          ${c.needs_billing
            ? `<span class="badge badge-danger" style="font-size:10px;">${c.is_isolated ? 'TERISOLIR' : 'BELUM BAYAR'}</span>`
            : `<span class="badge badge-success" style="font-size:10px;">${c.is_online ? 'ONLINE LUNAS' : 'AKTIF LUNAS'}</span>`}
          <strong style="font-size:13.5px;margin-left:6px;">${esc(c.full_name)}</strong>
          <span class="text-muted mono" style="font-size:11px;margin-left:4px;">${esc(c.customer_code)}</span>
        </div>
        <button type="button" class="btn btn-ghost btn-xs" onclick="Views.radarSelectNode(null, 0)">✕</button>
      </div>
      <div class="radar-sel-meta">
        <span>Paket: <b>${esc(c.package_name)}</b></span>
        <span>ODP: <b>${esc(c.odp_code || '-')} ${c.odp_port ? '#' + c.odp_port : ''}</b></span>
        <span>Redaman: ${opticalBadge(c.rx_power_dbm)}</span>
        <span>Tikor: <b>${c.coord_source === 'gps' ? '✅ GPS Valid' : (c.coord_source === 'odp_estimate' ? '⚠ Estimasi Dekat ODP' : '❌ Belum Diset')}</b></span>
        ${dist !== null ? `<span>Jarak Radar: <b>${fmtDist(dist)}</b></span>` : ''}
        ${c.unpaid_amount > 0 ? `<span style="color:#f43f5e;font-weight:700;">Tunggakan: ${fmtRp(c.unpaid_amount)} (${c.unpaid_count} inv${c.overdue_count > 0 ? ', ' + c.overdue_count + ' jatuh tempo' : ''})</span>` : ''}
        ${Number(c.overdue_prev_amount || 0) > 0 ? `<span style="color:#b91c1c;font-weight:700;">📅 Bln Lalu: ${fmtRp(c.overdue_prev_amount)} (${c.overdue_prev_count})</span>` : ''}
        ${Number(c.overdue_curr_amount || 0) > 0 ? `<span style="color:#b45309;font-weight:700;">⏱ JT Bln Ini: ${fmtRp(c.overdue_curr_amount)} (${c.overdue_curr_count})</span>` : ''}
      </div>
      <div class="radar-sel-actions">
        ${c.needs_billing ? `<button type="button" class="btn btn-danger btn-xs" onclick="Views.radarOpenWaTagih(${c.id})">💬 WA Tagih</button>` : ''}
        ${c.needs_billing ? `<button type="button" class="btn btn-warning btn-xs" onclick="App.navigate('customer_billing')">🧾 Tagihan &amp; Bayar</button>` : ''}
        ${hasPos ? `<button type="button" class="btn btn-primary btn-xs" onclick="Views.radarSetCenter(${c.lat}, ${c.lng}, '${escJs(c.full_name)}')">🎯 Pusatkan</button>` : ''}
        ${mapsUrl ? `<a class="btn btn-ghost btn-xs" target="_blank" rel="noopener" href="${esc(mapsUrl)}">📍 Rute Maps</a>` : ''}
        <button type="button" class="btn btn-ghost btn-xs" onclick="Views.openRadarCoordModal('customer', ${c.id})">✎ Set Tikor</button>
        <button type="button" class="btn btn-ghost btn-xs" onclick="Views.openCustomerDrawer(${c.id})">360°</button>
      </div>
    </div>`;
}

function renderRightSidebar() {
  const host = document.getElementById('radarRightPanel');
  if (!host || !_radarState.data) return;
  const ds = getFilteredDataset();
  const radText = _radarState.radiusM > 0 ? fmtDist(_radarState.radiusM) : 'Semua Jarak';
  const bestOdp = ds.nearestOdps.find(o => o.free_ports > 0 && o.effective_status !== 'maintenance');
  const totalUnpaidNearby = ds.nearestUnpaid.reduce((s, x) => s + Number(x.unpaid_amount || 0), 0);

  const tabBtn = (id, lbl, cnt, danger = false) => `
    <button type="button" class="segmented-tab ${_radarState.rightTab === id ? 'active' : ''}" onclick="Views.radarSwitchRightTab('${id}')" style="font-size:11.5px;padding:6px 10px;">
      ${lbl} <span class="badge ${danger && cnt > 0 ? 'badge-danger' : 'badge-muted'}" style="font-size:10px;padding:1px 5px;margin-left:3px;">${cnt}</span>
    </button>`;

  let listHtml = '';
  if (_radarState.missingOnly) {
    listHtml = ds.missingCusts.length === 0
      ? '<div class="radar-empty">Semua pelanggan yang cocok dengan filter sudah memiliki koordinat GPS valid!</div>'
      : ds.missingCusts.slice(0, 60).map(c => `
        <div class="radar-item-card">
          <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:8px;">
            <div>
              <div style="font-weight:700;font-size:12.5px;">${esc(c.full_name)}</div>
              <div class="text-muted" style="font-size:11px;">${esc(c.customer_code)} • ${esc(c.area || '-')} • ${esc(c.odp_code || 'Tanpa ODP')}</div>
            </div>
            <span class="badge ${c.coord_source === 'odp_estimate' ? 'badge-warning' : 'badge-danger'}" style="font-size:10px;">
              ${c.coord_source === 'odp_estimate' ? 'Est. ODP' : 'Belum GPS'}
            </span>
          </div>
          <div style="display:flex;gap:6px;margin-top:8px;flex-wrap:wrap;">
            <button type="button" class="btn btn-primary btn-xs" onclick="Views.openRadarCoordModal('customer', ${c.id})">📍 Input / Set Tikor GPS</button>
            <button type="button" class="btn btn-ghost btn-xs" onclick="Views.openCustomerDrawer(${c.id})">360°</button>
          </div>
        </div>
      `).join('');
  } else if (_radarState.rightTab === 'odp') {
    listHtml = ds.nearestOdps.length === 0
      ? `<div class="radar-empty">Tidak ada node ODP ber-GPS dalam radius <b>${radText}</b>. Perbesar radius atau geser pusat radar.</div>`
      : ds.nearestOdps.slice(0, 40).map((o, i) => `
        <div class="radar-item-card ${_radarState.selected?.type === 'odp' && _radarState.selected.id === o.id ? 'selected' : ''}" onclick="Views.radarSelectNode('odp', ${o.id})">
          <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:8px;">
            <div>
              <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                <span class="radar-rank">#${i + 1}</span>
                <strong style="font-size:12.5px;">${esc(o.code)}</strong>
                <span class="badge ${o.free_ports > 0 ? 'badge-success' : 'badge-danger'}" style="font-size:10px;">${o.free_ports} Free / ${o.total_ports}</span>
              </div>
              <div class="text-muted" style="font-size:11px;margin-top:2px;">${esc(o.name)} • ${esc(o.area || '-')}</div>
            </div>
            <div style="text-align:right;white-space:nowrap;">
              <div style="font-weight:800;font-size:12.5px;color:#0284c7;">${fmtDist(o._dist)}</div>
              <div class="text-muted" style="font-size:10px;">Kabel ±${o._est_cable}m</div>
            </div>
          </div>
          <div style="display:flex;gap:6px;align-items:center;justify-content:space-between;margin-top:8px;flex-wrap:wrap;">
            <span class="text-muted" style="font-size:10.5px;">Rx: <b>${o.avg_rx_dbm} dBm</b> • Plg Nunggak: <b style="color:${o.unpaid_count > 0 ? '#e11d48' : 'inherit'};">${o.unpaid_count}</b></span>
            <div style="display:flex;gap:4px;" onclick="event.stopPropagation()">
              <button type="button" class="btn btn-ghost btn-xs" title="Pusatkan radar di ODP ini" onclick="Views.radarSetCenter(${o.lat}, ${o.lng}, '${escJs(o.code)}')">🎯</button>
              <a class="btn btn-ghost btn-xs" title="Buka Google Maps" target="_blank" rel="noopener" href="https://maps.google.com/?q=${o.lat},${o.lng}">📍</a>
              <button type="button" class="btn btn-ghost btn-xs" title="Edit Tikor" onclick="Views.openRadarCoordModal('odp', ${o.id})">✎</button>
            </div>
          </div>
        </div>
      `).join('');
  } else if (_radarState.rightTab === 'unpaid') {
    listHtml = ds.nearestUnpaid.length === 0
      ? `<div class="radar-empty">Bagus! Tidak ada pelanggan belum bayar / terisolir dalam radius <b>${radText}</b>.</div>`
      : ds.nearestUnpaid.slice(0, 40).map((c, i) => `
        <div class="radar-item-card unpaid ${_radarState.selected?.type === 'customer' && _radarState.selected.id === c.id ? 'selected' : ''}" onclick="Views.radarSelectNode('customer', ${c.id})">
          <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:8px;">
            <div>
              <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                <span class="radar-rank danger">#${i + 1}</span>
                <strong style="font-size:12.5px;">${esc(c.full_name)}</strong>
                ${c.is_isolated ? '<span class="badge badge-danger" style="font-size:9.5px;">ISOLIR</span>' : ''}
                ${Number(c.overdue_prev_count || 0) > 0 ? `<span class="badge badge-danger" style="font-size:9px;">Bln Lalu ${c.overdue_prev_count}</span>` : ''}
                ${Number(c.overdue_curr_count || 0) > 0 ? `<span class="badge badge-warning" style="font-size:9px;">JT Bln Ini ${c.overdue_curr_count}</span>` : ''}
              </div>
              <div class="text-muted" style="font-size:11px;margin-top:2px;">${esc(c.area || '-')} • ${esc(c.odp_code || 'Non-ODP')}${c.odp_port ? ' #' + c.odp_port : ''} • ${c.coord_source === 'gps' ? 'GPS' : 'Est.ODP'}</div>
            </div>
            <div style="text-align:right;white-space:nowrap;">
              <div style="font-weight:800;font-size:12.5px;color:#e11d48;">${c.unpaid_amount > 0 ? fmtRp(c.unpaid_amount) : 'Isolir'}</div>
              <div class="text-muted" style="font-size:10.5px;">📍 ${fmtDist(c._dist)}</div>
            </div>
          </div>
          <div style="display:flex;gap:5px;justify-content:flex-end;margin-top:8px;flex-wrap:wrap;" onclick="event.stopPropagation()">
            <button type="button" class="btn btn-danger btn-xs" onclick="Views.radarOpenWaTagih(${c.id})">💬 WA Tagih</button>
            <button type="button" class="btn btn-ghost btn-xs" onclick="Views.radarSetCenter(${c.lat}, ${c.lng}, '${escJs(c.full_name)}')">🎯 Pusat</button>
            <a class="btn btn-ghost btn-xs" target="_blank" rel="noopener" href="https://maps.google.com/?q=${c.lat},${c.lng}">📍 Maps</a>
            <button type="button" class="btn btn-ghost btn-xs" onclick="Views.openRadarCoordModal('customer', ${c.id})">✎</button>
          </div>
        </div>
      `).join('');
  } else {
    listHtml = ds.nearestAll.length === 0
      ? `<div class="radar-empty">Tidak ada pelanggan ditemukan dalam radius <b>${radText}</b>.</div>`
      : ds.nearestAll.slice(0, 40).map((c, i) => `
        <div class="radar-item-card ${_radarState.selected?.type === 'customer' && _radarState.selected.id === c.id ? 'selected' : ''}" onclick="Views.radarSelectNode('customer', ${c.id})">
          <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:8px;">
            <div>
              <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                <span class="radar-rank">#${i + 1}</span>
                <strong style="font-size:12.5px;">${esc(c.full_name)}</strong>
                ${statusBadge(c.status)}
              </div>
              <div class="text-muted" style="font-size:11px;margin-top:2px;">${esc(c.package_name)} • ${esc(c.odp_code || '-')} • ${c.coord_source === 'gps' ? '✅ GPS' : '⚠ Est.ODP'}</div>
            </div>
            <div style="text-align:right;white-space:nowrap;">
              <div style="font-weight:800;font-size:12px;">${fmtDist(c._dist)}</div>
              <div class="text-muted" style="font-size:10px;">${c.unpaid_amount > 0 ? `<span style="color:#e11d48;">${fmtRp(c.unpaid_amount)}</span>` : 'Lunas'}</div>
            </div>
          </div>
          <div style="display:flex;gap:4px;justify-content:flex-end;margin-top:7px;" onclick="event.stopPropagation()">
            <button type="button" class="btn btn-ghost btn-xs" onclick="Views.openCustomerDrawer(${c.id})">360°</button>
            <button type="button" class="btn btn-ghost btn-xs" onclick="Views.radarSetCenter(${c.lat}, ${c.lng}, '${escJs(c.full_name)}')">🎯</button>
            <a class="btn btn-ghost btn-xs" target="_blank" rel="noopener" href="https://maps.google.com/?q=${c.lat},${c.lng}">📍</a>
            <button type="button" class="btn btn-ghost btn-xs" onclick="Views.openRadarCoordModal('customer', ${c.id})">✎</button>
          </div>
        </div>
      `).join('');
  }

  host.innerHTML = `
    <div style="padding:12px 14px;border-bottom:1px solid var(--border);background:var(--bg-surface);">
      <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:8px;">
        <div>
          <div style="font-weight:800;font-size:13px;">🎯 Radar Terdekat (${radText})</div>
          <div class="text-muted" style="font-size:11px;">Pusat: <b>${esc(_radarState.centerLabel)}</b> (<span class="mono">${_radarState.centerLat.toFixed(5)}, ${_radarState.centerLng.toFixed(5)}</span>)</div>
        </div>
      </div>

      ${bestOdp ? `
      <div style="padding:9px 11px;border-radius:10px;background:rgba(6,182,212,0.1);border:1px solid rgba(6,182,212,0.3);font-size:11.5px;margin-bottom:9px;">
        <div style="font-weight:700;color:#0e7490;">💡 Rekomendasi PSB Terdekat</div>
        <div style="margin-top:2px;"><b>${esc(bestOdp.code)}</b> • Jarak <b>${fmtDist(bestOdp._dist)}</b> (Kabel ±${bestOdp._est_cable}m) • <b>${bestOdp.free_ports}</b> port siap pakai</div>
      </div>` : ''}

      ${ds.nearestUnpaid.length > 0 ? `
      <div style="padding:8px 11px;border-radius:10px;background:rgba(244,63,94,0.09);border:1px solid rgba(244,63,94,0.28);font-size:11.5px;margin-bottom:9px;display:flex;justify-content:space-between;align-items:center;">
        <span>🚨 <b>${ds.nearestUnpaid.length}</b> tunggakan di radius ini</span>
        <b style="color:#e11d48;">${fmtRp(totalUnpaidNearby)}</b>
      </div>` : ''}

      ${_radarState.missingOnly ? `
      <div style="display:flex;justify-content:space-between;align-items:center;padding:6px 8px;background:rgba(245,158,11,0.12);border-radius:8px;font-size:11.5px;">
        <span>⚠ Filter: <b>Belum Punya GPS Valid (${ds.missingCusts.length})</b></span>
        <button type="button" class="btn btn-ghost btn-xs" id="btnClearMissingOnly">Tampilkan Semua</button>
      </div>` : `
      <div class="segmented-tabs" style="width:100%;justify-content:space-between;">
        ${tabBtn('odp', '🔌 ODP', ds.nearestOdps.length)}
        ${tabBtn('unpaid', '💸 Tunggakan', ds.nearestUnpaid.length, true)}
        ${tabBtn('all', '👥 Pelanggan', ds.nearestAll.length)}
      </div>`}
    </div>
    <div class="radar-list-scroll">${listHtml}</div>
  `;

  const clearMiss = document.getElementById('btnClearMissingOnly');
  if (clearMiss) {
    clearMiss.addEventListener('click', () => {
      _radarState.missingOnly = false;
      renderRightSidebar();
    });
  }
}

function updateSelectedOverlay() {
  const slot = document.getElementById('radarSelectedOverlay');
  if (slot) slot.innerHTML = buildSelectedOverlayHtml();
}

function radarSwitchRightTab(tab) {
  _radarState.missingOnly = false;
  _radarState.rightTab = tab;
  if (tab === 'unpaid') _radarState.layers.unpaid = true;
  renderRightSidebar();
  drawRadarCanvas();
}

function radarSelectNode(type, id) {
  if (!type || !id) {
    _radarState.selected = null;
    updateSelectedOverlay();
    drawRadarCanvas();
    return;
  }
  _radarState.selected = { type, id: Number(id) };
  const d = _radarState.data;
  const item = type === 'odp'
    ? (d?.odps || []).find(x => Number(x.id) === Number(id))
    : (d?.customers || []).find(x => Number(x.id) === Number(id));
  if (item && item.lat !== null && item.lng !== null) {
    _radarState.viewLat = Number(item.lat);
    _radarState.viewLng = Number(item.lng);
    if (_radarState.zoom < 14.2) _radarState.zoom = 14.5;
  }
  updateSelectedOverlay();
  renderRightSidebar();
  drawRadarCanvas();
}

function radarSetCenter(lat, lng, label = 'Titik Pusat Kustom') {
  const la = Number(lat);
  const ln = Number(lng);
  if (!Number.isFinite(la) || !Number.isFinite(ln)) return;
  _radarState.centerLat = Number(la.toFixed(7));
  _radarState.centerLng = Number(ln.toFixed(7));
  _radarState.viewLat = _radarState.centerLat;
  _radarState.viewLng = _radarState.centerLng;
  _radarState.centerLabel = label;
  const badge = document.getElementById('radarCenterCoordBadge');
  if (badge) badge.textContent = `${label} (${_radarState.centerLat.toFixed(5)}, ${_radarState.centerLng.toFixed(5)})`;
  renderRightSidebar();
  updateSelectedOverlay();
  drawRadarCanvas();
}

function radarUseMyGps() {
  if (!navigator.geolocation) {
    toast('Browser tidak mendukung GPS Geolocation. Gunakan mode Klik Peta atau Input Manual Tikor.', 'error');
    return;
  }
  toast('Mengambil lokasi GPS perangkat saat ini...', 'info');
  navigator.geolocation.getCurrentPosition(
    (pos) => {
      const lat = pos.coords.latitude;
      const lng = pos.coords.longitude;
      _radarState.lastClickLat = lat;
      _radarState.lastClickLng = lng;
      radarSetCenter(lat, lng, 'Lokasi GPS Saya');
      if (_radarState.zoom < 14.2) _radarState.zoom = 14.8;
      toast(`Pusat radar diset ke GPS Anda (±${Math.round(pos.coords.accuracy || 0)} m).`, 'success');
    },
    (err) => {
      toast(`Gagal membaca GPS (${err.message}). Gunakan tombol Input Tikor atau Klik Peta.`, 'error');
    },
    { enableHighAccuracy: true, timeout: 8000 }
  );
}

function radarTogglePickMode() {
  _radarState.pickMode = !_radarState.pickMode;
  const btn = document.getElementById('btnRadarPickMode');
  const canvas = document.getElementById('radarCanvas');
  if (btn) {
    btn.classList.toggle('btn-primary', _radarState.pickMode);
    btn.classList.toggle('btn-ghost', !_radarState.pickMode);
  }
  if (canvas) {
    canvas.style.cursor = _radarState.pickMode ? 'crosshair' : 'grab';
  }
  toast(_radarState.pickMode ? 'Mode Pin Klik Peta AKTIF: klik di mana saja pada radar untuk mencari ODP/pelanggan terdekat dari titik tersebut.' : 'Mode geser peta kembali aktif.', 'info');
}

function radarToggleOsm() {
  _radarState.osmMode = !_radarState.osmMode;
  const btn = document.getElementById('btnRadarOsmMode');
  if (btn) {
    btn.classList.toggle('btn-primary', _radarState.osmMode);
    btn.classList.toggle('btn-ghost', !_radarState.osmMode);
  }
  drawRadarCanvas();
}

function radarApplyCenterCoordPrompt() {
  openModal('⌨️ Set Pusat Radar dari Koordinat / Google Maps', `
    <form id="frmRadarCenterInput">
      <div class="form-group">
        <label class="form-label">Tempel Koordinat atau Link Google Maps *</label>
        <input class="input mono" id="inpCenterRaw" placeholder="-6.261500, 106.819500 atau https://maps.google.com/?q=..." value="${_radarState.centerLat.toFixed(6)}, ${_radarState.centerLng.toFixed(6)}" required>
        <span class="text-muted" style="font-size:11px;">Mendukung format desimal (lat, lng) atau URL Google Maps.</span>
      </div>
      <div class="form-group">
        <label class="form-label">Label Titik Survey / Posisi</label>
        <input class="input" id="inpCenterLbl" value="${esc(_radarState.centerLabel)}" placeholder="Contoh: Rumah Calon PSB Pak Budi">
      </div>
      <div class="modal-footer-bar">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">🎯 Terapkan Pusat Radar</button>
      </div>
    </form>
  `, 480);

  document.getElementById('frmRadarCenterInput')?.addEventListener('submit', (e) => {
    e.preventDefault();
    const parsed = parseCoordInput(document.getElementById('inpCenterRaw')?.value);
    if (!parsed) {
      toast('Format koordinat tidak dikenali. Contoh valid: -6.261500, 106.819500', 'error');
      return;
    }
    const lbl = document.getElementById('inpCenterLbl')?.value.trim() || 'Titik Survey Manual';
    closeModal();
    radarSetCenter(parsed.lat, parsed.lng, lbl);
    if (_radarState.zoom < 14) _radarState.zoom = 14.5;
  });
}

function radarOpenWaTagih(customerId) {
  const c = (_radarState.data?.customers || []).find(x => Number(x.id) === Number(customerId));
  if (!c) return;
  let phone = String(c.phone || '').replace(/[^0-9]/g, '');
  if (phone.startsWith('0')) phone = '62' + phone.slice(1);
  if (!phone) {
    toast('Nomor WhatsApp pelanggan belum terdaftar.', 'error');
    return;
  }
  const invs = (c.unpaid_invoices || []).map(i => `${i.invoice_no} (${i.billing_period}): ${fmtRp(i.remaining)}`).join(', ');
  const msg = `Halo Bapak/Ibu ${c.full_name}, pengingat tagihan internet (${c.package_name || 'FTTH'}) sebesar ${fmtRp(c.unpaid_amount || 0)}${invs ? ' [' + invs + ']' : ''}. Mohon segera melakukan pelunasan agar layanan tetap lancar. Terima kasih.`;
  window.open(`https://wa.me/${phone}?text=${encodeURIComponent(msg)}`, '_blank', 'noopener');
}

function openRadarCoordModal(entityType, id) {
  const d = _radarState.data;
  const item = entityType === 'odp'
    ? (d?.odps || []).find(x => Number(x.id) === Number(id))
    : (d?.customers || []).find(x => Number(x.id) === Number(id));
  if (!item) {
    toast('Data target tidak ditemukan.', 'error');
    return;
  }
  const initLat = item.has_gps && item.lat !== null ? Number(item.lat).toFixed(7) : '';
  const initLng = item.has_gps && item.lng !== null ? Number(item.lng).toFixed(7) : '';
  const title = entityType === 'odp'
    ? `📍 Edit Tikor GPS ODP — ${esc(item.code)}`
    : `📍 Edit Tikor GPS Pelanggan — ${esc(item.full_name)}`;

  openModal(title, `
    <form id="frmRadarCoordSave">
      <div style="padding:10px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);margin-bottom:12px;font-size:12px;">
        <strong>${esc(entityType === 'odp' ? `${item.code} — ${item.name}` : `${item.customer_code} — ${item.full_name}`)}</strong>
        <div class="text-muted" style="font-size:11px;margin-top:2px;">${esc(item.area || '-')} • ${esc(item.address || 'Alamat belum diisi')}</div>
      </div>

      <div class="form-group">
        <label class="form-label">Tempel Cepat Koordinat / Link Google Maps (Opsional)</label>
        <input class="input mono" id="rcPasteBox" placeholder="Tempel: -6.261500, 106.819500 atau URL Google Maps...">
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Latitude *</label>
          <input class="input mono" id="rcLat" name="latitude" type="number" step="0.0000001" min="-90" max="90" value="${esc(initLat)}" placeholder="-6.2615000" required>
        </div>
        <div class="form-group">
          <label class="form-label">Longitude *</label>
          <input class="input mono" id="rcLng" name="longitude" type="number" step="0.0000001" min="-180" max="180" value="${esc(initLng)}" placeholder="106.8195000" required>
        </div>
      </div>

      <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:12px;">
        <button type="button" class="btn btn-ghost btn-xs" id="btnRcUseGps">📍 Ambil GPS Browser</button>
        <button type="button" class="btn btn-ghost btn-xs" id="btnRcUsePin">📌 Ambil Pusat/Pin Radar (${_radarState.centerLat.toFixed(5)}, ${_radarState.centerLng.toFixed(5)})</button>
        ${item.has_gps ? `<button type="button" class="btn btn-danger btn-xs" id="btnRcClear">🗑 Reset GPS</button>` : ''}
      </div>

      <div class="form-group">
        <label class="form-label">Perbarui Alamat / Patokan Lapangan</label>
        <input class="input" name="address" value="${esc(item.address || '')}" placeholder="Alamat / Patokan lokasi">
      </div>

      <div class="modal-footer-bar">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">💾 Simpan Tikor GPS</button>
      </div>
    </form>
  `, 520);

  const latEl = document.getElementById('rcLat');
  const lngEl = document.getElementById('rcLng');
  const pasteEl = document.getElementById('rcPasteBox');

  pasteEl?.addEventListener('input', () => {
    const parsed = parseCoordInput(pasteEl.value);
    if (parsed) {
      if (latEl) latEl.value = String(parsed.lat);
      if (lngEl) lngEl.value = String(parsed.lng);
      toast('Koordinat berhasil diekstrak!', 'success');
    }
  });

  document.getElementById('btnRcUsePin')?.addEventListener('click', () => {
    const targetLat = _radarState.lastClickLat ?? _radarState.centerLat;
    const targetLng = _radarState.lastClickLng ?? _radarState.centerLng;
    if (latEl) latEl.value = Number(targetLat).toFixed(7);
    if (lngEl) lngEl.value = Number(targetLng).toFixed(7);
  });

  document.getElementById('btnRcUseGps')?.addEventListener('click', () => {
    if (!navigator.geolocation) {
      toast('Browser tidak mendukung GPS.', 'error');
      return;
    }
    navigator.geolocation.getCurrentPosition(
      (pos) => {
        if (latEl) latEl.value = pos.coords.latitude.toFixed(7);
        if (lngEl) lngEl.value = pos.coords.longitude.toFixed(7);
        toast('Koordinat GPS terisi.', 'success');
      },
      (err) => toast(`Gagal ambil GPS: ${err.message}`, 'error'),
      { enableHighAccuracy: true, timeout: 8000 }
    );
  });

  document.getElementById('btnRcClear')?.addEventListener('click', async () => {
    try {
      const res = await api('radar_coord_save', { method: 'POST', body: { entity_type: entityType, id, clear: true } });
      toast(res.message || 'Koordinat direset.', 'success');
      closeModal();
      if (_radarState.el) await radar_tikor(_radarState.el);
    } catch (err) {
      toast(err.message, 'error');
    }
  });

  document.getElementById('frmRadarCoordSave')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const fd = new FormData(e.target);
    const body = Object.fromEntries(fd.entries());
    body.entity_type = entityType;
    body.id = id;
    try {
      const res = await api('radar_coord_save', { method: 'POST', body });
      toast(res.message || 'Tikor tersimpan.', 'success');
      closeModal();
      if (_radarState.el) {
        await radar_tikor(_radarState.el);
        radarSelectNode(entityType, id);
      }
    } catch (err) {
      toast(err.message, 'error');
    }
  });
}

function attachCanvasInteraction(canvas) {
  if (_radarState.abortCtrl) {
    try { _radarState.abortCtrl.abort(); } catch (_) {}
  }
  const ac = new AbortController();
  _radarState.abortCtrl = ac;
  const sig = { signal: ac.signal };

  let dragging = false;
  let moved = false;
  let startX = 0;
  let startY = 0;
  let startLat = _radarState.viewLat;
  let startLng = _radarState.viewLng;

  canvas.addEventListener('mousedown', (e) => {
    dragging = true;
    moved = false;
    startX = e.clientX;
    startY = e.clientY;
    startLat = _radarState.viewLat;
    startLng = _radarState.viewLng;
    canvas.style.cursor = _radarState.pickMode ? 'crosshair' : 'grabbing';
  });

  window.addEventListener('mousemove', (e) => {
    const activeCanvas = document.getElementById('radarCanvas');
    if (!activeCanvas) {
      ac.abort();
      return;
    }
    const rect = activeCanvas.getBoundingClientRect();
    const lx = e.clientX - rect.left;
    const ly = e.clientY - rect.top;

    if (dragging) {
      const dx = e.clientX - startX;
      const dy = e.clientY - startY;
      if (Math.abs(dx) > 3 || Math.abs(dy) > 3) moved = true;
      const swx = lngToWorldX(startLng, _radarState.zoom) - dx;
      const swy = latToWorldY(startLat, _radarState.zoom) - dy;
      const ll = worldToLngLat(swx, swy, _radarState.zoom);
      _radarState.viewLat = ll.lat;
      _radarState.viewLng = ll.lng;
      drawRadarCanvas();
      return;
    }

    if (lx >= 0 && lx <= rect.width && ly >= 0 && ly <= rect.height) {
      let found = null;
      for (let i = _radarState.hitBoxes.length - 1; i >= 0; i--) {
        const hb = _radarState.hitBoxes[i];
        const distSq = (lx - hb.x) ** 2 + (ly - hb.y) ** 2;
        if (distSq <= hb.r * hb.r) {
          found = hb;
          break;
        }
      }
      _radarState.hovered = found ? { type: found.type, id: found.item.id } : null;
      activeCanvas.style.cursor = _radarState.pickMode ? 'crosshair' : (found ? 'pointer' : 'grab');
      const tip = document.getElementById('radarHoverTip');
      if (tip) {
        if (found) {
          const it = found.item;
          tip.style.display = 'block';
          tip.style.left = `${Math.min(rect.width - 210, Math.max(8, lx + 12))}px`;
          tip.style.top = `${Math.max(8, ly - 44)}px`;
          if (found.type === 'odp') {
            tip.innerHTML = `<b>${esc(it.code)}</b> • Port ${it.free_ports}/${it.total_ports} kosong<br><span style="opacity:.8;">Jarak: ${fmtDist(it._dist)}</span>`;
          } else {
            tip.innerHTML = `<b>${esc(it.full_name)}</b><br>${it.unpaid_amount > 0 ? `<span style="color:#fda4af;">Tunggakan ${fmtRp(it.unpaid_amount)}</span>` : '<span style="color:#6ee7b7;">Lunas</span>'} • ${fmtDist(it._dist)}`;
          }
        } else {
          tip.style.display = 'none';
        }
      }
    }
  }, sig);

  window.addEventListener('mouseup', (e) => {
    const activeCanvas = document.getElementById('radarCanvas');
    if (!activeCanvas) {
      ac.abort();
      return;
    }
    if (!dragging) return;
    dragging = false;
    activeCanvas.style.cursor = _radarState.pickMode ? 'crosshair' : 'grab';
    if (!moved) {
      const rect = activeCanvas.getBoundingClientRect();
      const lx = e.clientX - rect.left;
      const ly = e.clientY - rect.top;
      if (lx < 0 || lx > rect.width || ly < 0 || ly > rect.height) return;

      if (_radarState.pickMode) {
        const ll = unprojectPx(lx, ly, rect.width, rect.height);
        _radarState.lastClickLat = ll.lat;
        _radarState.lastClickLng = ll.lng;
        _radarState.pickMode = false;
        const btn = document.getElementById('btnRadarPickMode');
        btn?.classList.remove('btn-primary');
        btn?.classList.add('btn-ghost');
        radarSetCenter(ll.lat, ll.lng, 'Pin Klik Peta');
        toast(`Pusat radar dipindahkan ke (${ll.lat.toFixed(5)}, ${ll.lng.toFixed(5)})`, 'success');
        return;
      }

      let hit = null;
      for (let i = _radarState.hitBoxes.length - 1; i >= 0; i--) {
        const hb = _radarState.hitBoxes[i];
        if ((lx - hb.x) ** 2 + (ly - hb.y) ** 2 <= hb.r * hb.r) {
          hit = hb;
          break;
        }
      }
      if (hit) {
        _radarState.selected = { type: hit.type, id: hit.item.id };
        updateSelectedOverlay();
        renderRightSidebar();
        drawRadarCanvas();
      }
    }
  }, sig);

  canvas.addEventListener('wheel', (e) => {
    e.preventDefault();
    const rect = canvas.getBoundingClientRect();
    const lx = e.clientX - rect.left;
    const ly = e.clientY - rect.top;
    const before = unprojectPx(lx, ly, rect.width, rect.height);
    const delta = e.deltaY < 0 ? 0.6 : -0.6;
    const nextZ = Math.max(6.0, Math.min(18.5, _radarState.zoom + delta));
    _radarState.zoom = nextZ;
    // Keep cursor coordinate anchored
    const afterWx = lngToWorldX(before.lng, nextZ) - (lx - rect.width / 2);
    const afterWy = latToWorldY(before.lat, nextZ) - (ly - rect.height / 2);
    const nextCenter = worldToLngLat(afterWx, afterWy, nextZ);
    _radarState.viewLat = nextCenter.lat;
    _radarState.viewLng = nextCenter.lng;
    drawRadarCanvas();
  }, { passive: false });
}

async function radar_tikor(el) {
  _radarState.el = el;
  const firstLoad = !_radarState.data;
  el.innerHTML = `<div class="card" style="padding:36px;text-align:center;color:var(--text-secondary);">Memuat data Radar Tikor ODP, Pelanggan &amp; Tunggakan...</div>`;

  const res = await api('radar_overview');
  const d = res.data || {};
  _radarState.data = d;

  const popKey = String(d.pop_scope ?? 'all');
  const popChanged = _radarState.lastPopKey !== popKey;
  _radarState.lastPopKey = popKey;

  if ((firstLoad || popChanged) && d.default_center) {
    _radarState.centerLat = Number(d.default_center.lat || -6.2615);
    _radarState.centerLng = Number(d.default_center.lng || 106.8195);
    _radarState.centerLabel = d.default_center_label || 'Pusat Jaringan POP';
    _radarState.viewLat = _radarState.centerLat;
    _radarState.viewLng = _radarState.centerLng;
  }

  const s = d.summary || {};
  const areas = d.areas || [];

  el.innerHTML = `
    <div class="radar-kpi-grid">
      <button type="button" class="radar-kpi-card cyan" id="kpiOdp">
        <div class="radar-kpi-lbl">ODP TERPINDAI GPS</div>
        <div class="radar-kpi-val">${s.odps_with_gps || 0} <span style="font-size:13px;font-weight:600;opacity:.75;">/ ${s.total_odps || 0}</span></div>
        <div class="radar-kpi-sub">Node FTTH pada radar aktif</div>
      </button>
      <button type="button" class="radar-kpi-card emerald" id="kpiCust">
        <div class="radar-kpi-lbl">PELANGGAN BER-TIKOR</div>
        <div class="radar-kpi-val">${s.customers_with_gps || 0} <span style="font-size:12px;font-weight:600;opacity:.8;">GPS • ${s.customers_estimated_gps || 0} Est.</span></div>
        <div class="radar-kpi-sub">Total ${s.total_customers || 0} pelanggan aktif</div>
      </button>
      <button type="button" class="radar-kpi-card rose" id="kpiUnpaid">
        <div class="radar-kpi-lbl">PELANGGAN BELUM BAYAR</div>
        <div class="radar-kpi-val">${s.unpaid_customers || 0} Plg</div>
        <div class="radar-kpi-sub">Tunggakan ${fmtRp(s.unpaid_total_amount || 0)}</div>
      </button>
      <button type="button" class="radar-kpi-card amber" id="kpiIsolir">
        <div class="radar-kpi-lbl">TERISOLIR SAAT INI</div>
        <div class="radar-kpi-val">${s.isolated_customers || 0} Plg</div>
        <div class="radar-kpi-sub">Prioritas kunjungan penagihan</div>
      </button>
      <button type="button" class="radar-kpi-card slate" id="kpiMissing">
        <div class="radar-kpi-lbl">BELUM PUNYA TIKOR GPS</div>
        <div class="radar-kpi-val">${(s.customers_no_coord || 0) + (s.customers_estimated_gps || 0)} Plg</div>
        <div class="radar-kpi-sub">${(s.customers_no_coord || 0) > 0 ? `${s.customers_no_coord} tanpa lokasi • klik untuk set` : `${s.customers_estimated_gps || 0} est. ODP • klik set GPS`}</div>
      </button>
    </div>

    <div class="card" style="padding:12px 14px;margin-bottom:14px;">
      <div class="radar-toolbar">
        <div class="radar-toolbar-row">
          <input class="input" id="radarSearchInp" value="${esc(_radarState.q)}" placeholder="🔍 Cari nama pelanggan, kode ODP, PPPoE, SN ONT, alamat..." style="flex:1;min-width:210px;">
          <select class="input" id="radarAreaSel" style="width:165px;">
            <option value="all">Semua Area (${areas.length})</option>
            ${areas.map(a => `<option value="${esc(a)}" ${_radarState.area === a ? 'selected' : ''}>${esc(a)}</option>`).join('')}
          </select>
          <select class="input" id="radarRadiusSel" style="width:155px;">
            <option value="250" ${_radarState.radiusM === 250 ? 'selected' : ''}>Radius 250 m</option>
            <option value="500" ${_radarState.radiusM === 500 ? 'selected' : ''}>Radius 500 m</option>
            <option value="1000" ${_radarState.radiusM === 1000 ? 'selected' : ''}>Radius 1 km</option>
            <option value="2000" ${_radarState.radiusM === 2000 ? 'selected' : ''}>Radius 2 km</option>
            <option value="5000" ${_radarState.radiusM === 5000 ? 'selected' : ''}>Radius 5 km</option>
            <option value="0" ${_radarState.radiusM === 0 ? 'selected' : ''}>Semua Jarak</option>
          </select>
        </div>

        <div class="radar-toolbar-row" style="justify-content:space-between;margin-top:8px;">
          <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
            <button type="button" class="radar-layer-pill ${_radarState.layers.odp ? 'active cyan' : ''}" data-layer="odp">🟦 ODP</button>
            <button type="button" class="radar-layer-pill ${_radarState.layers.paid ? 'active emerald' : ''}" data-layer="paid">🟢 Lunas / Aktif</button>
            <button type="button" class="radar-layer-pill ${_radarState.layers.unpaid ? 'active rose' : ''}" data-layer="unpaid">🔴 Belum Bayar / Isolir</button>
            <button type="button" class="radar-layer-pill ${_radarState.layers.links ? 'active indigo' : ''}" data-layer="links">〰️ Garis ODP</button>
            <button type="button" class="btn ${_radarState.osmMode ? 'btn-primary' : 'btn-ghost'} btn-xs" id="btnRadarOsmMode" onclick="Views.radarToggleOsm()">🗺️ Peta Jalan OSM</button>
          </div>
          <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
            <span class="badge badge-muted mono" id="radarCenterCoordBadge" style="font-size:10.5px;">${esc(_radarState.centerLabel)} (${_radarState.centerLat.toFixed(5)}, ${_radarState.centerLng.toFixed(5)})</span>
            <button type="button" class="btn btn-ghost btn-xs" onclick="Views.radarUseMyGps()">📍 GPS Saya</button>
            <button type="button" class="btn ${_radarState.pickMode ? 'btn-primary' : 'btn-ghost'} btn-xs" id="btnRadarPickMode" onclick="Views.radarTogglePickMode()">🖱️ Pin Klik Peta</button>
            <button type="button" class="btn btn-ghost btn-xs" onclick="Views.radarApplyCenterCoordPrompt()">⌨️ Input Tikor</button>
            <button type="button" class="btn btn-ghost btn-xs" onclick="Views.radarFitBounds(true)">🎯 Pas Peta</button>
          </div>
        </div>
      </div>
    </div>

    <div class="radar-workspace">
      <div class="radar-map-card">
        <canvas id="radarCanvas" style="width:100%;height:100%;display:block;cursor:grab;"></canvas>
        <div id="radarHoverTip" class="radar-hover-tip" style="display:none;"></div>
        <div class="radar-zoom-ctrl">
          <button type="button" class="btn btn-ghost btn-xs" id="btnRadarZoomIn" title="Perbesar">+</button>
          <button type="button" class="btn btn-ghost btn-xs" id="btnRadarZoomOut" title="Perkecil">−</button>
        </div>
        <div class="radar-legend-bar">
          <span><i style="background:#06b6d4;"></i> ODP Siap</span>
          <span><i style="background:#6366f1;"></i> ODP Penuh</span>
          <span><i style="background:#10b981;"></i> Pelanggan Lunas</span>
          <span><i style="background:#f43f5e;"></i> Belum Bayar / Isolir</span>
          <span><i style="background:#facc15;"></i> Pusat Radar</span>
        </div>
        <div id="radarSelectedOverlay">${buildSelectedOverlayHtml()}</div>
      </div>

      <div class="radar-side-card" id="radarRightPanel"></div>
    </div>
  `;

  // Wire KPI shortcuts
  document.getElementById('kpiOdp')?.addEventListener('click', () => radarSwitchRightTab('odp'));
  document.getElementById('kpiCust')?.addEventListener('click', () => radarSwitchRightTab('all'));
  document.getElementById('kpiUnpaid')?.addEventListener('click', () => radarSwitchRightTab('unpaid'));
  document.getElementById('kpiIsolir')?.addEventListener('click', () => radarSwitchRightTab('unpaid'));
  document.getElementById('kpiMissing')?.addEventListener('click', () => {
    _radarState.missingOnly = !_radarState.missingOnly;
    renderRightSidebar();
  });

  // Wire controls
  document.getElementById('radarSearchInp')?.addEventListener('input', (e) => {
    _radarState.q = e.target.value;
    renderRightSidebar();
    drawRadarCanvas();
  });
  document.getElementById('radarAreaSel')?.addEventListener('change', (e) => {
    _radarState.area = e.target.value;
    renderRightSidebar();
    radarFitBounds(false);
  });
  document.getElementById('radarRadiusSel')?.addEventListener('change', (e) => {
    _radarState.radiusM = Number(e.target.value || 0);
    renderRightSidebar();
    drawRadarCanvas();
  });
  el.querySelectorAll('.radar-layer-pill').forEach(btn => {
    btn.addEventListener('click', () => {
      const k = btn.getAttribute('data-layer');
      _radarState.layers[k] = !_radarState.layers[k];
      btn.classList.toggle('active', _radarState.layers[k]);
      drawRadarCanvas();
    });
  });

  document.getElementById('btnRadarZoomIn')?.addEventListener('click', () => {
    _radarState.zoom = Math.min(18.5, _radarState.zoom + 0.7);
    drawRadarCanvas();
  });
  document.getElementById('btnRadarZoomOut')?.addEventListener('click', () => {
    _radarState.zoom = Math.max(6.0, _radarState.zoom - 0.7);
    drawRadarCanvas();
  });

  const canvas = document.getElementById('radarCanvas');
  if (canvas) attachCanvasInteraction(canvas);

  renderRightSidebar();
  if (firstLoad || popChanged) radarFitBounds(true, 18);
  startRadarAnimation();
}

export const exportsMap = {
  radar_tikor,
  openRadarCoordModal,
  radarSetCenter,
  radarOpenWaTagih,
  radarSelectNode,
  radarSwitchRightTab,
  radarApplyCenterCoordPrompt,
  radarUseMyGps,
  radarFitBounds,
  radarTogglePickMode,
  radarToggleOsm,
};

export default exportsMap;
