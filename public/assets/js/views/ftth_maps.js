/**
 * VizBill — Peta Topologi FTTH (POP -> OLT -> ODP -> Pelanggan)
 * Interactive HiDPI Web Mercator Geo-Topology Canvas + Optional OSM Tile Underlay
 */
import {
  api,
  esc,
  escJs,
  statusBadge,
  opticalBadge,
  toast,
  openModal,
  closeModal,
  navigate,
} from './shared.js?v=12.13';

const _tileCache = new Map();
let _mapRaf = null;
let _windowBound = false;

const NODE_COLORS = {
  pop:      { fill: '#8b5cf6', stroke: '#ddd6fe', glow: 'rgba(139,92,246,0.38)', label: 'POP' },
  olt:      { fill: '#3b82f6', stroke: '#bfdbfe', glow: 'rgba(59,130,246,0.35)', label: 'OLT' },
  odp:      { fill: '#06b6d4', stroke: '#a5f3fc', glow: 'rgba(6,182,212,0.35)', label: 'ODP' },
  customer_ok:   { fill: '#10b981', stroke: '#a7f3d0', glow: 'rgba(16,185,129,0.32)', label: 'Pelanggan' },
  customer_warn: { fill: '#f59e0b', stroke: '#fde68a', glow: 'rgba(245,158,11,0.32)', label: 'Redaman Tinggi' },
  customer_los:  { fill: '#f43f5e', stroke: '#fecdd3', glow: 'rgba(244,63,94,0.38)', label: 'Offline / LOS' },
};

const _st = {
  data: null,
  lastPopKey: '__init__',
  style: 'dark', // 'dark' | 'light' | 'osm'
  curved: true,
  zoom: 14,
  viewLat: -6.2615,
  viewLng: 106.8195,
  search: '',
  area: '',
  layers: { pop: true, olt: true, odp: true, customer: true, links: true, labels: true },
  selectedKey: null,   // "pop:1" | "olt:2" | "odp:3" | "customer:4"
  hoveredKey: null,
  highlightSet: new Set(),
  highlightLinkIds: new Set(),
  repositionNode: null, // { node_type, id, label }
  cursorCoord: null,
  isDragging: false,
  dragMoved: false,
  dragStartX: 0,
  dragStartY: 0,
  dragStartLng: 0,
  dragStartLat: 0,
  nodesIndex: new Map(),
  renderedNodes: [],
  pulsePhase: 0,
  autoFittedOnce: false,
};

function nodeKey(type, id) {
  return `${type}:${Number(id)}`;
}

function isValidCoord(lat, lng) {
  const la = Number(lat);
  const lo = Number(lng);
  return lat !== null && lng !== null && lat !== '' && lng !== ''
    && Number.isFinite(la) && Number.isFinite(lo)
    && la >= -90 && la <= 90 && lo >= -180 && lo <= 180
    && !(Math.abs(la) < 0.0001 && Math.abs(lo) < 0.0001);
}

function lngToWorldX(lng, zoom) {
  return ((Number(lng) + 180) / 360) * 256 * Math.pow(2, zoom);
}

function latToWorldY(lat, zoom) {
  const clamped = Math.max(-85.0511, Math.min(85.0511, Number(lat)));
  const rad = (clamped * Math.PI) / 180;
  const n = Math.log(Math.tan(Math.PI / 4 + rad / 2));
  return (1 - n / Math.PI) / 2 * 256 * Math.pow(2, zoom);
}

function worldToLngLat(wx, wy, zoom) {
  const scale = 256 * Math.pow(2, zoom);
  const lng = (wx / scale) * 360 - 180;
  const n = Math.PI - (2 * Math.PI * wy) / scale;
  const lat = (180 / Math.PI) * Math.atan(0.5 * (Math.exp(n) - Math.exp(-n)));
  return { lat, lng };
}

function project(lat, lng, width, height) {
  const cx = lngToWorldX(_st.viewLng, _st.zoom);
  const cy = latToWorldY(_st.viewLat, _st.zoom);
  return {
    x: width / 2 + (lngToWorldX(lng, _st.zoom) - cx),
    y: height / 2 + (latToWorldY(lat, _st.zoom) - cy),
  };
}

function screenToLatLng(sx, sy, width, height) {
  const cx = lngToWorldX(_st.viewLng, _st.zoom);
  const cy = latToWorldY(_st.viewLat, _st.zoom);
  return worldToLngLat(cx + (sx - width / 2), cy + (sy - height / 2), _st.zoom);
}

function fmtDistance(meters) {
  const m = Number(meters || 0);
  if (!Number.isFinite(m) || m <= 0) return '0 m';
  if (m >= 1000) return `${(m / 1000).toFixed(2)} km`;
  return `${Math.round(m)} m`;
}

function loadOsmTile(z, x, y, redrawCb) {
  const max = Math.pow(2, z);
  const wx = ((x % max) + max) % max;
  if (y < 0 || y >= max) return null;
  const key = `${z}/${wx}/${y}`;
  const existing = _tileCache.get(key);
  if (existing) return existing;
  const entry = { img: new Image(), loaded: false, failed: false };
  entry.img.crossOrigin = 'anonymous';
  entry.img.onload = () => { entry.loaded = true; if (typeof redrawCb === 'function') redrawCb(); };
  entry.img.onerror = () => { entry.failed = true; };
  entry.img.src = `https://tile.openstreetmap.org/${z}/${wx}/${y}.png`;
  if (_tileCache.size > 260) {
    const firstKey = _tileCache.keys().next().value;
    if (firstKey) _tileCache.delete(firstKey);
  }
  _tileCache.set(key, entry);
  return entry;
}

function rebuildNodeIndex() {
  _st.nodesIndex.clear();
  const d = _st.data;
  if (!d) return;
  (d.pops || []).forEach(n => _st.nodesIndex.set(nodeKey('pop', n.id), { ...n, node_type: 'pop' }));
  (d.olts || []).forEach(n => _st.nodesIndex.set(nodeKey('olt', n.id), { ...n, node_type: 'olt' }));
  (d.odps || []).forEach(n => _st.nodesIndex.set(nodeKey('odp', n.id), { ...n, node_type: 'odp' }));
  (d.customers || []).forEach(n => _st.nodesIndex.set(nodeKey('customer', n.id), { ...n, node_type: 'customer' }));
}

function computeConnectedGraph(rootKey) {
  _st.highlightSet.clear();
  _st.highlightLinkIds.clear();
  if (!rootKey || !_st.data) return;
  const links = _st.data.links || [];
  _st.highlightSet.add(rootKey);

  // Build adjacency for upstream and downstream so POP -> OLT -> ODP -> Customer traces smoothly
  const parentMap = new Map(); // childKey -> [{ link, otherKey }]
  const childMap = new Map();  // parentKey -> [{ link, otherKey }]
  for (const lk of links) {
    const sKey = nodeKey(lk.source_type, lk.source_id);
    const tKey = nodeKey(lk.target_type, lk.target_id);
    if (!childMap.has(sKey)) childMap.set(sKey, []);
    childMap.get(sKey).push({ link: lk, otherKey: tKey });
    if (!parentMap.has(tKey)) parentMap.set(tKey, []);
    parentMap.get(tKey).push({ link: lk, otherKey: sKey });
  }

  // Walk UPSTREAM
  const upQueue = [rootKey];
  const seenUp = new Set([rootKey]);
  while (upQueue.length) {
    const cur = upQueue.shift();
    for (const edge of (parentMap.get(cur) || [])) {
      _st.highlightLinkIds.add(edge.link.id);
      _st.highlightSet.add(edge.otherKey);
      if (!seenUp.has(edge.otherKey)) {
        seenUp.add(edge.otherKey);
        upQueue.push(edge.otherKey);
      }
    }
  }

  // Walk DOWNSTREAM
  const downQueue = [rootKey];
  const seenDown = new Set([rootKey]);
  while (downQueue.length) {
    const cur = downQueue.shift();
    for (const edge of (childMap.get(cur) || [])) {
      _st.highlightLinkIds.add(edge.link.id);
      _st.highlightSet.add(edge.otherKey);
      if (!seenDown.has(edge.otherKey)) {
        seenDown.add(edge.otherKey);
        downQueue.push(edge.otherKey);
      }
    }
  }
}

function getAllMappedNodes() {
  const out = [];
  for (const n of _st.nodesIndex.values()) {
    if (isValidCoord(n.latitude, n.longitude)) out.push(n);
  }
  return out;
}

function fitAllNodes() {
  const pts = getAllMappedNodes();
  if (!pts.length) {
    _st.viewLat = -6.2615;
    _st.viewLng = 106.8195;
    _st.zoom = 13.5;
    return;
  }
  if (pts.length === 1) {
    _st.viewLat = Number(pts[0].latitude);
    _st.viewLng = Number(pts[0].longitude);
    _st.zoom = 15.5;
    return;
  }
  let minLat = 90, maxLat = -90, minLng = 180, maxLng = -180;
  for (const p of pts) {
    const la = Number(p.latitude);
    const lo = Number(p.longitude);
    if (la < minLat) minLat = la;
    if (la > maxLat) maxLat = la;
    if (lo < minLng) minLng = lo;
    if (lo > maxLng) maxLng = lo;
  }
  _st.viewLat = (minLat + maxLat) / 2;
  _st.viewLng = (minLng + maxLng) / 2;

  const canvas = document.getElementById('ftthMapCanvas');
  const w = Math.max(480, (canvas ? canvas.clientWidth : 980) - 160);
  const h = Math.max(340, (canvas ? canvas.clientHeight : 600) - 140);
  const spanLng = Math.max(0.002, maxLng - minLng);
  const latY1 = Math.log(Math.tan(Math.PI / 4 + (Math.max(-85, minLat) * Math.PI) / 360));
  const latY2 = Math.log(Math.tan(Math.PI / 4 + (Math.min(85, maxLat) * Math.PI) / 360));
  const spanY = Math.max(0.002, Math.abs(latY2 - latY1) / Math.PI);
  const zLng = Math.log2((w * 360) / (256 * spanLng));
  const zLat = Math.log2(h / (256 * spanY * 0.5));
  _st.zoom = Math.max(5, Math.min(17.5, Math.min(zLng, zLat) - 0.15));
}

function getCustomerStyle(c) {
  const rx = Number(c.rx_power_dbm || 0);
  if (!c.is_online || String(c.status || '').toLowerCase() === 'isolated') return NODE_COLORS.customer_los;
  if (rx !== 0 && rx < -27) return NODE_COLORS.customer_warn;
  return NODE_COLORS.customer_ok;
}

function matchesSearchAndArea(node) {
  if (_st.area) {
    const a = String(node.area || node.area_name || node.city || '').trim();
    if (node.node_type !== 'pop' && node.node_type !== 'olt' && a !== _st.area) return false;
  }
  const q = _st.search.trim().toLowerCase();
  if (!q) return true;
  const hay = [
    node.code,
    node.customer_code,
    node.name,
    node.full_name,
    node.area,
    node.area_name,
    node.brand,
    node.pppoe_username,
    node.ont_serial,
  ].filter(Boolean).join(' ').toLowerCase();
  return hay.includes(q);
}

function drawCurvedOrStraightFiber(ctx, p1, p2, curved, tier) {
  ctx.beginPath();
  ctx.moveTo(p1.x, p1.y);
  if (!curved) {
    ctx.lineTo(p2.x, p2.y);
    return { cx: (p1.x + p2.x) / 2, cy: (p1.y + p2.y) / 2, isCurve: false };
  }
  const dx = p2.x - p1.x;
  const dy = p2.y - p1.y;
  const dist = Math.hypot(dx, dy);
  if (dist < 14) {
    ctx.lineTo(p2.x, p2.y);
    return { cx: (p1.x + p2.x) / 2, cy: (p1.y + p2.y) / 2, isCurve: false };
  }
  const bendFactor = tier === 'backbone' ? 0.14 : (tier === 'distribution' ? 0.16 : 0.12);
  const offset = Math.min(48, dist * bendFactor);
  const nx = -dy / dist;
  const ny = dx / dist;
  const ctrlX = (p1.x + p2.x) / 2 + nx * offset;
  const ctrlY = (p1.y + p2.y) / 2 + ny * offset;
  ctx.quadraticCurveTo(ctrlX, ctrlY, p2.x, p2.y);
  return { cx: ctrlX, cy: ctrlY, isCurve: true };
}

function pointOnPath(p1, p2, curveInfo, t) {
  if (!curveInfo || !curveInfo.isCurve) {
    return { x: p1.x + (p2.x - p1.x) * t, y: p1.y + (p2.y - p1.y) * t };
  }
  const mt = 1 - t;
  return {
    x: mt * mt * p1.x + 2 * mt * t * curveInfo.cx + t * t * p2.x,
    y: mt * mt * p1.y + 2 * mt * t * curveInfo.cy + t * t * p2.y,
  };
}

function drawCanvas() {
  const canvas = document.getElementById('ftthMapCanvas');
  if (!canvas || !canvas.isConnected) return;
  const ctx = canvas.getContext('2d');
  if (!ctx) return;

  const dpr = Math.max(1, Math.min(2.5, window.devicePixelRatio || 1));
  const w = canvas.clientWidth || 960;
  const h = canvas.clientHeight || 600;
  if (canvas.width !== Math.round(w * dpr) || canvas.height !== Math.round(h * dpr)) {
    canvas.width = Math.round(w * dpr);
    canvas.height = Math.round(h * dpr);
  }

  ctx.save();
  ctx.scale(dpr, dpr);

  const isDark = _st.style === 'dark';
  const isOsm = _st.style === 'osm';

  // 1. Background
  if (isDark) {
    const grad = ctx.createRadialGradient(w * 0.5, h * 0.45, 40, w * 0.5, h * 0.5, Math.max(w, h) * 0.8);
    grad.addColorStop(0, '#0f172a');
    grad.addColorStop(1, '#070b14');
    ctx.fillStyle = grad;
    ctx.fillRect(0, 0, w, h);
  } else {
    ctx.fillStyle = isOsm ? '#e8edf3' : '#f8fafc';
    ctx.fillRect(0, 0, w, h);
  }

  // 2. Optional OSM Tiles or Architectural Grid
  if (isOsm) {
    const zInt = Math.max(2, Math.min(18, Math.round(_st.zoom)));
    const scaleFactor = Math.pow(2, _st.zoom - zInt);
    const tilePx = 256 * scaleFactor;
    const cx = lngToWorldX(_st.viewLng, _st.zoom);
    const cy = latToWorldY(_st.viewLat, _st.zoom);
    const left = cx - w / 2;
    const top = cy - h / 2;
    const tx0 = Math.floor(left / tilePx);
    const ty0 = Math.floor(top / tilePx);
    const tx1 = Math.ceil((left + w) / tilePx);
    const ty1 = Math.ceil((top + h) / tilePx);
    for (let tx = tx0; tx <= tx1; tx++) {
      for (let ty = ty0; ty <= ty1; ty++) {
        const entry = loadOsmTile(zInt, tx, ty, () => {});
        const dx = tx * tilePx - left;
        const dy = ty * tilePx - top;
        if (entry && entry.loaded) {
          ctx.drawImage(entry.img, dx, dy, tilePx + 0.6, tilePx + 0.6);
        } else {
          ctx.strokeStyle = 'rgba(148,163,184,0.22)';
          ctx.strokeRect(dx, dy, tilePx, tilePx);
        }
      }
    }
    // Slight contrast veil so glowing fiber lines pop nicely over street map
    ctx.fillStyle = 'rgba(15, 23, 42, 0.16)';
    ctx.fillRect(0, 0, w, h);
  } else {
    // Sleek crisp engineering grid
    const gridSpacing = 44;
    const offsetX = ((-lngToWorldX(_st.viewLng, _st.zoom)) % gridSpacing + gridSpacing) % gridSpacing;
    const offsetY = ((-latToWorldY(_st.viewLat, _st.zoom)) % gridSpacing + gridSpacing) % gridSpacing;
    ctx.strokeStyle = isDark ? 'rgba(56, 189, 248, 0.055)' : 'rgba(148, 163, 184, 0.18)';
    ctx.lineWidth = 1;
    ctx.beginPath();
    for (let x = offsetX; x < w; x += gridSpacing) {
      ctx.moveTo(x, 0);
      ctx.lineTo(x, h);
    }
    for (let y = offsetY; y < h; y += gridSpacing) {
      ctx.moveTo(0, y);
      ctx.lineTo(w, y);
    }
    ctx.stroke();
  }

  const activeFocus = _st.selectedKey || _st.hoveredKey;
  const hasFilterDim = Boolean(activeFocus);
  const links = (_st.data && _st.data.links) ? _st.data.links : [];

  // 3. Fiber Cable Connections (POP -> OLT -> ODP -> Pelanggan)
  if (_st.layers.links) {
    for (const lk of links) {
      if (lk.tier === 'backbone' && (!_st.layers.pop || !_st.layers.olt)) continue;
      if (lk.tier === 'distribution' && (!_st.layers.olt || !_st.layers.odp)) continue;
      if (lk.tier === 'dropcore' && (!_st.layers.odp || !_st.layers.customer)) continue;

      const src = _st.nodesIndex.get(nodeKey(lk.source_type, lk.source_id));
      const dst = _st.nodesIndex.get(nodeKey(lk.target_type, lk.target_id));
      if (!src || !dst || !isValidCoord(src.latitude, src.longitude) || !isValidCoord(dst.latitude, dst.longitude)) continue;

      const p1 = project(src.latitude, src.longitude, w, h);
      const p2 = project(dst.latitude, dst.longitude, w, h);
      if ((p1.x < -120 && p2.x < -120) || (p1.x > w + 120 && p2.x > w + 120)
        || (p1.y < -120 && p2.y < -120) || (p1.y > h + 120 && p2.y > h + 120)) {
        continue;
      }

      const isHi = _st.highlightLinkIds.has(lk.id);
      const dim = hasFilterDim && !isHi;

      let stroke = '#06b6d4';
      let baseW = 1.9;
      let dashed = false;
      if (lk.tier === 'backbone') {
        stroke = isDark || isOsm ? '#a78bfa' : '#7c3aed';
        baseW = 3.2;
      } else if (lk.tier === 'distribution') {
        stroke = isDark || isOsm ? '#38bdf8' : '#0284c7';
        baseW = 2.3;
      } else {
        if (lk.state === 'los') {
          stroke = '#f43f5e';
          dashed = true;
          baseW = 1.5;
        } else if (lk.state === 'warning') {
          stroke = '#f59e0b';
          baseW = 1.6;
        } else {
          stroke = '#10b981';
          baseW = 1.6;
        }
      }

      ctx.save();
      ctx.globalAlpha = dim ? 0.16 : (isHi ? 0.98 : 0.72);
      ctx.lineCap = 'round';

      if (isHi || lk.tier === 'backbone') {
        ctx.shadowColor = stroke;
        ctx.shadowBlur = isHi ? 12 : 6;
      }
      if (dashed) {
        ctx.setLineDash([5, 5]);
        ctx.lineDashOffset = -((_st.pulsePhase * 40) % 20);
      }

      ctx.strokeStyle = stroke;
      ctx.lineWidth = isHi ? baseW + 1.4 : baseW;
      const curveInfo = drawCurvedOrStraightFiber(ctx, p1, p2, _st.curved, lk.tier);
      ctx.stroke();

      // Animated light packet travelling down active fiber lines
      if (!dashed && (isHi || lk.tier !== 'dropcore' || _st.zoom >= 14.2)) {
        const speed = lk.tier === 'backbone' ? 0.55 : (lk.tier === 'distribution' ? 0.42 : 0.34);
        const t = (_st.pulsePhase * speed + (Number(lk.target_id || 1) % 7) * 0.13) % 1;
        const pt = pointOnPath(p1, p2, curveInfo, t);
        ctx.setLineDash([]);
        ctx.shadowBlur = 8;
        ctx.fillStyle = '#ffffff';
        ctx.beginPath();
        ctx.arc(pt.x, pt.y, isHi ? 3.2 : 2.1, 0, Math.PI * 2);
        ctx.fill();
      }

      // Distance badge mid-cable when highlighted
      if (isHi && Number(lk.length_m || 0) > 0 && (lk.tier !== 'dropcore' || isHi)) {
        const mid = pointOnPath(p1, p2, curveInfo, 0.5);
        const distTxt = fmtDistance(lk.length_m);
        ctx.setLineDash([]);
        ctx.shadowBlur = 0;
        ctx.font = '700 10px Inter, system-ui, sans-serif';
        const tw = ctx.measureText(distTxt).width + 10;
        ctx.fillStyle = isDark ? 'rgba(15, 23, 42, 0.88)' : 'rgba(255, 255, 255, 0.92)';
        ctx.beginPath();
        ctx.roundRect(mid.x - tw / 2, mid.y - 9, tw, 18, 6);
        ctx.fill();
        ctx.strokeStyle = stroke;
        ctx.lineWidth = 1;
        ctx.stroke();
        ctx.fillStyle = isDark ? '#f8fafc' : '#0f172a';
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.fillText(distTxt, mid.x, mid.y);
      }

      ctx.restore();
    }
  }

  // 4. Render Nodes cleanly bottom-up: customer -> odp -> olt -> pop
  const drawList = [];
  const typesOrder = [
    ['customer', _st.layers.customer],
    ['odp', _st.layers.odp],
    ['olt', _st.layers.olt],
    ['pop', _st.layers.pop],
  ];

  for (const [tName, enabled] of typesOrder) {
    if (!enabled) continue;
    for (const node of _st.nodesIndex.values()) {
      if (node.node_type !== tName) continue;
      if (!isValidCoord(node.latitude, node.longitude)) continue;
      if (!matchesSearchAndArea(node)) continue;
      const p = project(node.latitude, node.longitude, w, h);
      if (p.x < -50 || p.x > w + 50 || p.y < -50 || p.y > h + 50) continue;

      const key = nodeKey(tName, node.id);
      let palette = NODE_COLORS[tName];
      let radius = tName === 'pop' ? 13 : (tName === 'olt' ? 11 : (tName === 'odp' ? 8.5 : 5.5));
      if (tName === 'customer') palette = getCustomerStyle(node);

      drawList.push({ key, node, tName, x: p.x, y: p.y, radius, palette });
    }
  }

  _st.renderedNodes = drawList;

  for (const item of drawList) {
    const isSel = _st.selectedKey === item.key;
    const isHov = _st.hoveredKey === item.key;
    const isHi = _st.highlightSet.has(item.key);
    const dim = hasFilterDim && !isHi;

    ctx.save();
    ctx.globalAlpha = dim ? 0.28 : 1;

    // Halo pulse on active/selected node or LOS customer
    if (isSel || isHov || (item.tName === 'customer' && !item.node.is_online)) {
      const pulse = 1 + Math.sin(_st.pulsePhase * 4.5) * 0.22;
      ctx.fillStyle = item.palette.glow;
      ctx.beginPath();
      ctx.arc(item.x, item.y, item.radius * (isSel ? 2.1 : 1.7) * pulse, 0, Math.PI * 2);
      ctx.fill();
    }

    // Distinct modern node silhouettes: POP = hexagon, OLT = rounded square, ODP = diamond, Pelanggan = circle
    ctx.fillStyle = item.palette.fill;
    ctx.strokeStyle = isSel ? '#ffffff' : item.palette.stroke;
    ctx.lineWidth = isSel ? 2.6 : 1.6;
    if (isSel || isHov || item.tName !== 'customer') {
      ctx.shadowColor = item.palette.glow;
      ctx.shadowBlur = isSel ? 14 : 7;
    }

    ctx.beginPath();
    if (item.tName === 'pop') {
      for (let i = 0; i < 6; i++) {
        const ang = (Math.PI / 3) * i - Math.PI / 6;
        const px = item.x + item.radius * Math.cos(ang);
        const py = item.y + item.radius * Math.sin(ang);
        if (i === 0) ctx.moveTo(px, py);
        else ctx.lineTo(px, py);
      }
      ctx.closePath();
    } else if (item.tName === 'olt') {
      const r = item.radius;
      ctx.roundRect(item.x - r, item.y - r * 0.82, r * 2, r * 1.64, 5);
    } else if (item.tName === 'odp') {
      const r = item.radius * 1.1;
      ctx.moveTo(item.x, item.y - r);
      ctx.lineTo(item.x + r, item.y);
      ctx.lineTo(item.x, item.y + r);
      ctx.lineTo(item.x - r, item.y);
      ctx.closePath();
    } else {
      ctx.arc(item.x, item.y, item.radius, 0, Math.PI * 2);
    }
    ctx.fill();
    ctx.stroke();

    // Inner core glyph / short badge
    ctx.shadowBlur = 0;
    if (item.tName === 'pop' || item.tName === 'olt') {
      ctx.fillStyle = '#ffffff';
      ctx.font = '800 8px Inter, system-ui, sans-serif';
      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      ctx.fillText(item.tName === 'pop' ? 'POP' : 'OLT', item.x, item.y + 0.5);
    }

    // Labels: always show POP/OLT, show ODP when zoom >= 12.6, show Customer only when hovered/selected/searched or zoom >= 15.6
    const showLbl = _st.layers.labels && (
      isSel || isHov || isHi
      || item.tName === 'pop'
      || item.tName === 'olt'
      || (item.tName === 'odp' && _st.zoom >= 12.6)
      || (item.tName === 'customer' && (_st.zoom >= 15.7 || _st.search.trim().length >= 2))
    );
    if (showLbl) {
      const text = item.tName === 'customer'
        ? (item.node.name || item.node.customer_code)
        : (item.node.code || item.node.name);
      ctx.font = `${isSel || item.tName !== 'customer' ? '700' : '600'} 10.5px Inter, system-ui, sans-serif`;
      const tw = ctx.measureText(text).width + 10;
      const ly = item.y + item.radius + 11;
      ctx.fillStyle = isDark ? 'rgba(15, 23, 42, 0.85)' : 'rgba(255, 255, 255, 0.92)';
      ctx.beginPath();
      ctx.roundRect(item.x - tw / 2, ly - 8, tw, 16, 5);
      ctx.fill();
      ctx.strokeStyle = isDark ? 'rgba(148, 163, 184, 0.25)' : 'rgba(15, 23, 42, 0.14)';
      ctx.lineWidth = 1;
      ctx.stroke();
      ctx.fillStyle = isDark ? '#f1f5f9' : '#0f172a';
      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      ctx.fillText(text, item.x, ly);
    }

    ctx.restore();
  }

  ctx.restore();
}

function startAnimationLoop() {
  if (_mapRaf) cancelAnimationFrame(_mapRaf);
  let lastTs = performance.now();
  const tick = (now) => {
    const canvas = document.getElementById('ftthMapCanvas');
    if (!canvas || !canvas.isConnected) {
      _mapRaf = null;
      return;
    }
    const dt = Math.min(0.1, (now - lastTs) / 1000);
    lastTs = now;
    _st.pulsePhase += dt;
    drawCanvas();
    _mapRaf = requestAnimationFrame(tick);
  };
  _mapRaf = requestAnimationFrame(tick);
}

function hitTestNode(sx, sy) {
  // Check top-most rendered node first (POP -> OLT -> ODP -> Customer)
  for (let i = _st.renderedNodes.length - 1; i >= 0; i--) {
    const item = _st.renderedNodes[i];
    const hitR = item.radius + 7;
    if (Math.hypot(sx - item.x, sy - item.y) <= hitR) {
      return item;
    }
  }
  return null;
}

function bindCanvasEvents() {
  const canvas = document.getElementById('ftthMapCanvas');
  if (!canvas || canvas.dataset.bound === '1') return;
  canvas.dataset.bound = '1';

  canvas.addEventListener('mousedown', (e) => {
    if (e.button !== 0) return;
    _st.isDragging = true;
    _st.dragMoved = false;
    _st.dragStartX = e.clientX;
    _st.dragStartY = e.clientY;
    _st.dragStartLat = _st.viewLat;
    _st.dragStartLng = _st.viewLng;
  });

  if (!_windowBound) {
    _windowBound = true;
    window.addEventListener('mousemove', (e) => {
      const c = document.getElementById('ftthMapCanvas');
      if (!c || !c.isConnected) return;
      const rect = c.getBoundingClientRect();
      const sx = e.clientX - rect.left;
      const sy = e.clientY - rect.top;

      if (sx >= 0 && sy >= 0 && sx <= rect.width && sy <= rect.height) {
        const ll = screenToLatLng(sx, sy, rect.width, rect.height);
        _st.cursorCoord = ll;
        const coordReadout = document.getElementById('ftthMapCoordReadout');
        if (coordReadout) coordReadout.textContent = `${ll.lat.toFixed(5)}, ${ll.lng.toFixed(5)} · Zoom ${_st.zoom.toFixed(1)}`;
      }

      if (_st.isDragging) {
        const dx = e.clientX - _st.dragStartX;
        const dy = e.clientY - _st.dragStartY;
        if (Math.hypot(dx, dy) > 4) _st.dragMoved = true;
        if (_st.dragMoved) {
          const startWx = lngToWorldX(_st.dragStartLng, _st.zoom);
          const startWy = latToWorldY(_st.dragStartLat, _st.zoom);
          const nextLl = worldToLngLat(startWx - dx, startWy - dy, _st.zoom);
          _st.viewLat = Math.max(-85, Math.min(85, nextLl.lat));
          _st.viewLng = nextLl.lng;
          c.style.cursor = 'grabbing';
          return;
        }
      }

      if (sx >= 0 && sy >= 0 && sx <= rect.width && sy <= rect.height) {
        if (_st.repositionNode) {
          c.style.cursor = 'crosshair';
          return;
        }
        const hit = hitTestNode(sx, sy);
        const nextHov = hit ? hit.key : null;
        if (nextHov !== _st.hoveredKey) {
          _st.hoveredKey = nextHov;
          computeConnectedGraph(_st.selectedKey || _st.hoveredKey);
        }
        c.style.cursor = hit ? 'pointer' : 'grab';
      }
    });

    window.addEventListener('mouseup', () => {
      _st.isDragging = false;
      const c = document.getElementById('ftthMapCanvas');
      if (c && c.isConnected) {
        c.style.cursor = _st.repositionNode ? 'crosshair' : (_st.hoveredKey ? 'pointer' : 'grab');
      }
    });
  }

  canvas.addEventListener('click', async (e) => {
    if (_st.dragMoved) return;
    const rect = canvas.getBoundingClientRect();
    const sx = e.clientX - rect.left;
    const sy = e.clientY - rect.top;

    // If Reposition / Pin-Placement mode is active, click drops coordinate!
    if (_st.repositionNode) {
      const target = { ..._st.repositionNode };
      const ll = screenToLatLng(sx, sy, rect.width, rect.height);
      await saveNodeCoord(target.node_type, target.id, ll.lat, ll.lng);
      return;
    }

    const hit = hitTestNode(sx, sy);
    if (hit) {
      _st.selectedKey = hit.key;
      computeConnectedGraph(hit.key);
      renderInspector();
    } else if (_st.selectedKey) {
      _st.selectedKey = null;
      computeConnectedGraph(_st.hoveredKey);
      renderInspector();
    }
  });

  canvas.addEventListener('wheel', (e) => {
    e.preventDefault();
    const delta = e.deltaY < 0 ? 0.65 : -0.65;
    const nextZoom = Math.max(4, Math.min(19, _st.zoom + delta));
    if (nextZoom === _st.zoom) return;

    const rect = canvas.getBoundingClientRect();
    const sx = e.clientX - rect.left;
    const sy = e.clientY - rect.top;
    const beforeLl = screenToLatLng(sx, sy, rect.width, rect.height);

    _st.zoom = nextZoom;
    const afterLl = screenToLatLng(sx, sy, rect.width, rect.height);
    _st.viewLat = Math.max(-85, Math.min(85, _st.viewLat + (beforeLl.lat - afterLl.lat)));
    _st.viewLng += (beforeLl.lng - afterLl.lng);
  }, { passive: false });
}

async function saveNodeCoord(nodeType, id, lat, lng) {
  try {
    const res = await api('ftth_map_coord_save', {
      method: 'POST',
      body: {
        node_type: nodeType,
        id: Number(id),
        latitude: Number(lat.toFixed(7)),
        longitude: Number(lng.toFixed(7)),
      },
    });
    _st.repositionNode = null;
    updateRepositionBanner();
    toast(res.message || 'Titik koordinat berhasil diperbarui', 'success');
    _st.selectedKey = nodeKey(nodeType, id);
    await loadFtthMapData(false);
  } catch (err) {
    toast(err.message, 'error');
  }
}

function updateRepositionBanner() {
  const banner = document.getElementById('ftthMapPinBanner');
  if (!banner) return;
  if (!_st.repositionNode) {
    banner.style.display = 'none';
    banner.innerHTML = '';
    return;
  }
  banner.style.display = 'flex';
  banner.innerHTML = `
    <div style="display:flex;align-items:center;gap:8px;">
      <span style="display:inline-flex;width:10px;height:10px;border-radius:50%;background:#f59e0b;box-shadow:0 0 8px #f59e0b;"></span>
      <span><strong>Mode Pasang / Geser Tikor:</strong> Klik titik lokasi baru di peta untuk <strong>${esc(_st.repositionNode.label)}</strong></span>
    </div>
    <button type="button" class="btn btn-sm btn-secondary" onclick="Views.ftthMapCancelReposition()">Batal</button>
  `;
}

function renderInspector() {
  const box = document.getElementById('ftthMapInspector');
  if (!box) return;
  if (!_st.selectedKey) {
    box.style.display = 'none';
    box.innerHTML = '';
    return;
  }
  const n = _st.nodesIndex.get(_st.selectedKey);
  if (!n) {
    box.style.display = 'none';
    box.innerHTML = '';
    return;
  }

  const d = _st.data || {};
  const links = d.links || [];
  const typeMeta = {
    pop: { title: 'POP / Tower Utama', color: '#8b5cf6', bg: '#f5f3ff' },
    olt: { title: `OLT ${(n.brand || '').toUpperCase()} ${(n.pon_tech || '').toUpperCase()}`, color: '#2563eb', bg: '#eff6ff' },
    odp: { title: 'Optical Distribution Point (ODP)', color: '#0891b2', bg: '#ecfeff' },
    customer: { title: 'Pelanggan FTTH / ONT', color: '#059669', bg: '#ecfdf5' },
  }[n.node_type] || { title: 'Node FTTH', color: '#475569', bg: '#f1f5f9' };

  // Find direct upstream & downstream links
  const upstream = links.filter(l => l.target_type === n.node_type && Number(l.target_id) === Number(n.id));
  const downstream = links.filter(l => l.source_type === n.node_type && Number(l.source_id) === Number(n.id));

  let infoRows = '';
  if (n.node_type === 'pop') {
    infoRows = `
      <div class="ftth-ins-grid">
        <div><span>Kota / Wilayah</span><strong>${esc(n.city || '-')}</strong></div>
        <div><span>Backbone</span><strong>${esc(n.backbone_gbps || 10)} Gbps</strong></div>
        <div><span>Jumlah OLT</span><strong>${Number(n.olt_count || 0)} unit</strong></div>
        <div><span>Pelanggan</span><strong>${Number(n.customer_count || 0)} aktif</strong></div>
      </div>`;
  } else if (n.node_type === 'olt') {
    infoRows = `
      <div class="ftth-ins-grid">
        <div><span>Host / IP</span><strong class="mono">${esc(n.host || '-')}</strong></div>
        <div><span>Teknologi</span><strong>${esc(String(n.pon_tech || 'EPON').toUpperCase())} · ${Number(n.pon_ports || 8)} PON</strong></div>
        <div><span>Suhu Board</span><strong>${Number(n.board_temp_c || 0) > 0 ? `${n.board_temp_c} °C` : '-'}</strong></div>
        <div><span>ODP Terhubung</span><strong>${Number(n.odp_count || 0)} ODP</strong></div>
      </div>`;
  } else if (n.node_type === 'odp') {
    const used = Number(n.used_ports || 0);
    const total = Number(n.total_ports || 8);
    infoRows = `
      <div class="ftth-ins-grid">
        <div><span>Port Terpakai</span><strong>${used} / ${total} port</strong></div>
        <div><span>PON OLT</span><strong>${n.olt_name ? `${esc(n.olt_name)} (PON ${Number(n.olt_pon_port || 1)})` : 'Belum dikaitkan'}</strong></div>
        <div><span>Area</span><strong>${esc(n.area || '-')}</strong></div>
        <div><span>Rata-rata RX</span><strong>${n.avg_rx_dbm !== null && n.avg_rx_dbm !== undefined ? opticalBadge(n.avg_rx_dbm) : '-'}</strong></div>
      </div>`;
  } else {
    infoRows = `
      <div class="ftth-ins-grid">
        <div><span>Paket Layanan</span><strong>${esc(n.package_name || '-')} (${Number(n.speed_down_mbps || 0)}M)</strong></div>
        <div><span>Redaman Optik</span><strong>${opticalBadge(n.rx_power_dbm)}</strong></div>
        <div><span>PPPoE / SN ONT</span><strong class="mono">${esc(n.pppoe_username || n.ont_serial || '-')}</strong></div>
        <div><span>Socket ODP</span><strong>${n.odp_id ? `Port #${Number(n.odp_port || 1)}` : 'Belum terhubung'}</strong></div>
      </div>`;
  }

  const renderConnItem = (lk, isUp) => {
    const oType = isUp ? lk.source_type : lk.target_type;
    const oId = isUp ? lk.source_id : lk.target_id;
    const other = _st.nodesIndex.get(nodeKey(oType, oId));
    if (!other) return '';
    const dotColor = NODE_COLORS[oType]?.fill || '#64748b';
    return `
      <button type="button" class="ftth-conn-chip" onclick="Views.ftthMapFocusNode('${escJs(oType)}', ${Number(oId)})">
        <span class="ftth-conn-dot" style="background:${dotColor}"></span>
        <span style="min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${esc(other.code || other.customer_code || '')} ${esc(other.name || '')}</span>
        <span class="ftth-conn-dist">${lk.length_m > 0 ? fmtDistance(lk.length_m) : esc(lk.label || '')}</span>
      </button>`;
  };

  const coordText = isValidCoord(n.latitude, n.longitude)
    ? `${Number(n.latitude).toFixed(5)}, ${Number(n.longitude).toFixed(5)}`
    : 'Belum ada koordinat GPS';

  const canRelink = n.node_type === 'odp' || n.node_type === 'customer';
  const jumpBtn = n.node_type === 'olt'
    ? `<button type="button" class="btn btn-sm btn-secondary" onclick="Views.ftthMapJumpTo('olt_remote')">Buka Remote OLT</button>`
    : (n.node_type === 'odp'
      ? `<button type="button" class="btn btn-sm btn-secondary" onclick="Views.ftthMapJumpTo('ftth')">Buka Data ODP</button>`
      : (n.node_type === 'customer'
        ? `<button type="button" class="btn btn-sm btn-secondary" onclick="Views.ftthMapJumpTo('customers')">Lihat Pelanggan</button>`
        : `<button type="button" class="btn btn-sm btn-secondary" onclick="Views.ftthMapJumpTo('pops')">Kelola POP</button>`));

  box.style.display = 'flex';
  box.innerHTML = `
    <div class="ftth-ins-head">
      <div style="min-width:0;">
        <span class="ftth-ins-pill" style="color:${typeMeta.color};background:${typeMeta.bg};">${esc(typeMeta.title)}</span>
        <div class="ftth-ins-title">${esc(n.name || n.code)}</div>
        <div class="ftth-ins-sub mono">${esc(n.code || n.customer_code || '')} · ${coordText}</div>
      </div>
      <button type="button" class="btn-icon" onclick="Views.ftthMapCloseInspector()" title="Tutup">✕</button>
    </div>

    <div class="ftth-ins-body">
      <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:10px;">
        ${statusBadge(n.node_type === 'customer' ? (n.is_online ? 'active' : (n.status || 'offline')) : (n.status || 'active'))}
        ${n.address ? `<span class="text-xs muted" style="text-align:right;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:190px;" title="${esc(n.address)}">${esc(n.address)}</span>` : ''}
      </div>

      ${infoRows}

      ${upstream.length ? `
        <div class="ftth-ins-sec">
          <div class="ftth-ins-sec-lbl">Uplink / Sumber Kabel</div>
          <div class="ftth-conn-list">${upstream.map(l => renderConnItem(l, true)).join('')}</div>
        </div>` : ''}

      ${downstream.length ? `
        <div class="ftth-ins-sec">
          <div class="ftth-ins-sec-lbl">Downstream Terhubung (${downstream.length})</div>
          <div class="ftth-conn-list">${downstream.slice(0, 8).map(l => renderConnItem(l, false)).join('')}</div>
          ${downstream.length > 8 ? `<div class="text-xs muted" style="margin-top:4px;">+${downstream.length - 8} koneksi lainnya</div>` : ''}
        </div>` : ''}
    </div>

    <div class="ftth-ins-foot">
      <button type="button" class="btn btn-sm btn-primary" onclick="Views.ftthMapStartReposition('${escJs(n.node_type)}', ${Number(n.id)})">Pindah Tikor</button>
      <button type="button" class="btn btn-sm btn-secondary" onclick="Views.ftthMapOpenCoordModal('${escJs(n.node_type)}', ${Number(n.id)})">Input GPS</button>
      ${canRelink ? `<button type="button" class="btn btn-sm btn-soft-blue" onclick="Views.ftthMapOpenLinkModal('${escJs(n.node_type)}', ${Number(n.id)})">Ubah Kabel</button>` : ''}
      ${jumpBtn}
    </div>
  `;
}

function updateSummaryHud() {
  const s = (_st.data && _st.data.summary) ? _st.data.summary : {};
  const setText = (id, txt) => {
    const el = document.getElementById(id);
    if (el) el.textContent = txt;
  };
  setText('ftthStatPop', String(s.pop_count || 0));
  setText('ftthStatOlt', String(s.olt_count || 0));
  setText('ftthStatOdp', String(s.odp_count || 0));
  setText('ftthStatCust', `${s.mapped_customers || 0}/${s.customer_count || 0}`);
  setText('ftthStatKm', `${Number(s.total_cable_km || 0).toFixed(2)} km`);

  const unmappedCount = countUnmappedNodes();
  const btn = document.getElementById('ftthUnmappedBtn');
  if (btn) {
    btn.style.display = unmappedCount > 0 ? 'inline-flex' : 'none';
    btn.textContent = `Belum Ada GPS (${unmappedCount})`;
  }
}

function countUnmappedNodes() {
  let cnt = 0;
  for (const n of _st.nodesIndex.values()) {
    if (!isValidCoord(n.latitude, n.longitude)) cnt++;
  }
  return cnt;
}

async function loadFtthMapData(autoFitIfFirst = false) {
  try {
    const res = await api('ftth_map_overview');
    _st.data = res.data || { summary: {}, pops: [], olts: [], odps: [], customers: [], links: [], areas: [] };
    rebuildNodeIndex();

    // Update area dropdown cleanly preserving choice
    const areaSel = document.getElementById('ftthMapAreaFilter');
    if (areaSel) {
      const prev = _st.area;
      const areas = _st.data.areas || [];
      areaSel.innerHTML = '<option value="">Semua Area</option>'
        + areas.map(a => `<option value="${esc(a)}">${esc(a)}</option>`).join('');
      areaSel.value = areas.includes(prev) ? prev : '';
      _st.area = areaSel.value;
    }

    if (autoFitIfFirst || !_st.autoFittedOnce) {
      fitAllNodes();
      _st.autoFittedOnce = true;
    }
    computeConnectedGraph(_st.selectedKey || _st.hoveredKey);
    updateSummaryHud();
    renderInspector();
    drawCanvas();
  } catch (err) {
    toast(err.message || 'Gagal memuat topologi FTTH', 'error');
  }
}

export async function ftth_maps(el) {
  const popKey = String(window.App?.state?.popFocusId || 'all');
  if (_st.lastPopKey !== popKey) {
    _st.lastPopKey = popKey;
    _st.selectedKey = null;
    _st.hoveredKey = null;
    _st.autoFittedOnce = false;
  }

  el.innerHTML = `
    <div class="ftth-map-shell">
      <!-- Compact Sleek Top HUD -->
      <div class="ftth-map-hud">
        <div class="ftth-hud-stats">
          <div class="ftth-stat-chip"><span class="ftth-dot" style="background:#8b5cf6"></span><span>POP</span><strong id="ftthStatPop">-</strong></div>
          <div class="ftth-stat-chip"><span class="ftth-dot" style="background:#3b82f6"></span><span>OLT</span><strong id="ftthStatOlt">-</strong></div>
          <div class="ftth-stat-chip"><span class="ftth-dot" style="background:#06b6d4"></span><span>ODP</span><strong id="ftthStatOdp">-</strong></div>
          <div class="ftth-stat-chip"><span class="ftth-dot" style="background:#10b981"></span><span>Pelanggan</span><strong id="ftthStatCust">-</strong></div>
          <div class="ftth-stat-chip ftth-stat-km" title="Estimasi total panjang kabel backbone, distribusi & dropcore">
            <span>Kabel</span><strong id="ftthStatKm">0 km</strong>
          </div>
        </div>

        <div class="ftth-hud-controls">
          <div class="ftth-search-wrap">
            <input type="text" id="ftthMapSearchInput" class="input input-sm" placeholder="Cari POP / OLT / ODP / Pelanggan..." value="${esc(_st.search)}" oninput="Views.ftthMapSearch(this.value)" />
          </div>
          <select id="ftthMapAreaFilter" class="input input-sm" style="width:auto;min-width:125px;" onchange="Views.ftthMapFilterArea(this.value)">
            <option value="">Semua Area</option>
          </select>
          <div class="ftth-seg">
            <button type="button" class="${_st.style === 'dark' ? 'active' : ''}" data-map-style="dark" onclick="Views.ftthMapSetStyle('dark')">Cyber</button>
            <button type="button" class="${_st.style === 'light' ? 'active' : ''}" data-map-style="light" onclick="Views.ftthMapSetStyle('light')">Terang</button>
            <button type="button" class="${_st.style === 'osm' ? 'active' : ''}" data-map-style="osm" onclick="Views.ftthMapSetStyle('osm')">Peta Jalan</button>
          </div>
          <button type="button" id="ftthCableModeBtn" class="btn btn-sm btn-secondary" onclick="Views.ftthMapToggleCableMode()" title="Ubah bentuk garis kabel">${_st.curved ? 'Kabel Lengkung' : 'Kabel Lurus'}</button>
          <button type="button" id="ftthUnmappedBtn" class="btn btn-sm btn-soft-purple" style="display:none;" onclick="Views.ftthMapOpenUnmappedModal()">Belum Ada GPS</button>
          <button type="button" class="btn btn-sm btn-secondary" onclick="Views.ftthMapRefresh()" title="Muat ulang data topologi">Segarkan</button>
        </div>
      </div>

      <!-- Main Map Viewport -->
      <div class="ftth-map-stage" id="ftthMapWrap">
        <canvas id="ftthMapCanvas"></canvas>

        <!-- Reposition Banner -->
        <div id="ftthMapPinBanner" class="ftth-pin-banner" style="display:none;"></div>

        <!-- Bottom-left Layer Filter Pills & Fiber Legend -->
        <div class="ftth-map-layers">
          <div class="ftth-layer-row">
            <button type="button" class="ftth-layer-pill ${_st.layers.pop ? 'on' : ''}" data-layer="pop" onclick="Views.ftthMapToggleLayer('pop')"><span class="ftth-dot" style="background:#8b5cf6"></span>POP</button>
            <button type="button" class="ftth-layer-pill ${_st.layers.olt ? 'on' : ''}" data-layer="olt" onclick="Views.ftthMapToggleLayer('olt')"><span class="ftth-dot" style="background:#3b82f6"></span>OLT</button>
            <button type="button" class="ftth-layer-pill ${_st.layers.odp ? 'on' : ''}" data-layer="odp" onclick="Views.ftthMapToggleLayer('odp')"><span class="ftth-dot" style="background:#06b6d4"></span>ODP</button>
            <button type="button" class="ftth-layer-pill ${_st.layers.customer ? 'on' : ''}" data-layer="customer" onclick="Views.ftthMapToggleLayer('customer')"><span class="ftth-dot" style="background:#10b981"></span>Pelanggan</button>
            <button type="button" class="ftth-layer-pill ${_st.layers.links ? 'on' : ''}" data-layer="links" onclick="Views.ftthMapToggleLayer('links')">Garis Kabel</button>
            <button type="button" class="ftth-layer-pill ${_st.layers.labels ? 'on' : ''}" data-layer="labels" onclick="Views.ftthMapToggleLayer('labels')">Label</button>
          </div>
          <div class="ftth-legend-strip">
            <span><i class="lg-line" style="background:#a78bfa"></i>Backbone POP→OLT</span>
            <span><i class="lg-line" style="background:#38bdf8"></i>Distribusi OLT→ODP</span>
            <span><i class="lg-line" style="background:#10b981"></i>Dropcore Online</span>
            <span><i class="lg-line lg-dash" style="background:#f43f5e"></i>LOS / Offline</span>
          </div>
        </div>

        <!-- Bottom-right Zoom Controls -->
        <div class="ftth-map-zoom">
          <div id="ftthMapCoordReadout" class="ftth-coord-readout">Klik & geser peta · Scroll untuk zoom</div>
          <div class="ftth-zoom-btns">
            <button type="button" onclick="Views.ftthMapZoom(0.9)" title="Perbesar">+</button>
            <button type="button" onclick="Views.ftthMapZoom(-0.9)" title="Perkecil">−</button>
            <button type="button" onclick="Views.ftthMapFitAll()" title="Tampilkan Semua Titik">Fit</button>
          </div>
        </div>

        <!-- Floating Slide-Over Inspector (Visible only when a node is selected) -->
        <div id="ftthMapInspector" class="ftth-inspector" style="display:none;"></div>
      </div>
    </div>
  `;

  bindCanvasEvents();
  startAnimationLoop();
  await loadFtthMapData(!_st.autoFittedOnce);
}

export function ftthMapSetStyle(style) {
  _st.style = ['dark', 'light', 'osm'].includes(style) ? style : 'dark';
  document.querySelectorAll('[data-map-style]').forEach(btn => {
    btn.classList.toggle('active', btn.getAttribute('data-map-style') === _st.style);
  });
  drawCanvas();
}

export function ftthMapToggleLayer(layer) {
  if (!(layer in _st.layers)) return;
  _st.layers[layer] = !_st.layers[layer];
  document.querySelectorAll(`[data-layer="${layer}"]`).forEach(btn => {
    btn.classList.toggle('on', _st.layers[layer]);
  });
  drawCanvas();
}

export function ftthMapToggleCableMode() {
  _st.curved = !_st.curved;
  const btn = document.getElementById('ftthCableModeBtn');
  if (btn) btn.textContent = _st.curved ? 'Kabel Lengkung' : 'Kabel Lurus';
  drawCanvas();
}

export function ftthMapZoom(delta) {
  _st.zoom = Math.max(4, Math.min(19, _st.zoom + Number(delta || 0)));
  drawCanvas();
}

export function ftthMapFitAll() {
  fitAllNodes();
  drawCanvas();
}

export function ftthMapSearch(val) {
  _st.search = String(val || '');
  const q = _st.search.trim().toLowerCase();
  if (q.length >= 2) {
    // Auto-select & center first matching mapped node when exact or clear hit
    const match = getAllMappedNodes().find(n => matchesSearchAndArea(n));
    if (match) {
      _st.viewLat = Number(match.latitude);
      _st.viewLng = Number(match.longitude);
      if (_st.zoom < 15.2) _st.zoom = 15.2;
      _st.selectedKey = nodeKey(match.node_type, match.id);
      computeConnectedGraph(_st.selectedKey);
      renderInspector();
    }
  }
  drawCanvas();
}

export function ftthMapFilterArea(area) {
  _st.area = String(area || '');
  drawCanvas();
}

export function ftthMapCloseInspector() {
  _st.selectedKey = null;
  computeConnectedGraph(_st.hoveredKey);
  renderInspector();
}

export function ftthMapFocusNode(nodeType, id) {
  const key = nodeKey(nodeType, id);
  const n = _st.nodesIndex.get(key);
  if (!n) return;
  _st.selectedKey = key;
  computeConnectedGraph(key);
  if (isValidCoord(n.latitude, n.longitude)) {
    _st.viewLat = Number(n.latitude);
    _st.viewLng = Number(n.longitude);
    if (_st.zoom < 15) _st.zoom = 15.4;
  } else {
    toast(`${n.name || n.code} belum memiliki koordinat GPS — Anda bisa pasang di peta sekarang.`, 'info');
  }
  renderInspector();
  drawCanvas();
}

export function ftthMapStartReposition(nodeType, id) {
  const n = _st.nodesIndex.get(nodeKey(nodeType, id));
  if (!n) return;
  _st.repositionNode = { node_type: nodeType, id: Number(id), label: n.name || n.code || `#${id}` };
  updateRepositionBanner();
  const c = document.getElementById('ftthMapCanvas');
  if (c) c.style.cursor = 'crosshair';
  toast(`Klik pada peta untuk memindahkan lokasi ${n.name || n.code}`, 'info');
}

export function ftthMapCancelReposition() {
  _st.repositionNode = null;
  updateRepositionBanner();
  const c = document.getElementById('ftthMapCanvas');
  if (c) c.style.cursor = 'grab';
}

export function ftthMapOpenCoordModal(nodeType, id) {
  const n = _st.nodesIndex.get(nodeKey(nodeType, id));
  if (!n) return;
  const curVal = isValidCoord(n.latitude, n.longitude)
    ? `${Number(n.latitude).toFixed(6)}, ${Number(n.longitude).toFixed(6)}`
    : '';
  openModal(`Input Koordinat GPS — ${esc(n.name || n.code)}`, `
    <form id="ftthCoordForm">
      <div class="form-group">
        <label class="label">Koordinat Latitude, Longitude (Google Maps)</label>
        <input type="text" class="input mono" id="ftthCoordInput" value="${esc(curVal)}" placeholder="-6.261500, 106.819500" required />
        <div class="text-xs muted" style="margin-top:4px;">Tempel pasangan koordinat dari Google Maps, atau gunakan tombol <strong>Pindah Tikor</strong> untuk klik langsung di peta.</div>
      </div>
      <div class="modal-actions">
        <button type="button" class="btn btn-secondary" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Koordinat</button>
      </div>
    </form>
  `, 460);
  document.getElementById('ftthCoordForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const raw = String(document.getElementById('ftthCoordInput')?.value || '').trim();
    const parts = raw.split(/[,\s;]+/).map(s => Number(s.trim())).filter(v => Number.isFinite(v));
    if (parts.length < 2 || !isValidCoord(parts[0], parts[1])) {
      toast('Format koordinat tidak valid. Contoh: -6.261500, 106.819500', 'error');
      return;
    }
    closeModal();
    await saveNodeCoord(nodeType, id, parts[0], parts[1]);
  });
}

export function ftthMapOpenLinkModal(targetType, targetId) {
  const n = _st.nodesIndex.get(nodeKey(targetType, targetId));
  if (!n || !_st.data) return;

  if (targetType === 'odp') {
    const olts = _st.data.olts || [];
    openModal(`Ubah Koneksi Kabel ODP — ${esc(n.code || n.name)}`, `
      <form id="ftthLinkForm">
        <div class="form-group">
          <label class="label">OLT Sumber (Distribusi)</label>
          <select class="input" name="olt_id">
            <option value="">— Tanpa OLT (Hanya POP) —</option>
            ${olts.map(o => `<option value="${o.id}" ${Number(n.olt_id) === Number(o.id) ? 'selected' : ''}>${esc(o.code || '')} · ${esc(o.name)} (${esc(String(o.pon_tech || '').toUpperCase())})</option>`).join('')}
          </select>
        </div>
        <div class="form-group">
          <label class="label">Port PON OLT</label>
          <input type="number" class="input" name="olt_pon_port" min="1" max="32" value="${Number(n.olt_pon_port || 1)}" />
        </div>
        <div class="modal-actions">
          <button type="button" class="btn btn-secondary" onclick="App.closeModal()">Batal</button>
          <button type="submit" class="btn btn-primary">Simpan Jalur Kabel</button>
        </div>
      </form>
    `, 480);
    document.getElementById('ftthLinkForm')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      try {
        const fd = new FormData(e.target);
        await api('ftth_map_link_save', {
          method: 'POST',
          body: {
            target_type: 'odp',
            target_id: Number(targetId),
            olt_id: fd.get('olt_id') ? Number(fd.get('olt_id')) : null,
            olt_pon_port: Number(fd.get('olt_pon_port') || 1),
          },
        });
        closeModal();
        toast('Jalur OLT → ODP berhasil diperbarui', 'success');
        await loadFtthMapData(false);
      } catch (err) {
        toast(err.message, 'error');
      }
    });
    return;
  }

  if (targetType === 'customer') {
    const odps = _st.data.odps || [];
    openModal(`Ubah Koneksi Dropcore — ${esc(n.name)}`, `
      <form id="ftthLinkForm">
        <div class="form-group">
          <label class="label">ODP Sumber (Dropcore)</label>
          <select class="input" name="odp_id">
            <option value="">— Lepas Koneksi ODP —</option>
            ${odps.map(o => `<option value="${o.id}" ${Number(n.odp_id) === Number(o.id) ? 'selected' : ''}>${esc(o.code)} · ${esc(o.name)} (${o.used_ports}/${o.total_ports} port)</option>`).join('')}
          </select>
        </div>
        <div class="form-group">
          <label class="label">Nomor Port ODP</label>
          <input type="number" class="input" name="odp_port" min="1" max="64" value="${Number(n.odp_port || 1)}" />
        </div>
        <div class="modal-actions">
          <button type="button" class="btn btn-secondary" onclick="App.closeModal()">Batal</button>
          <button type="submit" class="btn btn-primary">Simpan Dropcore</button>
        </div>
      </form>
    `, 480);
    document.getElementById('ftthLinkForm')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      try {
        const fd = new FormData(e.target);
        await api('ftth_map_link_save', {
          method: 'POST',
          body: {
            target_type: 'customer',
            target_id: Number(targetId),
            odp_id: fd.get('odp_id') ? Number(fd.get('odp_id')) : null,
            odp_port: Number(fd.get('odp_port') || 1),
          },
        });
        closeModal();
        toast('Jalur Dropcore ODP → Pelanggan diperbarui', 'success');
        await loadFtthMapData(false);
      } catch (err) {
        toast(err.message, 'error');
      }
    });
  }
}

export function ftthMapOpenUnmappedModal() {
  const missing = [];
  for (const n of _st.nodesIndex.values()) {
    if (!isValidCoord(n.latitude, n.longitude)) missing.push(n);
  }
  if (!missing.length) {
    toast('Semua POP, OLT, ODP, dan Pelanggan sudah memiliki koordinat GPS!', 'success');
    return;
  }
  openModal(`Pasang Tikor di Peta (${missing.length} Belum Ada GPS)`, `
    <p class="text-sm muted" style="margin-bottom:10px;">Pilih node atau pelanggan di bawah ini, lalu klik titik lokasinya pada peta FTTH.</p>
    <div style="max-height:360px;overflow:auto;display:flex;flex-direction:column;gap:6px;">
      ${missing.slice(0, 60).map(m => {
        const badgeCol = NODE_COLORS[m.node_type]?.fill || '#64748b';
        return `
          <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;padding:8px 10px;border:1px solid var(--border);border-radius:10px;">
            <div style="min-width:0;">
              <span style="display:inline-block;padding:1px 6px;border-radius:6px;font-size:10px;font-weight:700;color:#fff;background:${badgeCol};margin-right:6px;">${esc(String(m.node_type).toUpperCase())}</span>
              <strong>${esc(m.name || m.code)}</strong>
              <div class="text-xs muted">${esc(m.code || m.customer_code || '')} ${m.area ? `· ${esc(m.area)}` : ''}</div>
            </div>
            <button type="button" class="btn btn-sm btn-primary" onclick="Views.ftthMapPickUnmappedNode('${escJs(m.node_type)}', ${Number(m.id)})">Pasang di Peta</button>
          </div>`;
      }).join('')}
      ${missing.length > 60 ? `<div class="text-xs muted">Menampilkan 60 teratas dari ${missing.length} node.</div>` : ''}
    </div>
  `, 560);
}

export function ftthMapPickUnmappedNode(nodeType, id) {
  closeModal();
  ftthMapStartReposition(nodeType, id);
}

export function ftthMapJumpTo(route) {
  navigate(route);
}

export async function ftthMapRefresh() {
  await loadFtthMapData(false);
  toast('Data topologi FTTH disinkronkan', 'success');
}

export function stopFtthMapLoop() {
  if (_mapRaf) {
    cancelAnimationFrame(_mapRaf);
    _mapRaf = null;
  }
}

export const exportsMap = {
  ftth_maps,
  ftthMapSetStyle,
  ftthMapToggleLayer,
  ftthMapToggleCableMode,
  ftthMapZoom,
  ftthMapFitAll,
  ftthMapSearch,
  ftthMapFilterArea,
  ftthMapCloseInspector,
  ftthMapFocusNode,
  ftthMapStartReposition,
  ftthMapCancelReposition,
  ftthMapOpenCoordModal,
  ftthMapOpenLinkModal,
  ftthMapOpenUnmappedModal,
  ftthMapPickUnmappedNode,
  ftthMapJumpTo,
  ftthMapRefresh,
  stopFtthMapLoop,
};

export default exportsMap;
