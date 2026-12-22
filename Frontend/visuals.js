// Rendu interactif des graphiques, courbes mathématiques et images générées pour Sekou
(() => {
  const DEFAULT_COLORS = ["#3b82f6", "#f4b63f", "#10b981", "#ec4899", "#8b5cf6", "#f97316"];

  function formatNumber(n, decimals = 2) {
    if (!Number.isFinite(n)) return "";
    if (Math.abs(n) < 1e-9) return "0";
    const fixed = Number(n.toFixed(decimals));
    return String(fixed);
  }

  function downloadDataUrl(url, filename) {
    const a = document.createElement("a");
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    a.remove();
  }

  function isDarkMode() {
    return !window.matchMedia || !window.matchMedia("(prefers-color-scheme: light)").matches;
  }

  function themePalette() {
    const dark = isDarkMode();
    return {
      bg: dark ? "#12141c" : "#ffffff",
      panelBg: dark ? "#161822" : "#f8fafc",
      grid: dark ? "rgba(255,255,255,0.08)" : "rgba(15,23,42,0.08)",
      gridMinor: dark ? "rgba(255,255,255,0.035)" : "rgba(15,23,42,0.04)",
      axis: dark ? "rgba(255,255,255,0.35)" : "rgba(15,23,42,0.35)",
      text: dark ? "#ececf1" : "#14161c",
      muted: dark ? "#9a9fad" : "#5a6171",
    };
  }

  // ===== 1. Parseur mathématique sécurisé (sans eval) =====
  function compileMathExpr(rawExpr) {
    let s = String(rawExpr || "").trim();
    s = s.replace(/^(y|f\s*\(\s*x\s*\))\s*=\s*/i, "");
    s = s.replace(/×/g, "*").replace(/÷/g, "/").replace(/−/g, "-").replace(/π/g, "pi");
    if (!s) return null;

    // Tokenisation
    const tokens = [];
    let i = 0;
    while (i < s.length) {
      const ch = s[i];
      if (/\s/.test(ch)) { i++; continue; }
      if (/[0-9.]/.test(ch)) {
        let num = "";
        while (i < s.length && /[0-9.eE]/.test(s[i])) {
          if ((s[i] === "e" || s[i] === "E") && (s[i + 1] === "+" || s[i + 1] === "-")) {
            num += s[i] + s[i + 1];
            i += 2;
          } else {
            num += s[i++];
          }
        }
        const val = Number(num);
        if (!Number.isFinite(val)) return null;
        tokens.push({ type: "num", val });
        continue;
      }
      if (/[a-zA-Z_]/.test(ch)) {
        let id = "";
        while (i < s.length && /[a-zA-Z0-9_]/.test(s[i])) id += s[i++];
        id = id.toLowerCase();
        tokens.push({ type: "id", val: id });
        continue;
      }
      if ("+-*/^(),".includes(ch)) {
        tokens.push({ type: "op", val: ch });
        i++;
        continue;
      }
      return null; // caractère non supporté
    }

    // Multiplication implicite : 2x, 2sin(x), (x+1)(x-1), x(x+1), pi x
    const expanded = [];
    const funcs = new Set(["sin", "cos", "tan", "asin", "acos", "atan", "sinh", "cosh", "tanh", "sqrt", "abs", "ln", "log", "exp", "floor", "ceil", "round"]);
    for (let k = 0; k < tokens.length; k++) {
      const cur = tokens[k];
      const prev = expanded[expanded.length - 1];
      if (prev) {
        const prevEndsValue = prev.type === "num"
          || (prev.type === "id" && !funcs.has(prev.val))
          || (prev.type === "op" && prev.val === ")");
        const curStartsValue = cur.type === "num"
          || cur.type === "id"
          || (cur.type === "op" && cur.val === "(");
        if (prevEndsValue && curStartsValue) {
          expanded.push({ type: "op", val: "*" });
        }
      }
      expanded.push(cur);
    }

    // Analyseur récursif descendant -> retourne une fonction (x) => number
    let pos = 0;
    const peek = () => expanded[pos];
    const next = () => expanded[pos++];

    function parseExpr() {
      let left = parseTerm();
      while (peek() && peek().type === "op" && (peek().val === "+" || peek().val === "-")) {
        const op = next().val;
        const right = parseTerm();
        const l = left, r = right;
        left = op === "+" ? (x) => l(x) + r(x) : (x) => l(x) - r(x);
      }
      return left;
    }

    function parseTerm() {
      let left = parseUnary();
      while (peek() && peek().type === "op" && (peek().val === "*" || peek().val === "/")) {
        const op = next().val;
        const right = parseUnary();
        const l = left, r = right;
        left = op === "*" ? (x) => l(x) * r(x) : (x) => l(x) / r(x);
      }
      return left;
    }

    function parseUnary() {
      if (peek() && peek().type === "op" && (peek().val === "-" || peek().val === "+")) {
        const op = next().val;
        const inner = parseUnary();
        return op === "-" ? (x) => -inner(x) : inner;
      }
      return parsePower();
    }

    function parsePower() {
      let base = parsePrimary();
      if (peek() && peek().type === "op" && peek().val === "^") {
        next();
        const exp = parseUnary();
        const b = base;
        return (x) => Math.pow(b(x), exp(x));
      }
      return base;
    }

    function parsePrimary() {
      const tk = peek();
      if (!tk) throw new Error("Unexpected end");
      if (tk.type === "num") {
        next();
        const v = tk.val;
        return () => v;
      }
      if (tk.type === "op" && tk.val === "(") {
        next();
        const inner = parseExpr();
        if (!peek() || peek().val !== ")") throw new Error("Missing )");
        next();
        return inner;
      }
      if (tk.type === "id") {
        next();
        const name = tk.val;
        if (name === "x") return (x) => x;
        if (name === "pi") return () => Math.PI;
        if (name === "e") return () => Math.E;
        if (funcs.has(name) && peek() && peek().type === "op" && peek().val === "(") {
          next();
          const arg = parseExpr();
          if (!peek() || peek().val !== ")") throw new Error("Missing )");
          next();
          const fnMap = {
            sin: Math.sin, cos: Math.cos, tan: Math.tan,
            asin: Math.asin, acos: Math.acos, atan: Math.atan,
            sinh: Math.sinh, cosh: Math.cosh, tanh: Math.tanh,
            sqrt: Math.sqrt, abs: Math.abs, ln: Math.log, log: Math.log10,
            exp: Math.exp, floor: Math.floor, ceil: Math.ceil, round: Math.round,
          };
          const f = fnMap[name];
          return (x) => f(arg(x));
        }
        throw new Error("Unknown id: " + name);
      }
      throw new Error("Unexpected token");
    }

    try {
      const fn = parseExpr();
      if (pos !== expanded.length) return null;
      return fn;
    } catch {
      return null;
    }
  }

  // ===== 2. Graphiques statistiques interactifs (Barres, Lignes, Aires, Camembert) =====
  function createChartCard(spec) {
    const type = ["bar", "line", "area", "pie"].includes(spec.type) ? spec.type : "bar";
    const labels = Array.isArray(spec.labels) ? spec.labels.map(String) : [];
    const series = Array.isArray(spec.series) && spec.series.length
      ? spec.series.map((s, idx) => ({
          name: String(s.name || `Série ${idx + 1}`),
          color: s.color || DEFAULT_COLORS[idx % DEFAULT_COLORS.length],
          values: Array.isArray(s.values) ? s.values.map(Number) : [],
        }))
      : [{ name: "Valeur", color: DEFAULT_COLORS[0], values: [] }];
    const unit = String(spec.unit || "");

    const card = document.createElement("div");
    card.className = "viz-card";

    // Header
    const head = document.createElement("div");
    head.className = "viz-head";
    const titles = document.createElement("div");
    const hTitle = document.createElement("div");
    hTitle.className = "viz-title";
    hTitle.textContent = spec.title || "Graphique";
    titles.appendChild(hTitle);
    if (spec.subtitle) {
      const hSub = document.createElement("div");
      hSub.className = "viz-subtitle";
      hSub.textContent = spec.subtitle;
      titles.appendChild(hSub);
    }
    head.appendChild(titles);

    const actions = document.createElement("div");
    actions.className = "viz-head-actions";
    const dlBtn = document.createElement("button");
    dlBtn.type = "button";
    dlBtn.className = "msg-act-btn";
    dlBtn.title = "Télécharger le graphique (PNG)";
    dlBtn.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>';
    actions.appendChild(dlBtn);
    head.appendChild(actions);
    card.appendChild(head);

    // Canvas container
    const body = document.createElement("div");
    body.className = "viz-canvas-wrap";
    const canvas = document.createElement("canvas");
    canvas.className = "viz-canvas";
    const tooltip = document.createElement("div");
    tooltip.className = "viz-tooltip";
    tooltip.hidden = true;
    body.appendChild(canvas);
    body.appendChild(tooltip);
    card.appendChild(body);

    // Legend if multi-series or pie
    if (series.length > 1 || type === "pie") {
      const legend = document.createElement("div");
      legend.className = "viz-legend";
      if (type === "pie") {
        labels.forEach((lbl, idx) => {
          const item = document.createElement("span");
          item.className = "viz-legend-item";
          const dot = document.createElement("span");
          dot.className = "viz-dot";
          dot.style.background = DEFAULT_COLORS[idx % DEFAULT_COLORS.length];
          item.appendChild(dot);
          item.appendChild(document.createTextNode(lbl));
          legend.appendChild(item);
        });
      } else {
        series.forEach((s) => {
          const item = document.createElement("span");
          item.className = "viz-legend-item";
          const dot = document.createElement("span");
          dot.className = "viz-dot";
          dot.style.background = s.color;
          item.appendChild(dot);
          item.appendChild(document.createTextNode(s.name));
          legend.appendChild(item);
        });
      }
      card.appendChild(legend);
    }

    let hoverIdx = -1;
    let hitZones = [];

    function draw() {
      const rect = body.getBoundingClientRect();
      const width = Math.max(280, Math.round(rect.width || 620));
      const height = 280;
      const dpr = window.devicePixelRatio || 1;
      canvas.width = width * dpr;
      canvas.height = height * dpr;
      canvas.style.width = width + "px";
      canvas.style.height = height + "px";

      const ctx = canvas.getContext("2d");
      ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
      const pal = themePalette();
      ctx.clearRect(0, 0, width, height);
      hitZones = [];

      if (!labels.length || !series[0].values.length) {
        ctx.fillStyle = pal.muted;
        ctx.font = "14px system-ui, sans-serif";
        ctx.fillText("Aucune donnée à afficher.", 20, 40);
        return;
      }

      if (type === "pie") {
        const vals = series[0].values.map((v) => Math.max(0, Number(v) || 0));
        const total = vals.reduce((a, b) => a + b, 0) || 1;
        const cx = width / 2;
        const cy = height / 2;
        const r = Math.min(width, height) * 0.36;
        let angle = -Math.PI / 2;
        vals.forEach((v, idx) => {
          const slice = (v / total) * Math.PI * 2;
          const isHover = hoverIdx === idx;
          const rr = isHover ? r + 6 : r;
          ctx.beginPath();
          ctx.moveTo(cx, cy);
          ctx.arc(cx, cy, rr, angle, angle + slice);
          ctx.closePath();
          ctx.fillStyle = DEFAULT_COLORS[idx % DEFAULT_COLORS.length];
          ctx.fill();
          ctx.strokeStyle = pal.bg;
          ctx.lineWidth = 2;
          ctx.stroke();
          hitZones.push({ idx, cx, cy, start: angle, end: angle + slice, r: r + 8, isPie: true });
          angle += slice;
        });
        return;
      }

      const padL = 56;
      const padR = 18;
      const padT = 18;
      const padB = 34;
      const plotW = width - padL - padR;
      const plotH = height - padT - padB;

      let allVals = [];
      series.forEach((s) => allVals.push(...s.values.filter(Number.isFinite)));
      let minV = Math.min(0, ...allVals);
      let maxV = Math.max(...allVals, 1);
      if (unit === "/20" && maxV <= 20 && minV >= 0) {
        minV = 0; maxV = 20;
      } else {
        maxV = maxV * 1.12;
      }
      const range = maxV - minV || 1;

      const ticks = 4;
      ctx.font = "12px system-ui, sans-serif";
      ctx.textAlign = "right";
      ctx.textBaseline = "middle";
      for (let t = 0; t <= ticks; t++) {
        const val = minV + (range * t) / ticks;
        const y = padT + plotH - (t / ticks) * plotH;
        ctx.strokeStyle = pal.grid;
        ctx.lineWidth = 1;
        ctx.beginPath();
        ctx.moveTo(padL, y);
        ctx.lineTo(width - padR, y);
        ctx.stroke();
        ctx.fillStyle = pal.muted;
        ctx.fillText(formatNumber(val, 1) + unit, padL - 8, y);
      }

      const n = labels.length;
      const slotW = plotW / n;

      // X labels
      ctx.textAlign = "center";
      ctx.textBaseline = "top";
      labels.forEach((lbl, idx) => {
        const step = n > 10 ? Math.ceil(n / 8) : 1;
        if (idx % step !== 0 && idx !== n - 1) return;
        const x = padL + slotW * idx + slotW / 2;
        ctx.fillStyle = hoverIdx === idx ? pal.text : pal.muted;
        ctx.fillText(lbl.slice(0, 12), x, padT + plotH + 10);
      });

      const valToY = (v) => padT + plotH - ((v - minV) / range) * plotH;
      const baseY = valToY(0);

      if (type === "bar") {
        const sCount = series.length;
        const groupW = slotW * 0.72;
        const barW = Math.max(6, (groupW - (sCount - 1) * 4) / sCount);
        labels.forEach((_, idx) => {
          const groupX = padL + idx * slotW + (slotW - groupW) / 2;
          hitZones.push({ idx, x: padL + idx * slotW, w: slotW });
          series.forEach((s, sIdx) => {
            const v = s.values[idx];
            if (!Number.isFinite(v)) return;
            const x = groupX + sIdx * (barW + 4);
            const y = valToY(v);
            const topY = Math.min(y, baseY);
            const barH = Math.max(2, Math.abs(baseY - y));
            const rad = Math.min(7, barW / 2, barH);
            ctx.fillStyle = s.color;
            ctx.globalAlpha = hoverIdx === -1 || hoverIdx === idx ? 1 : 0.6;
            ctx.beginPath();
            ctx.moveTo(x, topY + barH);
            ctx.lineTo(x, topY + rad);
            ctx.quadraticCurveTo(x, topY, x + rad, topY);
            ctx.lineTo(x + barW - rad, topY);
            ctx.quadraticCurveTo(x + barW, topY, x + barW, topY + rad);
            ctx.lineTo(x + barW, topY + barH);
            ctx.closePath();
            ctx.fill();
            ctx.globalAlpha = 1;
          });
        });
      } else {
        // line or area
        labels.forEach((_, idx) => {
          hitZones.push({ idx, x: padL + idx * slotW, w: slotW });
        });
        series.forEach((s) => {
          const pts = labels.map((_, idx) => ({
            x: padL + idx * slotW + slotW / 2,
            y: valToY(Number.isFinite(s.values[idx]) ? s.values[idx] : 0),
          }));
          if (type === "area" && pts.length > 1) {
            const grad = ctx.createLinearGradient(0, padT, 0, padT + plotH);
            grad.addColorStop(0, s.color + "55");
            grad.addColorStop(1, s.color + "05");
            ctx.beginPath();
            ctx.moveTo(pts[0].x, baseY);
            pts.forEach((p) => ctx.lineTo(p.x, p.y));
            ctx.lineTo(pts[pts.length - 1].x, baseY);
            ctx.closePath();
            ctx.fillStyle = grad;
            ctx.fill();
          }
          ctx.beginPath();
          pts.forEach((p, idx) => (idx === 0 ? ctx.moveTo(p.x, p.y) : ctx.lineTo(p.x, p.y)));
          ctx.strokeStyle = s.color;
          ctx.lineWidth = 2.6;
          ctx.lineJoin = "round";
          ctx.stroke();

          pts.forEach((p, idx) => {
            ctx.beginPath();
            ctx.arc(p.x, p.y, hoverIdx === idx ? 5.5 : 3.5, 0, Math.PI * 2);
            ctx.fillStyle = pal.bg;
            ctx.fill();
            ctx.strokeStyle = s.color;
            ctx.lineWidth = 2.2;
            ctx.stroke();
          });
        });
      }
    }

    function inspectChartAt(clientX, clientY) {
      const rect = canvas.getBoundingClientRect();
      const mx = clientX - rect.left;
      const my = clientY - rect.top;
      let found = -1;
      for (const hz of hitZones) {
        if (hz.isPie) {
          const dx = mx - hz.cx, dy = my - hz.cy;
          if (Math.hypot(dx, dy) <= hz.r) {
            let ang = Math.atan2(dy, dx);
            if (ang < -Math.PI / 2) ang += Math.PI * 2;
            if (ang >= hz.start && ang <= hz.end) { found = hz.idx; break; }
          }
        } else if (mx >= hz.x && mx <= hz.x + hz.w) {
          found = hz.idx;
          break;
        }
      }
      if (found !== hoverIdx) {
        hoverIdx = found;
        draw();
      }
      if (found >= 0) {
        tooltip.hidden = false;
        tooltip.innerHTML = "";
        const lbl = document.createElement("div");
        lbl.className = "viz-tt-title";
        lbl.textContent = labels[found];
        tooltip.appendChild(lbl);
        series.forEach((s) => {
          const row = document.createElement("div");
          row.className = "viz-tt-row";
          const dot = document.createElement("span");
          dot.className = "viz-dot";
          dot.style.background = type === "pie" ? DEFAULT_COLORS[found % DEFAULT_COLORS.length] : s.color;
          const val = s.values[found];
          row.appendChild(dot);
          row.appendChild(document.createTextNode(`${s.name} : ${formatNumber(val, 2)}${unit}`));
          tooltip.appendChild(row);
        });
        const maxLeft = Math.max(8, rect.width - 165);
        tooltip.style.left = Math.min(maxLeft, Math.max(8, mx + 10)) + "px";
        tooltip.style.top = Math.max(8, my - 24) + "px";
      } else {
        tooltip.hidden = true;
      }
    }

    canvas.addEventListener("mousemove", (e) => inspectChartAt(e.clientX, e.clientY));
    canvas.addEventListener("touchstart", (e) => {
      const t = e.touches && e.touches[0];
      if (t) inspectChartAt(t.clientX, t.clientY);
    }, { passive: true });
    canvas.addEventListener("touchmove", (e) => {
      const t = e.touches && e.touches[0];
      if (t) inspectChartAt(t.clientX, t.clientY);
    }, { passive: true });

    canvas.addEventListener("mouseleave", () => {
      hoverIdx = -1;
      tooltip.hidden = true;
      draw();
    });

    dlBtn.addEventListener("click", () => {
      downloadDataUrl(canvas.toDataURL("image/png"), "graphique_sekou.png");
    });

    if (typeof ResizeObserver !== "undefined") {
      new ResizeObserver(draw).observe(body);
    }
    requestAnimationFrame(draw);
    return card;
  }

  // ===== 3. Traceur mathématique interactif (Courbes & Équations) =====
  function createMathGraphCard(spec) {
    const trig = Boolean(spec.trig);
    let xMin = Number.isFinite(Number(spec.xMin)) ? Number(spec.xMin) : (trig ? -2 * Math.PI : -10);
    let xMax = Number.isFinite(Number(spec.xMax)) ? Number(spec.xMax) : (trig ? 2 * Math.PI : 10);
    let yMin = Number.isFinite(Number(spec.yMin)) ? Number(spec.yMin) : -4;
    let yMax = Number.isFinite(Number(spec.yMax)) ? Number(spec.yMax) : 4;
    const initView = { xMin, xMax, yMin, yMax };

    const items = (Array.isArray(spec.functions) ? spec.functions : []).map((f, idx) => ({
      expr: String(f.expr || "sin(x)"),
      label: String(f.label || ("y = " + (f.expr || "sin(x)"))),
      color: f.color || DEFAULT_COLORS[idx % DEFAULT_COLORS.length],
      visible: true,
      fn: compileMathExpr(f.expr || "sin(x)"),
    })).filter((item) => item.fn !== null);

    if (!items.length) {
      items.push({ expr: "sin(x)", label: "y = sin(x)", color: DEFAULT_COLORS[0], visible: true, fn: Math.sin });
    }

    const card = document.createElement("div");
    card.className = "math-card";

    // Colonne gauche : formules + Ajouter
    const sidebar = document.createElement("div");
    sidebar.className = "math-sidebar";

    const eqList = document.createElement("div");
    eqList.className = "math-eq-list";
    sidebar.appendChild(eqList);

    const addForm = document.createElement("form");
    addForm.className = "math-add-form";
    const addInput = document.createElement("input");
    addInput.type = "text";
    addInput.className = "math-add-input";
    addInput.placeholder = "Ex : cos(x), x^2 - 1…";
    addInput.hidden = true;
    const addBtn = document.createElement("button");
    addBtn.type = "button";
    addBtn.className = "math-add-btn";
    addBtn.textContent = "+ Ajouter une courbe";
    addForm.appendChild(addInput);
    addForm.appendChild(addBtn);
    sidebar.appendChild(addForm);

    // Colonne droite : Canvas + contrôles zoom/reset/download
    const plotArea = document.createElement("div");
    plotArea.className = "math-plot-area";
    const canvas = document.createElement("canvas");
    canvas.className = "math-canvas";
    const coordPill = document.createElement("div");
    coordPill.className = "math-coord-pill";
    coordPill.hidden = true;

    const topTools = document.createElement("div");
    topTools.className = "math-top-tools";
    const dlBtn = document.createElement("button");
    dlBtn.type = "button";
    dlBtn.className = "math-tool-btn";
    dlBtn.title = "Télécharger la courbe (PNG)";
    dlBtn.innerHTML = '<svg viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>';
    topTools.appendChild(dlBtn);

    const zoomTools = document.createElement("div");
    zoomTools.className = "math-zoom-tools";
    const btnZIn = document.createElement("button");
    btnZIn.type = "button"; btnZIn.className = "math-tool-btn"; btnZIn.title = "Zoomer"; btnZIn.textContent = "+";
    const btnZOut = document.createElement("button");
    btnZOut.type = "button"; btnZOut.className = "math-tool-btn"; btnZOut.title = "Dézoomer"; btnZOut.textContent = "−";
    const btnReset = document.createElement("button");
    btnReset.type = "button"; btnReset.className = "math-tool-btn"; btnReset.title = "Recentrer"; btnReset.textContent = "⌖";
    zoomTools.append(btnZIn, btnZOut, btnReset);

    plotArea.append(canvas, coordPill, topTools, zoomTools);
    card.append(sidebar, plotArea);

    let pointer = null;
    let dragging = null;

    function renderEqList() {
      eqList.textContent = "";
      items.forEach((it, idx) => {
        const row = document.createElement("div");
        row.className = "math-eq-row" + (it.visible ? "" : " muted");

        const dot = document.createElement("span");
        dot.className = "viz-dot";
        dot.style.background = it.color;

        const lbl = document.createElement("span");
        lbl.className = "math-eq-label";
        lbl.textContent = it.label;

        const eye = document.createElement("button");
        eye.type = "button";
        eye.className = "msg-act-btn";
        eye.title = it.visible ? "Masquer" : "Afficher";
        eye.innerHTML = it.visible
          ? '<svg viewBox="0 0 24 24"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>'
          : '<svg viewBox="0 0 24 24"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>';
        eye.addEventListener("click", () => {
          it.visible = !it.visible;
          renderEqList();
          draw();
        });

        const del = document.createElement("button");
        del.type = "button";
        del.className = "msg-act-btn";
        del.title = "Retirer";
        del.innerHTML = '<svg viewBox="0 0 24 24"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>';
        del.addEventListener("click", () => {
          items.splice(idx, 1);
          renderEqList();
          draw();
        });

        row.append(dot, lbl, eye, del);
        eqList.appendChild(row);
      });
    }

    addBtn.addEventListener("click", () => {
      addInput.hidden = !addInput.hidden;
      if (!addInput.hidden) addInput.focus();
    });

    addForm.addEventListener("submit", (e) => {
      e.preventDefault();
      const raw = addInput.value.trim();
      if (!raw) return;
      const fn = compileMathExpr(raw);
      if (!fn) {
        addInput.setCustomValidity("Formule non reconnue (ex: 2*sin(x) ou x^2)");
        addInput.reportValidity();
        return;
      }
      addInput.setCustomValidity("");
      const color = DEFAULT_COLORS[items.length % DEFAULT_COLORS.length];
      const label = /^(y|f\s*\()/i.test(raw) ? raw : ("y = " + raw);
      items.push({ expr: raw, label, color, visible: true, fn });
      addInput.value = "";
      addInput.hidden = true;
      renderEqList();
      draw();
    });
    addInput.addEventListener("input", () => addInput.setCustomValidity(""));

    function niceStep(span, targetTicks = 8) {
      const raw = span / targetTicks;
      const pow = Math.pow(10, Math.floor(Math.log10(raw)));
      const norm = raw / pow;
      if (norm < 1.5) return 1 * pow;
      if (norm < 3.5) return 2 * pow;
      if (norm < 7.5) return 5 * pow;
      return 10 * pow;
    }

    function draw() {
      const rect = plotArea.getBoundingClientRect();
      const width = Math.max(260, Math.round(rect.width || 420));
      const height = 290;
      const dpr = window.devicePixelRatio || 1;
      canvas.width = width * dpr;
      canvas.height = height * dpr;
      canvas.style.width = width + "px";
      canvas.style.height = height + "px";

      const ctx = canvas.getContext("2d");
      ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
      const pal = themePalette();
      ctx.fillStyle = pal.bg;
      ctx.fillRect(0, 0, width, height);

      const xSpan = xMax - xMin;
      const ySpan = yMax - yMin;
      const toPx = (x) => ((x - xMin) / xSpan) * width;
      const toPy = (y) => height - ((y - yMin) / ySpan) * height;
      const toMathX = (px) => xMin + (px / width) * xSpan;

      // Grille X
      const xStep = trig ? (Math.PI / 5) : niceStep(xSpan, 8);
      const xStart = Math.ceil(xMin / xStep) * xStep;
      ctx.font = "11px system-ui, sans-serif";
      ctx.textAlign = "center";
      ctx.textBaseline = "top";
      const yAxisPx = Math.min(height - 18, Math.max(6, toPy(0)));

      for (let gx = xStart; gx <= xMax + xStep * 0.01; gx += xStep) {
        const px = toPx(gx);
        ctx.strokeStyle = pal.grid;
        ctx.lineWidth = 1;
        ctx.beginPath(); ctx.moveTo(px, 0); ctx.lineTo(px, height); ctx.stroke();
        if (Math.abs(gx) > xStep * 0.1) {
          let label = formatNumber(gx, 2);
          if (trig) {
            const mult = Math.round((gx / Math.PI) * 5);
            if (Math.abs(gx - (mult * Math.PI) / 5) < 1e-3) {
              if (mult === 5) label = "π";
              else if (mult === -5) label = "-π";
              else if (mult % 5 === 0) label = (mult / 5) + "π";
              else label = (mult === 1 ? "" : mult === -1 ? "-" : mult) + "π/5";
            }
          }
          ctx.fillStyle = pal.muted;
          ctx.fillText(label, px, yAxisPx + 4);
        }
      }

      // Grille Y
      const yStep = niceStep(ySpan, 6);
      const yStart = Math.ceil(yMin / yStep) * yStep;
      const xAxisPx = Math.min(width - 28, Math.max(24, toPx(0)));
      ctx.textAlign = "right";
      ctx.textBaseline = "middle";
      for (let gy = yStart; gy <= yMax + yStep * 0.01; gy += yStep) {
        const py = toPy(gy);
        ctx.strokeStyle = pal.grid;
        ctx.lineWidth = 1;
        ctx.beginPath(); ctx.moveTo(0, py); ctx.lineTo(width, py); ctx.stroke();
        if (Math.abs(gy) > yStep * 0.1) {
          ctx.fillStyle = pal.muted;
          ctx.fillText(formatNumber(gy, 2), xAxisPx - 5, py);
        }
      }

      // Axes X et Y principaux
      ctx.strokeStyle = pal.axis;
      ctx.lineWidth = 1.4;
      if (yMin <= 0 && yMax >= 0) {
        ctx.beginPath(); ctx.moveTo(0, toPy(0)); ctx.lineTo(width, toPy(0)); ctx.stroke();
      }
      if (xMin <= 0 && xMax >= 0) {
        ctx.beginPath(); ctx.moveTo(toPx(0), 0); ctx.lineTo(toPx(0), height); ctx.stroke();
      }

      // Tracé des courbes
      const samples = Math.max(300, width * 2);
      items.forEach((it) => {
        if (!it.visible) return;
        ctx.beginPath();
        let penDown = false;
        let prevPy = 0;
        const pts = [];
        for (let k = 0; k <= samples; k++) {
          const px = (k / samples) * width;
          const mx = toMathX(px);
          const my = it.fn(mx);
          if (!Number.isFinite(my) || Math.abs(my) > 1e6) {
            penDown = false;
            continue;
          }
          const py = toPy(my);
          if (penDown && Math.abs(py - prevPy) > height * 0.9) {
            penDown = false; // asymptote (ex: tan)
          }
          if (!penDown) {
            ctx.moveTo(px, py);
            penDown = true;
          } else {
            ctx.lineTo(px, py);
          }
          pts.push({ px, py, mx, my });
          prevPy = py;
        }
        ctx.strokeStyle = it.color;
        ctx.lineWidth = 2.4;
        ctx.stroke();

        // Repères racines & extrema
        for (let k = 1; k < pts.length - 1; k++) {
          const p0 = pts[k - 1], p1 = pts[k], p2 = pts[k + 1];
          const isRoot = (p0.my < 0 && p1.my >= 0) || (p0.my > 0 && p1.my <= 0);
          const isExtremum = (p1.my > p0.my && p1.my > p2.my) || (p1.my < p0.my && p1.my < p2.my);
          if ((isRoot || isExtremum) && p1.py >= 0 && p1.py <= height) {
            ctx.beginPath();
            ctx.arc(p1.px, p1.py, 4, 0, Math.PI * 2);
            ctx.fillStyle = pal.bg;
            ctx.fill();
            ctx.strokeStyle = it.color;
            ctx.lineWidth = 1.8;
            ctx.stroke();
          }
        }
      });

      // Réticule au survol
      if (pointer) {
        const mx = toMathX(pointer.x);
        let best = null;
        let bestDist = Infinity;
        items.forEach((it) => {
          if (!it.visible) return;
          const my = it.fn(mx);
          if (!Number.isFinite(my)) return;
          const py = toPy(my);
          const d = Math.abs(py - pointer.y);
          if (d < bestDist) { bestDist = d; best = { it, mx, my, py }; }
        });
        if (best && best.py >= -20 && best.py <= height + 20) {
          ctx.save();
          ctx.setLineDash([4, 4]);
          ctx.strokeStyle = pal.axis;
          ctx.lineWidth = 1;
          ctx.beginPath(); ctx.moveTo(pointer.x, 0); ctx.lineTo(pointer.x, height); ctx.stroke();
          ctx.restore();

          ctx.beginPath();
          ctx.arc(pointer.x, best.py, 4.5, 0, Math.PI * 2);
          ctx.fillStyle = best.it.color;
          ctx.fill();

          const xStr = trig ? `${formatNumber(best.mx / Math.PI, 3)}π` : formatNumber(best.mx, 3);
          const yStr = formatNumber(best.my, 4);
          coordPill.textContent = `(${xStr}, ${yStr})`;
          coordPill.style.background = best.it.color;
          coordPill.style.left = Math.min(width - 130, Math.max(8, pointer.x - 50)) + "px";
          coordPill.style.top = Math.min(height - 32, Math.max(8, best.py + 12)) + "px";
          coordPill.hidden = false;
        } else {
          coordPill.hidden = true;
        }
      } else {
        coordPill.hidden = true;
      }
    }

    function zoomBy(factor) {
      const cx = (xMin + xMax) / 2, cy = (yMin + yMax) / 2;
      const hx = ((xMax - xMin) / 2) * factor, hy = ((yMax - yMin) / 2) * factor;
      xMin = cx - hx; xMax = cx + hx; yMin = cy - hy; yMax = cy + hy;
      draw();
    }

    btnZIn.addEventListener("click", () => zoomBy(0.75));
    btnZOut.addEventListener("click", () => zoomBy(1.33));
    btnReset.addEventListener("click", () => {
      ({ xMin, xMax, yMin, yMax } = initView);
      draw();
    });
    dlBtn.addEventListener("click", () => {
      downloadDataUrl(canvas.toDataURL("image/png"), "courbe_sekou.png");
    });

    canvas.addEventListener("mousedown", (e) => {
      dragging = { x: e.clientX, y: e.clientY, xMin, xMax, yMin, yMax };
    });
    window.addEventListener("mousemove", (e) => {
      if (!dragging) return;
      const rect = canvas.getBoundingClientRect();
      const dx = ((e.clientX - dragging.x) / rect.width) * (dragging.xMax - dragging.xMin);
      const dy = ((e.clientY - dragging.y) / rect.height) * (dragging.yMax - dragging.yMin);
      xMin = dragging.xMin - dx; xMax = dragging.xMax - dx;
      yMin = dragging.yMin + dy; yMax = dragging.yMax + dy;
      draw();
    });
    window.addEventListener("mouseup", () => { dragging = null; });
    canvas.addEventListener("mousemove", (e) => {
      const rect = canvas.getBoundingClientRect();
      pointer = { x: e.clientX - rect.left, y: e.clientY - rect.top };
      draw();
    });
    canvas.addEventListener("mouseleave", () => {
      pointer = null;
      draw();
    });
    canvas.addEventListener("wheel", (e) => {
      e.preventDefault();
      zoomBy(e.deltaY > 0 ? 1.15 : 0.87);
    }, { passive: false });

    // Support tactile complet sur mobile : 1 doigt = déplacement + réticule (x, y), 2 doigts = pinch-to-zoom
    let touchPinch = null;
    canvas.addEventListener("touchstart", (e) => {
      if (!e.touches) return;
      if (e.touches.length === 1) {
        const t = e.touches[0];
        const rect = canvas.getBoundingClientRect();
        dragging = { x: t.clientX, y: t.clientY, xMin, xMax, yMin, yMax };
        pointer = { x: t.clientX - rect.left, y: t.clientY - rect.top };
        touchPinch = null;
        draw();
      } else if (e.touches.length === 2) {
        dragging = null;
        pointer = null;
        const [t1, t2] = e.touches;
        touchPinch = {
          dist: Math.hypot(t2.clientX - t1.clientX, t2.clientY - t1.clientY) || 1,
          xMin, xMax, yMin, yMax,
        };
      }
    }, { passive: false });

    canvas.addEventListener("touchmove", (e) => {
      if (!e.touches) return;
      e.preventDefault();
      if (e.touches.length === 1 && dragging) {
        const t = e.touches[0];
        const rect = canvas.getBoundingClientRect();
        const dx = ((t.clientX - dragging.x) / rect.width) * (dragging.xMax - dragging.xMin);
        const dy = ((t.clientY - dragging.y) / rect.height) * (dragging.yMax - dragging.yMin);
        xMin = dragging.xMin - dx; xMax = dragging.xMax - dx;
        yMin = dragging.yMin + dy; yMax = dragging.yMax + dy;
        pointer = { x: t.clientX - rect.left, y: t.clientY - rect.top };
        draw();
      } else if (e.touches.length === 2 && touchPinch) {
        const [t1, t2] = e.touches;
        const dist = Math.hypot(t2.clientX - t1.clientX, t2.clientY - t1.clientY) || 1;
        const factor = Math.min(4, Math.max(0.25, touchPinch.dist / dist));
        const cx = (touchPinch.xMin + touchPinch.xMax) / 2;
        const cy = (touchPinch.yMin + touchPinch.yMax) / 2;
        const hx = ((touchPinch.xMax - touchPinch.xMin) / 2) * factor;
        const hy = ((touchPinch.yMax - touchPinch.yMin) / 2) * factor;
        xMin = cx - hx; xMax = cx + hx;
        yMin = cy - hy; yMax = cy + hy;
        draw();
      }
    }, { passive: false });

    canvas.addEventListener("touchend", (e) => {
      if (!e.touches || e.touches.length === 0) {
        dragging = null;
        touchPinch = null;
      }
    }, { passive: true });

    if (typeof ResizeObserver !== "undefined") {
      new ResizeObserver(draw).observe(plotArea);
    }
    renderEqList();
    requestAnimationFrame(draw);
    return card;
  }

  // ===== 4. Diagrammes techniques Mermaid.js, PlantUML & export Draw.io =====
  let mermaidSeq = 0;

  function cleanDiagramLabel(str) {
    return String(str || "")
      .replace(/<<([^<>\n]+)>>/g, "«$1»")
      .replace(/"/g, "'")
      .replace(/\s+/g, " ")
      .trim();
  }

  function safeMermaidId(raw, fallback) {
    const cleaned = String(raw || "").replace(/[^A-Za-z0-9_]/g, "_").replace(/^_+/, "");
    if (!cleaned) return fallback;
    if (/^[0-9]/.test(cleaned)) return "n_" + cleaned;
    if (/^(?:end|subgraph|graph|flowchart|class|style|classDef|click|linkStyle)$/i.test(cleaned)) {
      return cleaned + "_node";
    }
    return cleaned;
  }

  function isFlowchartUseCaseDiagram(rawCode) {
    const s = String(rawCode || "").trim();
    if (!/^(?:flowchart|graph)\b/im.test(s)) return false;
    const hasSubgraph = /\bsubgraph\b/i.test(s);
    const hasStickOrActor = /\bstick\s*man\b|«actor»|<<actor>>|\bumlActor\b/i.test(s);
    const hasIncludeOrUc = /«(?:include|extend)»|<<(?:include|extend)>>|\(\["[^"]+"\]\)/i.test(s);
    return hasSubgraph && (hasStickOrActor || (hasIncludeOrUc && /\b(?:syst[eè]me|logiciel|gab|plateforme|application)\b/i.test(s)));
  }

  function isUseCaseDiagram(rawCode) {
    const s = String(rawCode || "").trim();
    if (/^\s*usecaseDiagram\b/im.test(s)) return true;
    const hasUsecase = /^\s*(?:usecase\s+|\([^)\n]+\)\s+as\s+[A-Za-z0-9_]+)/im.test(s);
    const hasActorOrPkg = /^\s*(?:actor\s+|package\s+|rectangle\s+|system\s+)/im.test(s);
    if (hasUsecase && hasActorOrPkg) return true;
    return isFlowchartUseCaseDiagram(s);
  }

  function parseUseCaseModel(rawCode) {
    const src = String(rawCode || "").replace(/\r\n?/g, "\n").trim();
    const actors = new Map();
    const usecases = new Map();
    const packages = [];
    const pkgStack = [];
    const edges = [];
    let autoId = 0;

    const ensureId = (alias, fallbackPrefix) => safeMermaidId(alias, `${fallbackPrefix}_${++autoId}`);
    const cleanUcText = (t) =>
      cleanDiagramLabel(t)
        .replace(/\\n/g, " ")
        .replace(/\(\s*stick\s*man\s*\)/gi, "")
        .replace(/👤|🖥️/g, "")
        .replace(/\s+/g, " ")
        .trim();

    if (isFlowchartUseCaseDiagram(src)) {
      const lines = src.split("\n");
      const insidePkgIds = new Set();
      const rawNodes = new Map();

      const registerFlowNode = (tok) => {
        const t = String(tok || "").trim();
        const pats = [
          { re: /^([A-Za-z0-9_-]+)\s*\(\["([^"]+)"\]\)$/, isOval: true },
          { re: /^([A-Za-z0-9_-]+)\s*\(\[([^\]]+)\]\)$/, isOval: true },
          { re: /^([A-Za-z0-9_-]+)\s*\["([^"]+)"\]$/, isOval: false },
          { re: /^([A-Za-z0-9_-]+)\s*\[([^\]]+)\]$/, isOval: false },
          { re: /^([A-Za-z0-9_-]+)\s*\("([^"]+)"\)$/, isOval: true },
          { re: /^([A-Za-z0-9_-]+)$/, isOval: false },
        ];
        for (const p of pats) {
          const m = t.match(p.re);
          if (m) {
            const id = ensureId(m[1], "n");
            const rawLbl = m[2] || "";
            const prev = rawNodes.get(id);
            if (!prev || rawLbl) {
              rawNodes.set(id, { id, rawLbl: rawLbl || prev?.rawLbl || id, isOval: p.isOval || Boolean(prev?.isOval) });
            }
            if (pkgStack.length > 0) {
              insidePkgIds.add(id);
              const curPkg = pkgStack[pkgStack.length - 1];
              if (!curPkg.ucIds.includes(id)) curPkg.ucIds.push(id);
            }
            return id;
          }
        }
        return null;
      };

      for (const rawLine of lines) {
        const line = rawLine.trim();
        if (!line || /^(?:flowchart|graph|classDef|class\s|style\s|linkStyle|%%)/i.test(line)) continue;
        if (/^end$/i.test(line)) {
          if (pkgStack.length > 0) pkgStack.pop();
          continue;
        }
        const sg = line.match(/^subgraph\s+(?:[A-Za-z0-9_-]+\s*\["([^"]+)"\]|"([^"]+)"|(.+))$/i);
        if (sg) {
          const title = cleanUcText(sg[1] || sg[2] || sg[3] || "Système");
          const pkg = { id: ensureId(`pkg_${packages.length + 1}`, "pkg"), title, ucIds: [] };
          packages.push(pkg);
          pkgStack.push(pkg);
          continue;
        }
        const rel = line.match(/^(.+?)\s*(?:-\.\s*"([^"]*)"\s*\.->|-\.->\|"([^"]*)"\||-\.->\|([^|]*)\||-->\|"([^"]*)"\||-->\|([^|]*)\||---\|"([^"]*)"\||-\.->|-->|---)\s*(.+)$/);
        if (rel) {
          const from = registerFlowNode(rel[1]);
          const to = registerFlowNode(rel[8]);
          const lbl = cleanUcText(rel[2] || rel[3] || rel[4] || rel[5] || rel[6] || rel[7] || "");
          const isDotted = line.includes("-.->") || line.includes(".->");
          if (from && to) edges.push({ left: from, op: isDotted ? "..>" : "--", right: to, lbl });
          continue;
        }
        registerFlowNode(line);
      }

      for (const n of rawNodes.values()) {
        if (insidePkgIds.has(n.id) || n.isOval) {
          usecases.set(n.id, { id: n.id, label: cleanUcText(n.rawLbl) || n.id });
        } else {
          const stereoMatch = n.rawLbl.match(/(?:<<|«)([^>»]+)(?:>>|»)/);
          const stereo = stereoMatch ? `«${stereoMatch[1].trim()}»` : "";
          const label = cleanUcText(n.rawLbl.replace(/(?:<<|«)[^>»]+(?:>>|»)/g, ""));
          actors.set(n.id, { id: n.id, label: label || n.id, stereo });
        }
      }
    } else {
      const lines = src.split("\n");
      for (const rawLine of lines) {
        const line = rawLine.trim();
        if (!line) continue;
        if (/^(?:usecaseDiagram|@startuml|@enduml|left\s+to\s+right|top\s+to\s+bottom|skinparam\b|title\b|'|\/\/|%%)/i.test(line)) {
          continue;
        }
        if (line === "}") {
          if (pkgStack.length > 0) pkgStack.pop();
          continue;
        }
        const pkgMatch = line.match(/^(?:package|rectangle|system|boundary)\s+(?:"([^"]+)"|'([^']+)'|([^{\n]+?))(?:\s+as\s+([A-Za-z0-9_]+))?\s*\{\s*$/i);
        if (pkgMatch) {
          const title = cleanUcText(pkgMatch[1] || pkgMatch[2] || pkgMatch[3] || "Système");
          const id = ensureId(pkgMatch[4] || `pkg_${packages.length + 1}`, "pkg");
          const pkg = { id, title, ucIds: [] };
          packages.push(pkg);
          pkgStack.push(pkg);
          continue;
        }
        // Acteur système écrit comme rectangle "Nom" as ID <<actor>> / <<system>> (sans accolade)
        const rectActor = line.match(/^rectangle\s+(?:"([^"]+)"|'([^']+)')\s+as\s+([A-Za-z0-9_]+)(?:\s*(<<[^>]+>>|«[^»]+»))?\s*$/i);
        if (rectActor) {
          const label = cleanUcText(rectActor[1] || rectActor[2]);
          const id = ensureId(rectActor[3], "actor");
          const stereo = cleanDiagramLabel(rectActor[4] || "«system»");
          actors.set(id, { id, label, stereo, forceSystem: true });
          continue;
        }
        const actorQuoted = line.match(/^actor\s+(?:"([^"]+)"|'([^']+)'|:([^:]+):)\s+as\s+([A-Za-z0-9_]+)(?:\s*(<<[^>]+>>|«[^»]+»))?\s*$/i);
        if (actorQuoted) {
          const label = cleanUcText(actorQuoted[1] || actorQuoted[2] || actorQuoted[3]);
          const id = ensureId(actorQuoted[4], "actor");
          const stereo = cleanDiagramLabel(actorQuoted[5] || "");
          actors.set(id, { id, label, stereo });
          continue;
        }
        const actorReverse = line.match(/^actor\s+([A-Za-z0-9_]+)\s+as\s+(?:"([^"]+)"|'([^']+)')(?:\s*(<<[^>]+>>|«[^»]+»))?\s*$/i);
        if (actorReverse) {
          const id = ensureId(actorReverse[1], "actor");
          const label = cleanUcText(actorReverse[2] || actorReverse[3]);
          const stereo = cleanDiagramLabel(actorReverse[4] || "");
          actors.set(id, { id, label, stereo });
          continue;
        }
        const actorSimple = line.match(/^actor\s+(?:"([^"]+)"|'([^']+)'|:([^:]+):|([A-Za-z0-9_]+))(?:\s*(<<[^>]+>>|«[^»]+»))?\s*$/i);
        if (actorSimple) {
          const rawName = actorSimple[1] || actorSimple[2] || actorSimple[3] || actorSimple[4];
          const label = cleanUcText(rawName);
          const id = ensureId(actorSimple[4] || rawName, "actor");
          const stereo = cleanDiagramLabel(actorSimple[5] || "");
          actors.set(id, { id, label, stereo });
          continue;
        }
        const ucQuoted = line.match(/^(?:usecase\s+)?(?:"([^"]+)"|'([^']+)'|\(([^)\n]+)\))\s+as\s+([A-Za-z0-9_]+)(?:\s*(<<[^>]+>>|«[^»]+»))?\s*$/i);
        if (ucQuoted) {
          const label = cleanUcText(ucQuoted[1] || ucQuoted[2] || ucQuoted[3]);
          const id = ensureId(ucQuoted[4], "UC");
          usecases.set(id, { id, label });
          if (pkgStack.length > 0) pkgStack[pkgStack.length - 1].ucIds.push(id);
          continue;
        }
        const ucReverse = line.match(/^usecase\s+([A-Za-z0-9_]+)\s+as\s+(?:"([^"]+)"|'([^']+)'|\(([^)\n]+)\))\s*$/i);
        if (ucReverse) {
          const id = ensureId(ucReverse[1], "UC");
          const label = cleanUcText(ucReverse[2] || ucReverse[3] || ucReverse[4]);
          usecases.set(id, { id, label });
          if (pkgStack.length > 0) pkgStack[pkgStack.length - 1].ucIds.push(id);
          continue;
        }
        const edgeMatch = line.match(/^([A-Za-z0-9_]+)\s*(<\|--|--\|>|<\.\.|\.\.>|<\.|\.>|<-+|-+>|---+|--)\s*([A-Za-z0-9_]+)(?:\s*:\s*(.+))?$/);
        if (edgeMatch) {
          const left = ensureId(edgeMatch[1], "n");
          const op = edgeMatch[2];
          const right = ensureId(edgeMatch[3], "n");
          const lbl = cleanUcText(edgeMatch[4] || "");
          edges.push({ left, op, right, lbl });
        }
      }
    }

    // Classifie acteurs humains (Stick Man, à gauche) vs acteurs systèmes (Rectangle «system», à droite)
    const primaryActors = [];
    const systemActors = [];
    for (const a of actors.values()) {
      const isSystem =
        Boolean(a.forceSystem) ||
        /system|syst[eè]me|externe|service|api|banque|serveur|bdd|base\s+de\s+donn|paiement|sms|mail|erp|si\b/i.test(
          `${a.stereo} ${a.label}`
        );
      if (isSystem) {
        systemActors.push({ ...a, isSystem: true, stereo: a.stereo || "«system»" });
      } else {
        primaryActors.push({ ...a, isSystem: false });
      }
    }

    const systemTitle = packages.length > 0 ? packages[0].title : "Système";
    return {
      systemTitle,
      packages,
      actors,
      primaryActors,
      systemActors,
      usecases,
      edges,
    };
  }

  function wrapSvgText(text, maxChars) {
    const words = String(text || "").trim().split(/\s+/).filter(Boolean);
    if (!words.length) return [""];
    const lines = [];
    let cur = words[0];
    for (let i = 1; i < words.length; i++) {
      if ((cur + " " + words[i]).length <= maxChars) {
        cur += " " + words[i];
      } else {
        lines.push(cur);
        cur = words[i];
      }
    }
    lines.push(cur);
    return lines;
  }

  // Moteur SVG natif UML 2.5 pour Diagrammes de Cas d'Utilisation (vrais bonshommes Stick Man + ellipses + cadre système)
  function renderUseCaseSvg(model, dark) {
    const palette = dark
      ? {
          bg: "#161822",
          sysFill: "#1b1f2e",
          sysStroke: "#4b5e96",
          sysTitle: "#e2e8f0",
          ucFill: "#1e2948",
          ucStroke: "#5b8def",
          ucText: "#f1f5f9",
          actorStroke: "#e2e8f0",
          actorHead: "#475569",
          actorText: "#f1f5f9",
          sysActorFill: "#1e2436",
          sysActorStroke: "#7c8db5",
          line: "#94a3b8",
          pillFill: "#161822",
          pillStroke: "#475569",
          pillText: "#cbd5e1",
        }
      : {
          bg: "#ffffff",
          sysFill: "#f8faff",
          sysStroke: "#94a3b8",
          sysTitle: "#0f172a",
          ucFill: "#eef2ff",
          ucStroke: "#3b63d6",
          ucText: "#0f172a",
          actorStroke: "#1e293b",
          actorHead: "#cbd5e1",
          actorText: "#0f172a",
          sysActorFill: "#f1f5f9",
          sysActorStroke: "#475569",
          line: "#334155",
          pillFill: "#ffffff",
          pillStroke: "#cbd5e1",
          pillText: "#334155",
        };

    const ucList = [...model.usecases.values()];
    const ucIdSet = new Set(ucList.map((u) => u.id));

    // Détecte les cas d'utilisation cibles de <<include>> / <<extend>> pour les placer en colonne 2 (à droite)
    const secondaryUcIds = new Set();
    const primaryUcIds = new Set();
    for (const e of model.edges) {
      const from = e.op.startsWith("<") ? e.right : e.left;
      const to = e.op.startsWith("<") ? e.left : e.right;
      if (ucIdSet.has(from) && ucIdSet.has(to)) {
        if (/extend/i.test(e.lbl)) {
          secondaryUcIds.add(from);
        } else {
          secondaryUcIds.add(to);
        }
      }
      if (model.primaryActors.some((a) => a.id === from) && ucIdSet.has(to)) {
        primaryUcIds.add(to);
      }
      if (model.primaryActors.some((a) => a.id === to) && ucIdSet.has(from)) {
        primaryUcIds.add(from);
      }
    }

    const col1Ucs = [];
    const col2Ucs = [];
    for (const u of ucList) {
      if (secondaryUcIds.has(u.id) && !primaryUcIds.has(u.id)) {
        col2Ucs.push(u);
      } else {
        col1Ucs.push(u);
      }
    }
    // Si col2 a des éléments mais tous ont aussi un lien primaire, sépare quand même les cibles d'include pour éviter les croisements
    if (col2Ucs.length === 0 && secondaryUcIds.size > 0 && ucList.length >= 3) {
      for (let i = col1Ucs.length - 1; i >= 0; i--) {
        if (secondaryUcIds.has(col1Ucs[i].id) && col1Ucs.length > 1) {
          col2Ucs.unshift(col1Ucs.splice(i, 1)[0]);
        }
      }
    }

    const hasLeft = model.primaryActors.length > 0;
    const hasRight = model.systemActors.length > 0;
    const hasTwoCols = col2Ucs.length > 0;

    const leftColX = 86;
    const sysX = hasLeft ? 185 : 36;
    const ucRx = 104;
    const ucRy = 30;
    const col1Cx = sysX + 140;
    const col2Cx = col1Cx + 275;
    const sysW = hasTwoCols ? 555 : 280;
    const rightColX = sysX + sysW + 120;

    const maxRows = Math.max(
      1,
      col1Ucs.length,
      col2Ucs.length,
      model.primaryActors.length,
      model.systemActors.length
    );
    const rowStep = 94;
    const sysTop = 26;
    const contentTop = sysTop + 74;
    const sysH = Math.max(200, maxRows * rowStep + 62);
    const svgW = hasRight ? rightColX + 125 : sysX + sysW + 40;
    const svgH = sysTop + sysH + 34;

    const pos = new Map();

    // Positionnement des acteurs humains (Stick Man) centrés verticalement à gauche
    const placeColumn = (items, x, type) => {
      if (!items.length) return;
      const totalSpan = (items.length - 1) * rowStep;
      const startY = sysTop + sysH / 2 - totalSpan / 2;
      items.forEach((item, i) => {
        pos.set(item.id, { x, y: startY + i * rowStep, type, item });
      });
    };

    placeColumn(model.primaryActors, leftColX, "human");
    placeColumn(model.systemActors, rightColX, "system");
    placeColumn(col1Ucs, col1Cx, "usecase");
    if (hasTwoCols) {
      placeColumn(col2Ucs, col2Cx, "usecase");
    }

    const parts = [];
    parts.push(
      `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${svgW} ${svgH}" width="${svgW}" height="${svgH}" role="img" aria-label="${escapeXmlAttr(model.systemTitle)}">`
    );
    parts.push(`<rect x="0" y="0" width="${svgW}" height="${svgH}" rx="10" fill="${palette.bg}" />`);

    // 1. Cadre du système (System Boundary)
    parts.push(
      `<rect x="${sysX}" y="${sysTop}" width="${sysW}" height="${sysH}" rx="10" fill="${palette.sysFill}" stroke="${palette.sysStroke}" stroke-width="1.6" />`
    );
    parts.push(
      `<text x="${sysX + sysW / 2}" y="${sysTop + 28}" text-anchor="middle" font-family="system-ui,-apple-system,Segoe UI,Roboto,sans-serif" font-size="15" font-weight="700" fill="${palette.sysTitle}">${escapeXmlAttr(model.systemTitle)}</text>`
    );

    // Helper : point exact sur le bord d'un élément (ellipse, stick man ou rectangle système)
    const boundaryPoint = (node, targetX, targetY) => {
      const dx = targetX - node.x;
      const dy = targetY - node.y;
      if (node.type === "usecase") {
        const denom = Math.sqrt((dx * dx) / (ucRx * ucRx) + (dy * dy) / (ucRy * ucRy)) || 1;
        return { x: node.x + dx / denom, y: node.y + dy / denom };
      }
      if (node.type === "human") {
        return { x: node.x + (dx >= 0 ? 22 : -22), y: node.y - 2 };
      }
      // system actor box (w=172, h=62)
      const hw = 86;
      const hh = 31;
      const sx = dx !== 0 ? hw / Math.abs(dx) : Infinity;
      const sy = dy !== 0 ? hh / Math.abs(dy) : Infinity;
      const s = Math.min(sx, sy);
      return { x: node.x + dx * s, y: node.y + dy * s };
    };

    // 2. Relations (dessinées sous les ellipses/acteurs pour une netteté parfaite)
    const edgeLabelsSvg = [];
    for (const e of model.edges) {
      let fromId = e.left;
      let toId = e.right;
      if (e.op.startsWith("<")) {
        fromId = e.right;
        toId = e.left;
      }
      const p1 = pos.get(fromId);
      const p2 = pos.get(toId);
      if (!p1 || !p2) continue;

      const start = boundaryPoint(p1, p2.x, p2.y);
      const end = boundaryPoint(p2, p1.x, p1.y);
      const isDep = e.op.includes(".") || /include|extend/i.test(e.lbl);
      const isGen = e.op.includes("|");

      if (isDep) {
        const ang = Math.atan2(end.y - start.y, end.x - start.x);
        const len = 10;
        const a1x = end.x - len * Math.cos(ang - 0.45);
        const a1y = end.y - len * Math.sin(ang - 0.45);
        const a2x = end.x - len * Math.cos(ang + 0.45);
        const a2y = end.y - len * Math.sin(ang + 0.45);
        parts.push(
          `<line x1="${start.x.toFixed(1)}" y1="${start.y.toFixed(1)}" x2="${end.x.toFixed(1)}" y2="${end.y.toFixed(1)}" stroke="${palette.line}" stroke-width="1.5" stroke-dasharray="6 4" />`
        );
        parts.push(
          `<polyline points="${a1x.toFixed(1)},${a1y.toFixed(1)} ${end.x.toFixed(1)},${end.y.toFixed(1)} ${a2x.toFixed(1)},${a2y.toFixed(1)}" fill="none" stroke="${palette.line}" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" />`
        );
      } else if (isGen) {
        const ang = Math.atan2(end.y - start.y, end.x - start.x);
        const len = 12;
        const a1x = end.x - len * Math.cos(ang - 0.45);
        const a1y = end.y - len * Math.sin(ang - 0.45);
        const a2x = end.x - len * Math.cos(ang + 0.45);
        const a2y = end.y - len * Math.sin(ang + 0.45);
        parts.push(
          `<line x1="${start.x.toFixed(1)}" y1="${start.y.toFixed(1)}" x2="${((a1x + a2x) / 2).toFixed(1)}" y2="${((a1y + a2y) / 2).toFixed(1)}" stroke="${palette.line}" stroke-width="1.6" />`
        );
        parts.push(
          `<polygon points="${end.x.toFixed(1)},${end.y.toFixed(1)} ${a1x.toFixed(1)},${a1y.toFixed(1)} ${a2x.toFixed(1)},${a2y.toFixed(1)}" fill="${palette.bg}" stroke="${palette.line}" stroke-width="1.6" />`
        );
      } else {
        parts.push(
          `<line x1="${start.x.toFixed(1)}" y1="${start.y.toFixed(1)}" x2="${end.x.toFixed(1)}" y2="${end.y.toFixed(1)}" stroke="${palette.line}" stroke-width="1.6" />`
        );
      }

      if (e.lbl) {
        const mx = (start.x + end.x) / 2;
        const my = (start.y + end.y) / 2;
        const textW = Math.max(54, e.lbl.length * 6.8 + 16);
        edgeLabelsSvg.push(
          `<g>` +
            `<rect x="${(mx - textW / 2).toFixed(1)}" y="${(my - 11).toFixed(1)}" width="${textW.toFixed(1)}" height="22" rx="6" fill="${palette.pillFill}" stroke="${palette.pillStroke}" stroke-width="1" />` +
            `<text x="${mx.toFixed(1)}" y="${(my + 4).toFixed(1)}" text-anchor="middle" font-family="system-ui,-apple-system,Segoe UI,Roboto,sans-serif" font-size="11.5" font-weight="600" fill="${palette.pillText}">${escapeXmlAttr(e.lbl)}</text>` +
          `</g>`
        );
      }
    }

    // 3. Ellipses des Cas d'Utilisation (UML 2.5)
    for (const u of ucList) {
      const p = pos.get(u.id);
      if (!p) continue;
      const lines = wrapSvgText(u.label, 22).slice(0, 3);
      const lineH = 15;
      const firstY = p.y - ((lines.length - 1) * lineH) / 2 + 4;
      parts.push(
        `<ellipse cx="${p.x}" cy="${p.y}" rx="${ucRx}" ry="${ucRy}" fill="${palette.ucFill}" stroke="${palette.ucStroke}" stroke-width="1.7" />`
      );
      lines.forEach((ln, idx) => {
        parts.push(
          `<text x="${p.x}" y="${(firstY + idx * lineH).toFixed(1)}" text-anchor="middle" font-family="system-ui,-apple-system,Segoe UI,Roboto,sans-serif" font-size="12.5" font-weight="500" fill="${palette.ucText}">${escapeXmlAttr(ln)}</text>`
        );
      });
    }

    // 4. Acteurs humains : vrais bonshommes « Stick Man » UML 2.5
    for (const a of model.primaryActors) {
      const p = pos.get(a.id);
      if (!p) continue;
      const x = p.x;
      const y = p.y - 6;
      parts.push(
        `<g class="uml-stickman">` +
          `<circle cx="${x}" cy="${y - 20}" r="9.5" fill="${palette.actorHead}" stroke="${palette.actorStroke}" stroke-width="2" />` +
          `<line x1="${x}" y1="${y - 10.5}" x2="${x}" y2="${y + 8}" stroke="${palette.actorStroke}" stroke-width="2.1" stroke-linecap="round" />` +
          `<line x1="${x - 15}" y1="${y - 3}" x2="${x + 15}" y2="${y - 3}" stroke="${palette.actorStroke}" stroke-width="2.1" stroke-linecap="round" />` +
          `<line x1="${x}" y1="${y + 8}" x2="${x - 12}" y2="${y + 24}" stroke="${palette.actorStroke}" stroke-width="2.1" stroke-linecap="round" />` +
          `<line x1="${x}" y1="${y + 8}" x2="${x + 12}" y2="${y + 24}" stroke="${palette.actorStroke}" stroke-width="2.1" stroke-linecap="round" />` +
        `</g>`
      );
      const nameLines = wrapSvgText(a.label, 18).slice(0, 2);
      nameLines.forEach((ln, idx) => {
        parts.push(
          `<text x="${x}" y="${y + 40 + idx * 15}" text-anchor="middle" font-family="system-ui,-apple-system,Segoe UI,Roboto,sans-serif" font-size="13" font-weight="600" fill="${palette.actorText}">${escapeXmlAttr(ln)}</text>`
        );
      });
    }

    // 5. Acteurs systèmes secondaires : rectangles UML «system»
    for (const a of model.systemActors) {
      const p = pos.get(a.id);
      if (!p) continue;
      const w = 172;
      const h = 62;
      const bx = p.x - w / 2;
      const by = p.y - h / 2;
      parts.push(
        `<rect x="${bx}" y="${by}" width="${w}" height="${h}" rx="6" fill="${palette.sysActorFill}" stroke="${palette.sysActorStroke}" stroke-width="1.6" />`
      );
      parts.push(
        `<text x="${p.x}" y="${by + 18}" text-anchor="middle" font-family="system-ui,-apple-system,Segoe UI,Roboto,sans-serif" font-size="11" font-style="italic" fill="${palette.pillText}">${escapeXmlAttr(a.stereo || "«system»")}</text>`
      );
      const nameLines = wrapSvgText(a.label, 20).slice(0, 2);
      const startY = by + (nameLines.length === 1 ? 42 : 36);
      nameLines.forEach((ln, idx) => {
        parts.push(
          `<text x="${p.x}" y="${startY + idx * 15}" text-anchor="middle" font-family="system-ui,-apple-system,Segoe UI,Roboto,sans-serif" font-size="12.5" font-weight="600" fill="${palette.actorText}">${escapeXmlAttr(ln)}</text>`
        );
      });
    }

    // 6. Étiquettes «include» / «extend» au premier plan
    parts.push(...edgeLabelsSvg);
    parts.push("</svg>");
    return parts.join("");
  }

  function buildUseCaseDrawioXml(model, title) {
    const cellsXml = [];
    const cellIds = new Map();
    let nextId = 2;

    const sysId = String(nextId++);
    const ucList = [...model.usecases.values()];
    const sysH = Math.max(240, ucList.length * 85 + 70);
    cellsXml.push(
      `        <mxCell id="${sysId}" value="${escapeXmlAttr(model.systemTitle)}" style="swimlane;whiteSpace=wrap;html=1;startSize=30;fillColor=#f8faff;strokeColor=#64748b;" vertex="1" parent="1">\n` +
      `          <mxGeometry x="220" y="40" width="380" height="${sysH}" as="geometry" />\n` +
      `        </mxCell>`
    );

    model.primaryActors.forEach((a, idx) => {
      const cid = String(nextId++);
      cellIds.set(a.id, cid);
      cellsXml.push(
        `        <mxCell id="${cid}" value="${escapeXmlAttr(a.label)}" style="shape=umlActor;verticalLabelPosition=bottom;verticalAlign=top;html=1;outlineConnect=0;" vertex="1" parent="1">\n` +
        `          <mxGeometry x="80" y="${90 + idx * 110}" width="34" height="64" as="geometry" />\n` +
        `        </mxCell>`
      );
    });

    ucList.forEach((u, idx) => {
      const cid = String(nextId++);
      cellIds.set(u.id, cid);
      cellsXml.push(
        `        <mxCell id="${cid}" value="${escapeXmlAttr(u.label)}" style="ellipse;whiteSpace=wrap;html=1;fillColor=#eef2ff;strokeColor=#2563eb;" vertex="1" parent="${sysId}">\n` +
        `          <mxGeometry x="80" y="${50 + idx * 80}" width="220" height="54" as="geometry" />\n` +
        `        </mxCell>`
      );
    });

    model.systemActors.forEach((a, idx) => {
      const cid = String(nextId++);
      cellIds.set(a.id, cid);
      const val = `${a.stereo || "«system»"}\n${a.label}`;
      cellsXml.push(
        `        <mxCell id="${cid}" value="${escapeXmlAttr(val)}" style="rounded=0;whiteSpace=wrap;html=1;fillColor=#f1f5f9;strokeColor=#475569;" vertex="1" parent="1">\n` +
        `          <mxGeometry x="680" y="${100 + idx * 100}" width="170" height="62" as="geometry" />\n` +
        `        </mxCell>`
      );
    });

    model.edges.forEach((e) => {
      const fromId = e.op.startsWith("<") ? e.right : e.left;
      const toId = e.op.startsWith("<") ? e.left : e.right;
      const src = cellIds.get(fromId);
      const tgt = cellIds.get(toId);
      if (!src || !tgt) return;
      const eid = String(nextId++);
      const isDep = e.op.includes(".") || /include|extend/i.test(e.lbl);
      const style = isDep
        ? "endArrow=open;endSize=10;dashed=1;html=1;strokeColor=#475569;"
        : "endArrow=none;html=1;strokeColor=#334155;";
      cellsXml.push(
        `        <mxCell id="${eid}" value="${escapeXmlAttr(e.lbl)}" style="${style}" edge="1" parent="1" source="${src}" target="${tgt}">\n` +
        `          <mxGeometry relative="1" as="geometry" />\n` +
        `        </mxCell>`
      );
    });

    const diagramName = escapeXmlAttr(title || model.systemTitle || "Cas d'utilisation UML");
    return [
      '<?xml version="1.0" encoding="UTF-8"?>',
      '<mxfile host="app.diagrams.net" agent="Sekou AI">',
      `  <diagram id="sekou-uc" name="${diagramName}">`,
      '    <mxGraphModel dx="1200" dy="800" grid="1" gridSize="10" guides="1" tooltips="1" connect="1" arrows="1" fold="1" page="1" pageScale="1" pageWidth="1169" pageHeight="827">',
      "      <root>",
      '        <mxCell id="0" />',
      '        <mxCell id="1" parent="0" />',
      ...cellsXml,
      "      </root>",
      "    </mxGraphModel>",
      "  </diagram>",
      "</mxfile>",
    ].join("\n");
  }

  function createUseCaseCard(rawCode, options = {}) {
    const model = parseUseCaseModel(rawCode);
    const title = options.titleOverride || "Diagramme de cas d'utilisation UML";
    const subtitle = options.subtitle || "UML 2.5 · Stick Man natif";
    const svgMarkup = renderUseCaseSvg(model, isDarkMode());

    const card = document.createElement("div");
    card.className = "viz-card mermaid-card usecase-card";

    const head = document.createElement("div");
    head.className = "viz-head";
    const titles = document.createElement("div");
    const hTitle = document.createElement("div");
    hTitle.className = "viz-title";
    hTitle.textContent = title;
    const hSub = document.createElement("div");
    hSub.className = "viz-subtitle";
    hSub.textContent = subtitle;
    titles.append(hTitle, hSub);

    const actions = document.createElement("div");
    actions.className = "viz-head-actions";

    const expandBtn = document.createElement("button");
    expandBtn.type = "button";
    expandBtn.className = "mermaid-act-pill";
    expandBtn.textContent = "Agrandir";

    const codeBtn = document.createElement("button");
    codeBtn.type = "button";
    codeBtn.className = "mermaid-act-pill";
    codeBtn.textContent = "Code";

    const svgBtn = document.createElement("button");
    svgBtn.type = "button";
    svgBtn.className = "mermaid-act-pill";
    svgBtn.textContent = "SVG";

    const pngBtn = document.createElement("button");
    pngBtn.type = "button";
    pngBtn.className = "mermaid-act-pill";
    pngBtn.textContent = "PNG";

    const drawioBtn = document.createElement("button");
    drawioBtn.type = "button";
    drawioBtn.className = "mermaid-act-pill";
    drawioBtn.textContent = "Draw.io";
    drawioBtn.title = "Télécharger au format .drawio avec vrais acteurs UML";

    actions.append(expandBtn, codeBtn, svgBtn, pngBtn, drawioBtn);
    head.append(titles, actions);
    card.appendChild(head);

    const stage = document.createElement("div");
    stage.className = "mermaid-stage";
    stage.innerHTML = svgMarkup;
    card.appendChild(stage);

    const touchHint = document.createElement("div");
    touchHint.className = "diagram-touch-hint";
    touchHint.textContent = "Glisse ↔ pour parcourir · Appuie sur le diagramme pour zoomer";
    card.appendChild(touchHint);

    let ucTapStart = null;
    stage.addEventListener("touchstart", (e) => {
      const t = e.touches && e.touches[0];
      ucTapStart = t ? { x: t.clientX, y: t.clientY } : null;
    }, { passive: true });
    stage.addEventListener("touchend", (e) => {
      const t = e.changedTouches && e.changedTouches[0];
      if (!ucTapStart || !t) return;
      if (Math.hypot(t.clientX - ucTapStart.x, t.clientY - ucTapStart.y) < 10) {
        openMermaidLightbox(stage.innerHTML, title);
      }
      ucTapStart = null;
    }, { passive: true });

    const sourceBox = document.createElement("pre");
    sourceBox.className = "md-pre mermaid-source";
    sourceBox.hidden = true;
    const sourceCode = document.createElement("code");
    sourceCode.textContent = String(options.originalCode || rawCode || "").trim();
    sourceBox.appendChild(sourceCode);
    card.appendChild(sourceBox);

    codeBtn.addEventListener("click", () => {
      sourceBox.hidden = !sourceBox.hidden;
      codeBtn.textContent = sourceBox.hidden ? "Code" : "Masquer";
    });
    expandBtn.addEventListener("click", () => openMermaidLightbox(stage.innerHTML, title));
    svgBtn.addEventListener("click", () => {
      const blob = new Blob([stage.innerHTML], { type: "image/svg+xml;charset=utf-8" });
      const u = URL.createObjectURL(blob);
      downloadDataUrl(u, "cas_utilisation_uml_sekou.svg");
      setTimeout(() => URL.revokeObjectURL(u), 1000);
    });
    pngBtn.addEventListener("click", () => exportSvgAsPng(stage.querySelector("svg"), "cas_utilisation_uml_sekou.png"));
    drawioBtn.addEventListener("click", () => {
      const xml = buildUseCaseDrawioXml(model, title);
      const blob = new Blob([xml], { type: "application/xml;charset=utf-8" });
      const u = URL.createObjectURL(blob);
      downloadDataUrl(u, "cas_utilisation_uml_sekou.drawio");
      setTimeout(() => URL.revokeObjectURL(u), 1000);
    });

    return card;
  }

  function transpileUseCaseToMermaid(rawCode) {
    const model = parseUseCaseModel(rawCode);
    const out = ["flowchart LR"];
    const inAnyPkg = new Set(model.packages.flatMap((p) => p.ucIds));
    const humanActorIds = [];
    const sysActorIds = [];
    const ucIds = [];

    for (const a of model.primaryActors) {
      out.push(`  ${a.id}(["${a.label}"])`);
      humanActorIds.push(a.id);
    }
    for (const a of model.systemActors) {
      const fullLabel = a.stereo ? `${a.stereo} · ${a.label}` : a.label;
      out.push(`  ${a.id}["${fullLabel}"]`);
      sysActorIds.push(a.id);
    }
    for (const pkg of model.packages) {
      out.push(`  subgraph ${pkg.id}["${pkg.title}"]`);
      for (const uid of pkg.ucIds) {
        const uc = model.usecases.get(uid);
        if (uc) {
          out.push(`    ${uc.id}(["${uc.label}"])`);
          ucIds.push(uc.id);
        }
      }
      out.push("  end");
    }
    for (const uc of model.usecases.values()) {
      if (!inAnyPkg.has(uc.id)) {
        out.push(`  ${uc.id}(["${uc.label}"])`);
        ucIds.push(uc.id);
      }
    }
    for (const e of model.edges) {
      const from = e.op.startsWith("<") ? e.right : e.left;
      const to = e.op.startsWith("<") ? e.left : e.right;
      const isDotted = e.op.includes(".");
      const arrow = e.op === "--" || e.op === "---" ? "---" : (isDotted ? "-.->" : "-->");
      if (e.lbl) {
        if (arrow === "-.->") out.push(`  ${from} -.->|"${e.lbl}"| ${to}`);
        else if (arrow === "---") out.push(`  ${from} ---|"${e.lbl}"| ${to}`);
        else out.push(`  ${from} -->|"${e.lbl}"| ${to}`);
      } else {
        out.push(`  ${from} ${arrow} ${to}`);
      }
    }
    if (humanActorIds.length) {
      out.push("  classDef umlActor fill:#eef2ff,stroke:#3248c4,stroke-width:2px,color:#1e293b");
      out.push(`  class ${humanActorIds.join(",")} umlActor`);
    }
    if (sysActorIds.length) {
      out.push("  classDef umlSystem fill:#f1f5f9,stroke:#475569,stroke-width:2px,stroke-dasharray:4 3,color:#0f172a");
      out.push(`  class ${sysActorIds.join(",")} umlSystem`);
    }
    if (ucIds.length) {
      out.push("  classDef umlUseCase fill:#ffffff,stroke:#2563eb,stroke-width:1.5px,color:#0f172a");
      out.push(`  class ${ucIds.join(",")} umlUseCase`);
    }
    return out.join("\n");
  }

  function sanitizeMermaidCode(rawCode) {
    let s = String(rawCode || "").replace(/\r\n?/g, "\n").trim();
    // Retire d'éventuelles balises ```mermaid / ```plantuml imbriquées
    s = s.replace(/^```(?:mermaid|plantuml|puml)?\s*\n?/i, "").replace(/\n?```\s*$/i, "").trim();
    // Retire tout HTML dangereux (<script>, event handlers)
    s = s.replace(/<script\b[^>]*>[\s\S]*?<\/script>/gi, "");
    s = s.replace(/\son[a-z]+\s*=\s*(?:"[^"]*"|'[^']*'|[^\s>]+)/gi, "");

    // Transpilation automatique si le LLM a produit du usecaseDiagram / PlantUML Use Case
    if (isUseCaseDiagram(s)) {
      return transpileUseCaseToMermaid(s);
    }

    // Retire @startuml/@enduml s'ils traînent autour d'un diagramme Mermaid
    s = s.replace(/^\s*@startuml[^\n]*\n?/i, "").replace(/\n?\s*@enduml\s*$/i, "").trim();

    // Réparations syntaxiques ciblées pour flowchart / graph
    if (/^(?:flowchart|graph)\b/im.test(s)) {
      // Remplace <<Stereotype>> par «Stereotype» (évite les erreurs de parsing SVG/HTML)
      s = s.replace(/<<([^<>\n]+)>>/g, "«$1»");
      // Remplace les \n littéraux dans les chaînes quotées par de vrais espaces propres (évite l'affichage littéral "\n")
      s = s.replace(/"([^"\n]*\\n[^"\n]*)"/g, (_, inner) => `"${inner.replace(/\\n/g, " · ")}"`);

      // Répare les formes hybrides invalides générées par les LLM : P1{("(1, 0)")} -> P1{"(1, 0)"}
      s = s.replace(
        /(\b[A-Za-z0-9_-]+\s*)\{\(\s*"([^"\n]*)"\s*\)\}/g,
        (_, pre, inner) => `${pre}{"${inner.replace(/"/g, "'").trim()}"}`
      );
      s = s.replace(
        /(\b[A-Za-z0-9_-]+\s*)\{\(([^}\n]*)\)\}/g,
        (_, pre, inner) => `${pre}{"${inner.replace(/"/g, "'").trim()}"}`
      );
      // Répare les cercles contenant des parenthèses non quotées : N1(((3, 2))) -> N1(("(3, 2)"))
      s = s.replace(
        /(\b[A-Za-z0-9_-]+\s*)\(\(([^"\n]*\([^"\n]*\)[^"\n]*)\)\)/g,
        (_, pre, inner) => `${pre}(("${inner.replace(/"/g, "'").trim()}"))`
      );
      // Répare les labels carrés non quotés contenant parenthèses, slash ou deux-points : A[Label (Info) / détail]
      s = s.replace(
        /(\b[A-Za-z0-9_-]+\s*)\[([^\]"\n]*[()\/:][^\]"\n]*)\]/g,
        (_, pre, inner) => {
          const t = inner.trim();
          // Préserve les vrais cylindres [(...)] si c'est déjà une forme volontaire non-tuple
          if (/^\("[^"]+"\)$/.test(t)) return `${pre}[${t}]`;
          return `${pre}["${t.replace(/"/g, "'")}"]`;
        }
      );

      // Répare les losanges non quotés contenant parenthèses, slash, deux-points ou ?
      s = s.replace(
        /(\b[A-Za-z0-9_-]+\s*)\{([^}"\n]*[()\/:?][^}"\n]*)\}/g,
        (_, pre, inner) => `${pre}{"${inner.replace(/"/g, "'").trim()}"}`
      );

      // Répare les labels d'arêtes non quotés contenant parenthèses, slash ou guillemets : -->|Label (A/B)|
      s = s.replace(
        /\|([^|"\n]*[()\/:][^|"\n]*)\|/g,
        (_, inner) => `|"${inner.replace(/"/g, "'").trim()}"|`
      );

      // Sécurise les subgraphs non quotés avec parenthèses ou slash : subgraph Titre (Détail)
      let sgIdx = 0;
      s = s.replace(/^(\s*subgraph\s+)([^"\[\n]+)$/gm, (full, prefix, rest) => {
        const t = rest.trim();
        if (!t || /^[A-Za-z0-9_-]+$/.test(t) || /\[/.test(t) || /^"[^"]+"$/.test(t)) return full;
        if (/[()\/:]/.test(t)) {
          return `${prefix}sg_${++sgIdx}["${t.replace(/"/g, "'")}"]`;
        }
        return full;
      });
    }

    // classDiagram / sequenceDiagram / stateDiagram : retire les guillemets entourant les labels de relations après ":"
    // (sinon Mermaid v11 affiche littéralement &quot;label&quot;)
    if (/^(?:classDiagram|sequenceDiagram|stateDiagram)/im.test(s)) {
      s = s.replace(
        /^(\s*[^:\n]+(?:--|\.\.|->>|-->>|-->|<--|<\.\.|\.\.>|<\|\.\.|\.\.\|>|<\|\-\-|\-\-\|>|\*--|--\*|o--|--o)[^:\n]*:\s*)"([^"\n]+)"\s*$/gm,
        "$1$2"
      );
      s = s.replace(/&quot;/gi, "'");
    }
    return s;
  }

  function detectMermaidTitle(code, rawCode) {
    if (rawCode && isUseCaseDiagram(rawCode)) return "Diagramme de cas d'utilisation UML";
    const first = (String(code || "").trim().split("\n")[0] || "").toLowerCase();
    if (first.startsWith("classdiagram")) return "Diagramme de classes UML";
    if (first.startsWith("sequencediagram")) return "Diagramme de séquence UML";
    if (first.startsWith("statediagram")) return "Diagramme d'états";
    if (first.startsWith("erdiagram")) return "Diagramme Entité-Association";
    if (first.startsWith("gantt")) return "Diagramme de Gantt";
    if (first.startsWith("mindmap")) return "Carte mentale";
    if (first.startsWith("gitgraph")) return "Graphe Git";
    if (first.startsWith("flowchart") || first.startsWith("graph")) return "Diagramme technique / Organigramme";
    return "Diagramme technique";
  }

  function escapeXmlAttr(str) {
    return String(str || "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&apos;");
  }

  // Export Draw.io (.drawio / mxGraph XML) depuis un diagramme Mermaid structuré
  function buildDrawioXml(mermaidCode, title) {
    const lines = String(mermaidCode || "").replace(/\r\n?/g, "\n").split("\n");
    const nodes = new Map();
    const edges = [];

    const addNode = (id, label, shape = "rect") => {
      if (!id) return;
      const existing = nodes.get(id);
      if (!existing || (label && existing.label === id)) {
        nodes.set(id, { id, label: label || id, shape: existing?.shape && shape === "rect" ? existing.shape : shape });
      }
    };

    const parseNodeToken = (tok) => {
      const t = String(tok || "").trim();
      const patterns = [
        { re: /^([A-Za-z0-9_-]+)\s*\(\["([^"]+)"\]\)$/, shape: "stadium" },
        { re: /^([A-Za-z0-9_-]+)\s*\(\[([^\]]+)\]\)$/, shape: "stadium" },
        { re: /^([A-Za-z0-9_-]+)\s*\{"([^"]+)"\}$/, shape: "rhombus" },
        { re: /^([A-Za-z0-9_-]+)\s*\{([^}]+)\}$/, shape: "rhombus" },
        { re: /^([A-Za-z0-9_-]+)\s*\["([^"]+)"\]$/, shape: "rect" },
        { re: /^([A-Za-z0-9_-]+)\s*\[([^\]]+)\]$/, shape: "rect" },
        { re: /^([A-Za-z0-9_-]+)\s*\("([^"]+)"\)$/, shape: "rounded" },
        { re: /^([A-Za-z0-9_-]+)\s*\(([^)]+)\)$/, shape: "rounded" },
        { re: /^([A-Za-z0-9_-]+)$/, shape: "rect" },
      ];
      for (const p of patterns) {
        const m = t.match(p.re);
        if (m) {
          addNode(m[1], m[2] ? m[2].trim() : m[1], p.shape);
          return m[1];
        }
      }
      return null;
    };

    for (const rawLine of lines) {
      const line = rawLine.trim();
      if (!line || /^(?:flowchart|graph|classDiagram|sequenceDiagram|stateDiagram|erDiagram|subgraph|end|classDef|class\s|style\s|linkStyle|%%)/i.test(line)) {
        continue;
      }
      // Relation Mermaid : A -->|"lbl"| B | A -.->|"lbl"| B | A -. "lbl" .-> B | A --> B | A --- B
      const rel = line.match(/^(.+?)\s*(?:-\.\s*"([^"]*)"\s*\.->|-\.->\|"([^"]*)"\||-\.->\|([^|]*)\||-->\|"([^"]*)"\||-->\|([^|]*)\||---\|"([^"]*)"\||-\.->|-->|---|->>|-->>)\s*(.+)$/);
      if (rel) {
        const fromId = parseNodeToken(rel[1]);
        const toId = parseNodeToken(rel[8]);
        const lbl = (rel[2] || rel[3] || rel[4] || rel[5] || rel[6] || rel[7] || "").trim();
        const dashed = line.includes("-.->") || line.includes(".->") || line.includes("-->>");
        if (fromId && toId) {
          edges.push({ from: fromId, to: toId, label: lbl, dashed });
        }
        continue;
      }
      // Déclaration de nœud isolé ou participant/class
      const decl = line.match(/^(?:participant|actor|class)\s+([A-Za-z0-9_-]+)(?:\s+as\s+(.+))?$/i);
      if (decl) {
        addNode(decl[1], (decl[2] || decl[1]).replace(/^"|"$/g, "").trim(), "rect");
        continue;
      }
      parseNodeToken(line);
    }

    const nodeArr = [...nodes.values()];
    const cols = Math.max(2, Math.ceil(Math.sqrt(Math.max(1, nodeArr.length))));
    const cellIds = new Map();
    const cellsXml = [];
    let nextId = 2;

    nodeArr.forEach((n, idx) => {
      const cid = String(nextId++);
      cellIds.set(n.id, cid);
      const col = idx % cols;
      const row = Math.floor(idx / cols);
      const x = 60 + col * 240;
      const y = 60 + row * 120;
      const w = Math.min(220, Math.max(140, n.label.length * 7 + 36));
      const h = n.shape === "rhombus" ? 72 : 52;
      let style = "rounded=1;whiteSpace=wrap;html=1;fillColor=#ffffff;strokeColor=#2563eb;strokeWidth=1.5;";
      if (n.shape === "stadium") {
        style = "ellipse;whiteSpace=wrap;html=1;fillColor=#eef2ff;strokeColor=#3248c4;strokeWidth=1.5;";
      } else if (n.shape === "rhombus") {
        style = "rhombus;whiteSpace=wrap;html=1;fillColor=#fffbeb;strokeColor=#d97706;strokeWidth=1.5;";
      }
      cellsXml.push(
        `        <mxCell id="${cid}" value="${escapeXmlAttr(n.label)}" style="${style}" vertex="1" parent="1">\n` +
        `          <mxGeometry x="${x}" y="${y}" width="${w}" height="${h}" as="geometry" />\n` +
        `        </mxCell>`
      );
    });

    edges.forEach((e) => {
      const src = cellIds.get(e.from);
      const tgt = cellIds.get(e.to);
      if (!src || !tgt) return;
      const eid = String(nextId++);
      const style = `edgeStyle=orthogonalEdgeStyle;rounded=1;orthogonalLoop=1;jettySize=auto;html=1;${e.dashed ? "dashed=1;" : ""}strokeColor=#475569;`;
      cellsXml.push(
        `        <mxCell id="${eid}" value="${escapeXmlAttr(e.label)}" style="${style}" edge="1" parent="1" source="${src}" target="${tgt}">\n` +
        `          <mxGeometry relative="1" as="geometry" />\n` +
        `        </mxCell>`
      );
    });

    const diagramName = escapeXmlAttr(title || "Diagramme Sekou");
    return [
      '<?xml version="1.0" encoding="UTF-8"?>',
      '<mxfile host="app.diagrams.net" agent="Sekou AI">',
      `  <diagram id="sekou-diag" name="${diagramName}">`,
      '    <mxGraphModel dx="1200" dy="800" grid="1" gridSize="10" guides="1" tooltips="1" connect="1" arrows="1" fold="1" page="1" pageScale="1" pageWidth="1169" pageHeight="827">',
      "      <root>",
      '        <mxCell id="0" />',
      '        <mxCell id="1" parent="0" />',
      ...cellsXml,
      "      </root>",
      "    </mxGraphModel>",
      "  </diagram>",
      "</mxfile>",
    ].join("\n");
  }

  function exportMermaidAsDrawio(mermaidCode, title, filename) {
    const xml = buildDrawioXml(mermaidCode, title);
    const blob = new Blob([xml], { type: "application/xml;charset=utf-8" });
    const u = URL.createObjectURL(blob);
    downloadDataUrl(u, filename || "diagramme_sekou.drawio");
    setTimeout(() => URL.revokeObjectURL(u), 1000);
  }

  function ensureMermaidInitialized() {
    if (!window.mermaid || typeof window.mermaid.initialize !== "function") return false;
    const dark = isDarkMode();
    window.mermaid.initialize({
      startOnLoad: false,
      securityLevel: "strict",
      theme: "base",
      htmlLabels: false,
      fontFamily: 'system-ui, -apple-system, "Segoe UI", Roboto, sans-serif',
      flowchart: { htmlLabels: false, curve: "basis", padding: 16, nodeSpacing: 42, rankSpacing: 52 },
      class: { htmlLabels: false, padding: 14 },
      sequence: { actorMargin: 50, messageMargin: 36, mirrorActors: false },
      themeVariables: dark
        ? {
            background: "#161822",
            primaryColor: "#1f294a",
            primaryTextColor: "#ececf1",
            primaryBorderColor: "#5b8def",
            lineColor: "#8fa2c8",
            secondaryColor: "#1d2030",
            tertiaryColor: "#181b28",
            edgeLabelBackground: "#1b1e2b",
            clusterBkg: "#161926",
            clusterBorder: "#394872",
            fontSize: "14px",
          }
        : {
            background: "#ffffff",
            primaryColor: "#eef2ff",
            primaryTextColor: "#14161c",
            primaryBorderColor: "#4f6be8",
            lineColor: "#475569",
            secondaryColor: "#f8fafc",
            tertiaryColor: "#f1f5f9",
            edgeLabelBackground: "#ffffff",
            clusterBkg: "#f8faff",
            clusterBorder: "#c7d2fe",
            fontSize: "14px",
          },
    });
    return true;
  }

  function alignMermaidEdgeLabels(svgEl) {
    if (!svgEl || typeof svgEl.querySelectorAll !== "function") return;
    svgEl.querySelectorAll(".edgeLabel").forEach((group) => {
      const bg = group.querySelector("rect");
      if (!bg) return;
      const txt = group.querySelector("text");
      if (txt && typeof txt.getBBox === "function") {
        try {
          if (!String(txt.textContent || "").trim()) {
            bg.style.display = "none";
            return;
          }
          if (txt.parentNode && bg.parentNode !== txt.parentNode) {
            txt.parentNode.insertBefore(bg, txt);
            bg.removeAttribute("transform");
          }
          const bb = txt.getBBox();
          if (bb && bb.width > 0 && bb.height > 0) {
            bg.style.display = "";
            bg.setAttribute("x", String(bb.x - 8));
            bg.setAttribute("y", String(bb.y - 4));
            bg.setAttribute("width", String(bb.width + 16));
            bg.setAttribute("height", String(bb.height + 8));
            bg.setAttribute("rx", "6");
            bg.setAttribute("ry", "6");
            return;
          }
        } catch {}
      }
      const fo = group.querySelector("foreignObject");
      if (fo) {
        const hasText = String(fo.textContent || "").trim().length > 0;
        if (!hasText) {
          bg.style.display = "none";
          return;
        }
        const fx = parseFloat(fo.getAttribute("x") || "0") || 0;
        const fy = parseFloat(fo.getAttribute("y") || "0") || 0;
        const fw = parseFloat(fo.getAttribute("width") || "0") || 0;
        const fh = parseFloat(fo.getAttribute("height") || "0") || 0;
        if (fw > 0 && fh > 0) {
          if (fo.parentNode && bg.parentNode !== fo.parentNode) {
            fo.parentNode.insertBefore(bg, fo);
            bg.removeAttribute("transform");
          }
          bg.style.display = "";
          bg.setAttribute("x", String(fx - 6));
          bg.setAttribute("y", String(fy - 3));
          bg.setAttribute("width", String(fw + 12));
          bg.setAttribute("height", String(fh + 6));
          bg.setAttribute("rx", "6");
          bg.setAttribute("ry", "6");
        }
      }
    });
  }

  function openMermaidLightbox(svgMarkup, title) {
    const backdrop = document.createElement("div");
    backdrop.className = "mermaid-lightbox";
    backdrop.setAttribute("role", "dialog");
    backdrop.setAttribute("aria-modal", "true");

    const panel = document.createElement("div");
    panel.className = "mermaid-lb-panel";

    const bar = document.createElement("div");
    bar.className = "mermaid-lb-bar";
    const ttl = document.createElement("span");
    ttl.className = "viz-title";
    ttl.textContent = title || "Diagramme";

    let zoom = 1;
    const controls = document.createElement("div");
    controls.className = "mermaid-lb-actions";

    const mkBtn = (label, handler) => {
      const b = document.createElement("button");
      b.type = "button";
      b.className = "math-tool-btn";
      b.textContent = label;
      b.addEventListener("click", handler);
      return b;
    };

    const viewport = document.createElement("div");
    viewport.className = "mermaid-lb-viewport";
    const stage = document.createElement("div");
    stage.className = "mermaid-lb-stage";
    stage.innerHTML = svgMarkup;
    const lbSvg = stage.querySelector("svg");
    if (lbSvg && lbSvg.id) {
      const oldId = lbSvg.id;
      const newId = "lb-" + oldId;
      stage.innerHTML = svgMarkup.split(oldId).join(newId);
    }
    viewport.appendChild(stage);

    const applyZoom = () => {
      stage.style.transform = `scale(${zoom})`;
    };

    // Support pinch-to-zoom tactile (2 doigts) dans le plein écran diagramme
    let lbPinch = null;
    viewport.addEventListener("touchstart", (e) => {
      if (e.touches && e.touches.length === 2) {
        const [t1, t2] = e.touches;
        lbPinch = {
          dist: Math.hypot(t2.clientX - t1.clientX, t2.clientY - t1.clientY) || 1,
          startZoom: zoom,
        };
      }
    }, { passive: true });
    viewport.addEventListener("touchmove", (e) => {
      if (e.touches && e.touches.length === 2 && lbPinch) {
        e.preventDefault();
        const [t1, t2] = e.touches;
        const dist = Math.hypot(t2.clientX - t1.clientX, t2.clientY - t1.clientY) || 1;
        zoom = Math.min(3.2, Math.max(0.45, Number((lbPinch.startZoom * (dist / lbPinch.dist)).toFixed(2))));
        applyZoom();
      }
    }, { passive: false });
    viewport.addEventListener("touchend", () => { lbPinch = null; }, { passive: true });

    const btnOut = mkBtn("−", () => { zoom = Math.max(0.4, Number((zoom - 0.2).toFixed(2))); applyZoom(); });
    const btnReset = mkBtn("1:1", () => { zoom = 1; applyZoom(); });
    const btnIn = mkBtn("+", () => { zoom = Math.min(3, Number((zoom + 0.2).toFixed(2))); applyZoom(); });
    const btnClose = mkBtn("×", () => close());
    btnClose.setAttribute("aria-label", "Fermer l'aperçu");

    controls.append(btnOut, btnReset, btnIn, btnClose);
    bar.append(ttl, controls);
    panel.append(bar, viewport);
    backdrop.appendChild(panel);
    document.body.appendChild(backdrop);

    const onKey = (ev) => { if (ev.key === "Escape") close(); };
    function close() {
      document.removeEventListener("keydown", onKey);
      backdrop.remove();
    }
    document.addEventListener("keydown", onKey);
    backdrop.addEventListener("click", (ev) => { if (ev.target === backdrop) close(); });
  }

  function exportSvgAsPng(svgEl, filename) {
    if (!svgEl) return;
    const rect = svgEl.getBoundingClientRect();
    const vb = svgEl.viewBox?.baseVal;
    let bboxW = 0, bboxH = 0;
    try {
      if (typeof svgEl.getBBox === "function") {
        const bb = svgEl.getBBox();
        bboxW = bb.width || 0;
        bboxH = bb.height || 0;
      }
    } catch {}
    const w = Math.max(600, Math.round((vb && vb.width) || bboxW || rect.width || 800));
    const h = Math.max(320, Math.round((vb && vb.height) || bboxH || rect.height || 500));
    const clone = svgEl.cloneNode(true);
    clone.setAttribute("xmlns", "http://www.w3.org/2000/svg");
    clone.setAttribute("width", String(w));
    clone.setAttribute("height", String(h));
    clone.style.maxWidth = "none";

    const xml = new XMLSerializer().serializeToString(clone);
    const svgBlob = new Blob([xml], { type: "image/svg+xml;charset=utf-8" });
    const url = URL.createObjectURL(svgBlob);
    const img = new Image();
    img.onload = () => {
      const scale = 2;
      const canvas = document.createElement("canvas");
      canvas.width = w * scale;
      canvas.height = h * scale;
      const ctx = canvas.getContext("2d");
      ctx.fillStyle = themePalette().bg;
      ctx.fillRect(0, 0, canvas.width, canvas.height);
      ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
      URL.revokeObjectURL(url);
      downloadDataUrl(canvas.toDataURL("image/png"), filename || "diagramme_sekou.png");
    };
    img.onerror = () => URL.revokeObjectURL(url);
    img.src = url;
  }

  function createMermaidCard(rawCode, options = {}) {
    // Pour tout diagramme de cas d'utilisation UML (usecaseDiagram ou flowchart avec acteurs UML),
    // utilise directement le moteur natif UML 2.5 avec vrais bonshommes Stick Man !
    if (isUseCaseDiagram(rawCode)) {
      return createUseCaseCard(rawCode, options);
    }

    const cleanCode = sanitizeMermaidCode(rawCode);
    const title = options.titleOverride || detectMermaidTitle(cleanCode, rawCode);
    const subtitle = options.subtitle || "Mermaid · interactif";

    const card = document.createElement("div");
    card.className = "viz-card mermaid-card";

    const head = document.createElement("div");
    head.className = "viz-head";
    const titles = document.createElement("div");
    const hTitle = document.createElement("div");
    hTitle.className = "viz-title";
    hTitle.textContent = title;
    const hSub = document.createElement("div");
    hSub.className = "viz-subtitle";
    hSub.textContent = subtitle;
    titles.append(hTitle, hSub);

    const actions = document.createElement("div");
    actions.className = "viz-head-actions";

    const expandBtn = document.createElement("button");
    expandBtn.type = "button";
    expandBtn.className = "mermaid-act-pill";
    expandBtn.textContent = "Agrandir";
    expandBtn.hidden = true;

    const codeBtn = document.createElement("button");
    codeBtn.type = "button";
    codeBtn.className = "mermaid-act-pill";
    codeBtn.textContent = "Code";

    const svgBtn = document.createElement("button");
    svgBtn.type = "button";
    svgBtn.className = "mermaid-act-pill";
    svgBtn.textContent = "SVG";
    svgBtn.hidden = true;

    const pngBtn = document.createElement("button");
    pngBtn.type = "button";
    pngBtn.className = "mermaid-act-pill";
    pngBtn.textContent = "PNG";
    pngBtn.hidden = true;

    const drawioBtn = document.createElement("button");
    drawioBtn.type = "button";
    drawioBtn.className = "mermaid-act-pill";
    drawioBtn.textContent = "Draw.io";
    drawioBtn.title = "Télécharger au format .drawio éditable";
    drawioBtn.hidden = true;

    actions.append(expandBtn, codeBtn, svgBtn, pngBtn, drawioBtn);
    head.append(titles, actions);
    card.appendChild(head);

    const stage = document.createElement("div");
    stage.className = "mermaid-stage";
    stage.textContent = "Rendu du diagramme en cours…";
    card.appendChild(stage);

    const touchHint = document.createElement("div");
    touchHint.className = "diagram-touch-hint";
    touchHint.textContent = "Glisse ↔ pour parcourir · Appuie sur le diagramme pour zoomer";
    touchHint.hidden = true;
    card.appendChild(touchHint);

    const sourceBox = document.createElement("pre");
    sourceBox.className = "md-pre mermaid-source";
    sourceBox.hidden = true;
    const sourceCode = document.createElement("code");
    sourceCode.textContent = options.originalCode ? String(options.originalCode).trim() : cleanCode;
    sourceBox.appendChild(sourceCode);
    card.appendChild(sourceBox);

    codeBtn.addEventListener("click", () => {
      sourceBox.hidden = !sourceBox.hidden;
      codeBtn.textContent = sourceBox.hidden ? "Code" : "Masquer";
    });

    const showFallback = (reason) => {
      stage.textContent = "";
      stage.className = "mermaid-fallback";
      const msg = document.createElement("div");
      msg.className = "mermaid-fallback-msg";
      msg.textContent = reason || "Aperçu graphique indisponible ; le code source du diagramme reste consultable ci-dessous.";
      stage.appendChild(msg);
      sourceBox.hidden = false;
      codeBtn.hidden = true;
    };

    if (!cleanCode) {
      showFallback("Diagramme vide.");
      return card;
    }

    const renderId = `sekou-mermaid-${++mermaidSeq}-${Date.now()}`;
    const runRender = async () => {
      if (!ensureMermaidInitialized()) {
        showFallback("Moteur Mermaid indisponible hors-ligne : code source affiché.");
        return;
      }
      try {
        if (typeof window.mermaid.parse === "function") {
          await window.mermaid.parse(cleanCode);
        }
        const res = await window.mermaid.render(renderId, cleanCode);
        const svgMarkup = res && res.svg ? String(res.svg) : "";
        if (!svgMarkup || /Syntax error in text/i.test(svgMarkup)) {
          throw new Error("Syntaxe Mermaid invalide");
        }
        stage.textContent = "";
        stage.innerHTML = svgMarkup;
        const svgEl = stage.querySelector("svg");
        if (svgEl) {
          svgEl.style.maxWidth = "100%";
          svgEl.style.height = "auto";
          svgEl.removeAttribute("height");
          // Décode d'éventuelles entités &quot; résiduelles dans les textes SVG (classDiagram)
          if (typeof svgEl.querySelectorAll === "function") {
            svgEl.querySelectorAll("text, tspan").forEach((node) => {
              if (node.textContent && node.textContent.includes("&quot;")) {
                node.textContent = node.textContent.replace(/&quot;/g, "").trim();
              }
            });
          }
          // Recentre proprement chaque pilule de fond autour du texte des libellés de relations
          requestAnimationFrame(() => alignMermaidEdgeLabels(svgEl));
        }
        expandBtn.hidden = false;
        svgBtn.hidden = false;
        pngBtn.hidden = false;
        drawioBtn.hidden = false;
        touchHint.hidden = false;
        let mTapStart = null;
        stage.addEventListener("touchstart", (e) => {
          const t = e.touches && e.touches[0];
          mTapStart = t ? { x: t.clientX, y: t.clientY } : null;
        }, { passive: true });
        stage.addEventListener("touchend", (e) => {
          const t = e.changedTouches && e.changedTouches[0];
          if (!mTapStart || !t) return;
          if (Math.hypot(t.clientX - mTapStart.x, t.clientY - mTapStart.y) < 10) {
            openMermaidLightbox(stage.innerHTML, title);
          }
          mTapStart = null;
        }, { passive: true });
        expandBtn.addEventListener("click", () => openMermaidLightbox(stage.innerHTML, title));
        svgBtn.addEventListener("click", () => {
          const blob = new Blob([stage.innerHTML], { type: "image/svg+xml;charset=utf-8" });
          const u = URL.createObjectURL(blob);
          downloadDataUrl(u, "diagramme_sekou.svg");
          setTimeout(() => URL.revokeObjectURL(u), 1000);
        });
        pngBtn.addEventListener("click", () => exportSvgAsPng(stage.querySelector("svg"), "diagramme_sekou.png"));
        drawioBtn.addEventListener("click", () => exportMermaidAsDrawio(cleanCode, title, "diagramme_sekou.drawio"));
      } catch {
        // Nettoie d'éventuels conteneurs d'erreur injectés par Mermaid dans document.body
        const errNode = document.getElementById("d" + renderId) || document.getElementById(renderId);
        if (errNode) errNode.remove();
        showFallback("Syntaxe Mermaid non reconnue automatiquement. Consulte le code structuré ci-dessous :");
      }
    };

    runRender();
    return card;
  }

  async function encodeKrokiDeflate(sourceText) {
    if (typeof CompressionStream === "undefined" || typeof TextEncoder === "undefined") {
      return null;
    }
    const bytes = new TextEncoder().encode(String(sourceText || ""));
    const cs = new CompressionStream("deflate");
    const writer = cs.writable.getWriter();
    writer.write(bytes);
    writer.close();
    const compressed = new Uint8Array(await new Response(cs.readable).arrayBuffer());
    let bin = "";
    for (let i = 0; i < compressed.length; i++) {
      bin += String.fromCharCode(compressed[i]);
    }
    return btoa(bin).replace(/\+/g, "-").replace(/\//g, "_");
  }

  function createPlantUmlCard(rawCode) {
    const trimmed = String(rawCode || "").replace(/\r\n?/g, "\n").trim();
    // Pour un diagramme de cas d'utilisation PlantUML : rendu natif UML 2.5 avec vrais bonshommes Stick Man (instantané & hors-ligne)
    if (isUseCaseDiagram(trimmed)) {
      return createUseCaseCard(trimmed, {
        sourceLang: "plantuml",
        originalCode: trimmed,
        titleOverride: "Diagramme de cas d'utilisation UML",
        subtitle: "UML 2.5 · Stick Man natif",
      });
    }

    const card = document.createElement("div");
    card.className = "viz-card mermaid-card plantuml-card";

    const head = document.createElement("div");
    head.className = "viz-head";
    const titles = document.createElement("div");
    const hTitle = document.createElement("div");
    hTitle.className = "viz-title";
    hTitle.textContent = "Diagramme UML (PlantUML)";
    const hSub = document.createElement("div");
    hSub.className = "viz-subtitle";
    hSub.textContent = "PlantUML · documentation technique";
    titles.append(hTitle, hSub);

    const actions = document.createElement("div");
    actions.className = "viz-head-actions";

    const codeBtn = document.createElement("button");
    codeBtn.type = "button";
    codeBtn.className = "mermaid-act-pill";
    codeBtn.textContent = "Code";

    const copyBtn = document.createElement("button");
    copyBtn.type = "button";
    copyBtn.className = "mermaid-act-pill";
    copyBtn.textContent = "Copier";

    const svgBtn = document.createElement("button");
    svgBtn.type = "button";
    svgBtn.className = "mermaid-act-pill";
    svgBtn.textContent = "SVG";
    svgBtn.hidden = true;

    const pngBtn = document.createElement("button");
    pngBtn.type = "button";
    pngBtn.className = "mermaid-act-pill";
    pngBtn.textContent = "PNG";
    pngBtn.hidden = true;

    actions.append(codeBtn, copyBtn, svgBtn, pngBtn);
    head.append(titles, actions);
    card.appendChild(head);

    const stage = document.createElement("div");
    stage.className = "mermaid-stage";
    stage.textContent = "Rendu PlantUML en cours…";
    card.appendChild(stage);

    const sourceBox = document.createElement("pre");
    sourceBox.className = "md-pre mermaid-source";
    sourceBox.hidden = true;
    const sourceCode = document.createElement("code");
    sourceCode.textContent = trimmed;
    sourceBox.appendChild(sourceCode);
    card.appendChild(sourceBox);

    codeBtn.addEventListener("click", () => {
      sourceBox.hidden = !sourceBox.hidden;
      codeBtn.textContent = sourceBox.hidden ? "Code" : "Masquer";
    });
    copyBtn.addEventListener("click", async () => {
      try {
        await navigator.clipboard.writeText(trimmed);
        copyBtn.textContent = "Copié ✓";
        setTimeout(() => { copyBtn.textContent = "Copier"; }, 1600);
      } catch {}
    });

    const showFallback = (reason) => {
      stage.textContent = "";
      stage.className = "mermaid-fallback";
      const msg = document.createElement("div");
      msg.className = "mermaid-fallback-msg";
      msg.textContent = reason || "Aperçu PlantUML indisponible ; le code source PlantUML reste consultable ci-dessous.";
      stage.appendChild(msg);
      sourceBox.hidden = false;
      codeBtn.hidden = true;
    };

    const fullUml = /@startuml/i.test(trimmed) ? trimmed : `@startuml\n${trimmed}\n@enduml`;
    (async () => {
      try {
        if (typeof fetch !== "function") throw new Error("offline");
        const encoded = await encodeKrokiDeflate(fullUml);
        if (!encoded) throw new Error("no deflate");
        const ctrl = typeof AbortController !== "undefined" ? new AbortController() : null;
        const timer = ctrl ? setTimeout(() => ctrl.abort(), 7000) : null;
        const resp = await fetch(`https://kroki.io/plantuml/svg/${encoded}`, {
          method: "GET",
          signal: ctrl ? ctrl.signal : undefined,
        });
        if (timer) clearTimeout(timer);
        if (!resp.ok) throw new Error("http " + resp.status);
        const svgText = await resp.text();
        if (!svgText || !svgText.includes("<svg")) throw new Error("invalid svg");

        // Rendu isolé via data-URI dans <img> : aucun script SVG externe ne peut s'exécuter
        const bytes = new TextEncoder().encode(svgText);
        let bin = "";
        const chunk = 0x8000;
        for (let i = 0; i < bytes.length; i += chunk) {
          bin += String.fromCharCode(...bytes.subarray(i, i + chunk));
        }
        const dataUri = `data:image/svg+xml;base64,${btoa(bin)}`;

        stage.textContent = "";
        const img = document.createElement("img");
        img.className = "plantuml-svg-img";
        img.src = dataUri;
        img.alt = "Diagramme PlantUML";
        stage.appendChild(img);

        svgBtn.hidden = false;
        pngBtn.hidden = false;
        svgBtn.addEventListener("click", () => {
          const blob = new Blob([svgText], { type: "image/svg+xml;charset=utf-8" });
          const u = URL.createObjectURL(blob);
          downloadDataUrl(u, "diagramme_plantuml_sekou.svg");
          setTimeout(() => URL.revokeObjectURL(u), 1000);
        });
        pngBtn.addEventListener("click", () => {
          const tmp = new Image();
          tmp.onload = () => {
            const w = Math.max(600, tmp.naturalWidth || 800);
            const h = Math.max(320, tmp.naturalHeight || 500);
            const canvas = document.createElement("canvas");
            canvas.width = w * 2;
            canvas.height = h * 2;
            const ctx = canvas.getContext("2d");
            ctx.fillStyle = themePalette().bg;
            ctx.fillRect(0, 0, canvas.width, canvas.height);
            ctx.drawImage(tmp, 0, 0, canvas.width, canvas.height);
            downloadDataUrl(canvas.toDataURL("image/png"), "diagramme_plantuml_sekou.png");
          };
          tmp.src = dataUri;
        });
      } catch {
        showFallback("Rendu PlantUML hors-ligne : copie ou colle le code ci-dessous dans PlantUML / VS Code.");
      }
    })();

    return card;
  }

  // ===== 5. Carte image générée (PNG / JPEG / SVG exportable en PNG) =====
  function createImageCard(imgObj, onEditRequest) {
    const card = document.createElement("div");
    card.className = "gen-image-card";

    const dataUri = `data:${imgObj.mime};base64,${imgObj.data}`;
    const img = document.createElement("img");
    img.className = "gen-image-el";
    img.src = dataUri;
    img.alt = imgObj.prompt || "Image générée par Sekou";
    card.appendChild(img);

    const overlay = document.createElement("div");
    overlay.className = "gen-image-overlay";

    if (typeof onEditRequest === "function") {
      const editPill = document.createElement("button");
      editPill.type = "button";
      editPill.className = "gen-img-pill";
      editPill.textContent = "Modifier";
      editPill.addEventListener("click", () => onEditRequest(imgObj));
      overlay.appendChild(editPill);
    }

    const dlBtn = document.createElement("button");
    dlBtn.type = "button";
    dlBtn.className = "gen-img-dl";
    dlBtn.title = "Télécharger l'image (PNG)";
    dlBtn.innerHTML = '<svg viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>';
    dlBtn.addEventListener("click", () => {
      if (imgObj.mime === "image/svg+xml") {
        // Conversion client SVG -> PNG haute définition 1600x1000
        const tmp = new Image();
        tmp.onload = () => {
          const canvas = document.createElement("canvas");
          canvas.width = 1600;
          canvas.height = 1000;
          const ctx = canvas.getContext("2d");
          ctx.drawImage(tmp, 0, 0, 1600, 1000);
          downloadDataUrl(canvas.toDataURL("image/png"), "image_sekou.png");
        };
        tmp.src = dataUri;
      } else {
        downloadDataUrl(dataUri, imgObj.name || "image_sekou.png");
      }
    });
    overlay.appendChild(dlBtn);
    card.appendChild(overlay);
    return card;
  }

  // ===== 6. Widget Quiz & Flashcards Interactifs (Plugin Quiz & Flashcards) =====
  function createQuizCard(spec) {
    const title = String(spec?.title || "Quiz interactif Sekou");
    const rawQs = Array.isArray(spec?.questions) ? spec.questions : [];
    const questions = rawQs
      .filter((q) => q && typeof q.question === "string" && Array.isArray(q.options) && q.options.length >= 2)
      .map((q) => ({
        question: String(q.question).trim(),
        options: q.options.map((o) => String(o)),
        answer: Math.max(0, Math.min(q.options.length - 1, Number(q.answer) || 0)),
        explanation: String(q.explanation || "").trim(),
      }));

    const card = document.createElement("div");
    card.className = "viz-card quiz-card";

    if (!questions.length) {
      card.textContent = "Quiz vide ou invalide.";
      return card;
    }

    let mode = spec?.mode === "flashcards" ? "flashcards" : "quiz";
    const answers = new Map();
    let fcIndex = 0;
    let fcFlipped = false;

    const head = document.createElement("div");
    head.className = "viz-head";
    const titles = document.createElement("div");
    const hTitle = document.createElement("div");
    hTitle.className = "viz-title";
    hTitle.textContent = title;
    const hSub = document.createElement("div");
    hSub.className = "viz-subtitle";
    titles.append(hTitle, hSub);

    const actions = document.createElement("div");
    actions.className = "viz-head-actions";
    const modeBtn = document.createElement("button");
    modeBtn.type = "button";
    modeBtn.className = "mermaid-act-pill";
    const resetBtn = document.createElement("button");
    resetBtn.type = "button";
    resetBtn.className = "mermaid-act-pill";
    resetBtn.textContent = "Recommencer";
    actions.append(modeBtn, resetBtn);
    head.append(titles, actions);
    card.appendChild(head);

    const body = document.createElement("div");
    body.className = "quiz-body";
    card.appendChild(body);

    const updateHeader = () => {
      modeBtn.textContent = mode === "quiz" ? "Mode Flashcards" : "Mode QCM";
      if (mode === "quiz") {
        let correct = 0;
        answers.forEach((chosen, idx) => {
          if (questions[idx] && chosen === questions[idx].answer) correct++;
        });
        hSub.textContent = `QCM interactif · ${questions.length} question(s) · Score : ${correct}/${answers.size}`;
      } else {
        hSub.textContent = `Flashcards · Carte ${fcIndex + 1} / ${questions.length} (appuie pour retourner)`;
      }
    };

    const renderBody = () => {
      updateHeader();
      body.textContent = "";

      if (mode === "flashcards") {
        const cur = questions[fcIndex];
        const fc = document.createElement("button");
        fc.type = "button";
        fc.className = `flashcard-box${fcFlipped ? " flipped" : ""}`;
        const sideLbl = document.createElement("div");
        sideLbl.className = "flashcard-side";
        sideLbl.textContent = fcFlipped ? "RÉPONSE" : "QUESTION";
        const content = document.createElement("div");
        content.className = "flashcard-content";
        content.textContent = fcFlipped
          ? `${cur.options[cur.answer]}${cur.explanation ? "\n\n" + cur.explanation : ""}`
          : cur.question;
        fc.append(sideLbl, content);
        fc.addEventListener("click", () => {
          fcFlipped = !fcFlipped;
          renderBody();
        });

        const nav = document.createElement("div");
        nav.className = "flashcard-nav";
        const prevBtn = document.createElement("button");
        prevBtn.type = "button";
        prevBtn.className = "btn-mini";
        prevBtn.textContent = "← Précédente";
        prevBtn.disabled = fcIndex === 0;
        prevBtn.addEventListener("click", () => { fcIndex = Math.max(0, fcIndex - 1); fcFlipped = false; renderBody(); });

        const nextBtn = document.createElement("button");
        nextBtn.type = "button";
        nextBtn.className = "btn-primary-mini";
        nextBtn.textContent = "Suivante →";
        nextBtn.disabled = fcIndex >= questions.length - 1;
        nextBtn.addEventListener("click", () => { fcIndex = Math.min(questions.length - 1, fcIndex + 1); fcFlipped = false; renderBody(); });

        nav.append(prevBtn, nextBtn);
        body.append(fc, nav);
        return;
      }

      questions.forEach((q, qIdx) => {
        const qBox = document.createElement("div");
        qBox.className = "quiz-q-box";
        const qTitle = document.createElement("div");
        qTitle.className = "quiz-q-title";
        qTitle.textContent = `${qIdx + 1}. ${q.question}`;
        qBox.appendChild(qTitle);

        const optsWrap = document.createElement("div");
        optsWrap.className = "quiz-opts";
        const chosen = answers.has(qIdx) ? answers.get(qIdx) : null;

        q.options.forEach((optText, oIdx) => {
          const btn = document.createElement("button");
          btn.type = "button";
          btn.className = "quiz-opt";
          btn.textContent = `${String.fromCharCode(65 + oIdx)}. ${optText}`;
          if (chosen !== null) {
            btn.disabled = true;
            if (oIdx === q.answer) btn.classList.add("correct");
            else if (oIdx === chosen) btn.classList.add("wrong");
          } else {
            btn.addEventListener("click", () => {
              answers.set(qIdx, oIdx);
              renderBody();
            });
          }
          optsWrap.appendChild(btn);
        });
        qBox.appendChild(optsWrap);

        if (chosen !== null && q.explanation) {
          const exp = document.createElement("div");
          exp.className = `quiz-exp ${chosen === q.answer ? "ok" : "ko"}`;
          exp.textContent = (chosen === q.answer ? "✓ Exact ! " : "✗ Correction : ") + q.explanation;
          qBox.appendChild(exp);
        }
        body.appendChild(qBox);
      });
    };

    modeBtn.addEventListener("click", () => {
      mode = mode === "quiz" ? "flashcards" : "quiz";
      fcFlipped = false;
      renderBody();
    });
    resetBtn.addEventListener("click", () => {
      answers.clear();
      fcIndex = 0;
      fcFlipped = false;
      renderBody();
    });

    renderBody();
    return card;
  }

  // ===== 7. Moteur natif de Schémas d'Électronique Numérique (style Multisim / IEEE) =====
  let circuitSeq = 0;

  function normalizeCircuitCompType(rawType, idHint = "") {
    const t = String(rawType || "").trim().toUpperCase().replace(/[^A-Z0-9]+/g, "_").replace(/^_+|_+$/g, "");
    const idU = String(idHint || "").trim().toUpperCase();

    // 1. Bascules (tolère JK_FLIPFLOP, JK_FLIP_FLOP, FLIP_FLOP_JK, BASCULE_JK, 74LS73, 74LS76, etc.)
    if (/(?:^|_)JK(?:$|_|FF|FLIP|BASCULE)/.test(t) || /(?:FLIP|FF|BASCULE).*JK/.test(t) || /^74\w*(?:73|76|107|112)$/.test(t)) return "JK_FF";
    if (/(?:^|_)D_?(?:FF|FLIP)/.test(t) || /(?:FLIP|FF|BASCULE).*_D(?:$|_)/.test(t) || t === "D" || t === "BASCULE_D" || /^74\w*(?:74|175)$/.test(t)) return "D_FF";
    if (/(?:^|_)T_?(?:FF|FLIP)/.test(t) || /(?:FLIP|FF|BASCULE).*_T(?:$|_)/.test(t) || t === "T" || t === "BASCULE_T") return "T_FF";
    if (/(?:^|_)(?:SR|RS)(?:$|_|FF|FLIP|LATCH)/.test(t) || /(?:FLIP|FF|BASCULE|LATCH).*(?:SR|RS)/.test(t)) return "SR_FF";
    if (t === "FLIP_FLOP" || t === "FLIPFLOP" || t === "FF" || t === "BASCULE") {
      if (/^JK/.test(idU)) return "JK_FF";
      if (/^(?:SR|RS)/.test(idU)) return "SR_FF";
      if (/^T\d/.test(idU)) return "T_FF";
      return "D_FF";
    }

    // 2. Portes logiques (ordre important : XNOR/XOR/NAND/NOR avant AND/OR/NOT)
    if (t.includes("XNOR") || t.includes("NXOR") || t.includes("ENOR")) return "XNOR";
    if (t.includes("XOR") || t.includes("OU_EXCLUSIF")) return "XOR";
    if (t.includes("NAND") || t === "NON_ET" || /^74\w*00$/.test(t)) return "NAND";
    if (t.includes("NOR") || t === "NON_OU" || /^74\w*02$/.test(t)) return "NOR";
    if (t === "NOT" || t === "INV" || t.includes("INVERT") || t === "NON" || t === "PORTE_NON" || /^74\w*04$/.test(t)) return "NOT";
    if (t === "AND" || /^AND\d*$/.test(t) || t.includes("_AND") || t.startsWith("AND_") || t === "ET" || t === "PORTE_ET" || /^74\w*08$/.test(t)) return "AND";
    if (t === "OR" || /^OR\d*$/.test(t) || t.includes("_OR") || t.startsWith("OR_") || t === "OU" || t === "PORTE_OU" || /^74\w*32$/.test(t)) return "OR";

    // 3. Sources, sondes, afficheur 7 segments
    if (t.includes("CLOCK") || t === "CLK" || t.includes("HORLOGE") || t.includes("PULSE") || t.includes("OSC")) return "CLOCK";
    if (t.includes("PROBE") || t.includes("LED") || t.includes("LAMP") || t.includes("SONDE") || t === "OUTPUT" || t === "OUT" || t.includes("LIGHT")) return "PROBE";
    if (t.includes("DCD") || t.includes("7SEG") || t.includes("SEG7") || t.includes("SEVEN_SEG") || t === "HEX" || t.includes("DISPLAY") || t.includes("AFFICHEUR")) return "DCD_HEX";
    if (t === "VCC" || t === "VDD" || t === "HIGH" || t === "LOGIC_1" || t === "ONE" || t === "1" || t === "5V") return "VCC";
    if (t === "GND" || t === "VSS" || t === "LOW" || t === "LOGIC_0" || t === "ZERO" || t === "0" || t === "GROUND" || t === "MASSE") return "GND";
    if (t === "INPUT" || t === "IN" || t.includes("SWITCH") || t.includes("ENTREE") || t.includes("BUTTON")) return "INPUT";

    // 4. Dernier secours par l'ID si le type était inconnu (ex: id="JK0" -> JK_FF)
    if (/^JK\d*$/.test(idU)) return "JK_FF";
    if (/^DFF\d*$|^D_?FF\d*$/.test(idU)) return "D_FF";
    if (/^TFF\d*$|^T_?FF\d*$/.test(idU)) return "T_FF";
    if (/^(?:SR|RS)_?FF\d*$/.test(idU)) return "SR_FF";
    if (/^CLK\d*$|^CLOCK\d*$/.test(idU)) return "CLOCK";

    return t || "D_FF";
  }

  function normalizeCircuitPin(compType, rawPin) {
    const p = String(rawPin || "").trim().toUpperCase().replace(/\s+/g, "");
    if (["D_FF", "JK_FF", "T_FF", "SR_FF"].includes(compType)) {
      if (p === "~Q" || p === "QBAR" || p === "Q_BAR" || p === "QN" || p === "NOTQ" || p === "NOT_Q" || p === "Q_NOT" || p === "/Q" || p === "!Q" || p === "Q'" || p === "Q_N" || p === "OUT_N") return "~Q";
      if (p === "Q" || p === "OUT" || p === "OUTPUT" || /^Q[0-9A-D]$/.test(p)) return "Q";
      if (p === "CLK" || p === "CLOCK" || p === "CP" || p === "H" || p === "CK" || p === "C" || p === "HORLOGE" || p === "~CLK" || p === "/CLK") return "CLK";
      if (p === "SET" || p === "~SET" || p === "/SET" || p === "PRE" || p === "~PRE" || p === "/PRE" || p === "PR" || p === "PRESET" || p === "S_BAR" || p === "SD") return "SET";
      if (p === "RESET" || p === "~RESET" || p === "/RESET" || p === "RST" || p === "~RST" || p === "/RST" || p === "CLR" || p === "~CLR" || p === "/CLR" || p === "CLEAR" || p === "CLR_N" || p === "CLRBAR" || p === "R_BAR" || p === "RAZ" || p === "MR" || p === "AR") return "RESET";
      if (compType === "D_FF" && (p === "D" || p === "IN" || p === "DATA" || p === "A")) return "D";
      if (compType === "JK_FF" && (p === "J" || p === "K")) return p;
      if (compType === "T_FF" && (p === "T" || p === "IN" || p === "TOGGLE")) return "T";
      if (compType === "SR_FF" && (p === "S" || p === "R")) return p;
      return p;
    }
    if (["NOT", "AND", "NAND", "OR", "NOR", "XOR", "XNOR"].includes(compType)) {
      if (p === "Y" || p === "OUT" || p === "OUTPUT" || p === "Q" || p === "Z" || p === "S" || p === "SORTIE" || p === "F") return "Y";
      if (p === "A" || p === "IN1" || p === "IN_1" || p === "I1" || p === "E1" || p === "1" || p === "INPUT1" || p === "INPUT_1") return "A";
      if (p === "B" || p === "IN2" || p === "IN_2" || p === "I2" || p === "E2" || p === "2" || p === "INPUT2" || p === "INPUT_2") return "B";
      if (p === "C" || p === "IN3" || p === "IN_3" || p === "I3" || p === "E3" || p === "3" || p === "INPUT3" || p === "INPUT_3") return "C";
      if (p === "D" || p === "IN4" || p === "IN_4" || p === "I4" || p === "E4" || p === "4" || p === "INPUT4" || p === "INPUT_4") return "D";
      if (p === "IN" || p === "INPUT" || p === "") return "__AUTO_IN__";
      return "A";
    }
    if (compType === "CLOCK" || compType === "VCC" || compType === "GND" || compType === "INPUT") return "OUT";
    if (compType === "PROBE") return "IN";
    if (compType === "DCD_HEX") {
      if (p === "D3" || p === "MSB" || p === "B3" || p === "3" || p === "D" || p === "IN3" || p === "Q3") return "D3";
      if (p === "D2" || p === "B2" || p === "2" || p === "C" || p === "IN2" || p === "Q2") return "D2";
      if (p === "D1" || p === "B1" || p === "1" || p === "B" || p === "IN1" || p === "Q1") return "D1";
      if (p === "D0" || p === "LSB" || p === "B0" || p === "0" || p === "A" || p === "IN0" || p === "Q0") return "D0";
      return "D0";
    }
    return p;
  }

  function renderSevenSegmentSvg(cx, cy, valStr) {
    const ch = String(valStr ?? "0").trim().toUpperCase().charAt(0) || "0";
    // Segments : a(top), b(tr), c(br), d(bot), e(bl), f(tl), g(mid)
    const map = {
      "0": "abcdef", "1": "bc", "2": "abged", "3": "abgcd", "4": "fgbc",
      "5": "afgcd", "6": "afgecd", "7": "abc", "8": "abcdefg", "9": "abfgcd",
      "A": "abcefg", "B": "fgecd", "C": "afed", "D": "bgecd", "E": "afged", "F": "afge",
    };
    const active = map[ch] || "abcdef";
    const on = "#ef4444";
    const off = "#271418";
    const segs = [
      ["a", cx - 12, cy - 26, 24, 4.2],
      ["b", cx + 11, cy - 22, 4.2, 20],
      ["c", cx + 11, cy + 2, 4.2, 20],
      ["d", cx - 12, cy + 22, 24, 4.2],
      ["e", cx - 15.2, cy + 2, 4.2, 20],
      ["f", cx - 15.2, cy - 22, 4.2, 20],
      ["g", cx - 12, cy - 2, 24, 4.2],
    ];
    return segs
      .map(([k, x, y, w, h]) => `<rect x="${x.toFixed(1)}" y="${y.toFixed(1)}" width="${w}" height="${h}" rx="1.6" fill="${active.includes(k) ? on : off}" />`)
      .join("");
  }

  function normalizeCircuitEndpoint(endpoint, fallbackPin) {
    if (!endpoint) return null;
    if (typeof endpoint === "string") {
      const s = endpoint.trim();
      if (!s) return null;
      const sepIdx = s.indexOf(".") !== -1 ? s.indexOf(".") : s.indexOf(":");
      if (sepIdx !== -1) {
        return { id: s.slice(0, sepIdx).trim(), pin: s.slice(sepIdx + 1).trim() || fallbackPin || "" };
      }
      return { id: s, pin: String(fallbackPin || "").trim() };
    }
    if (typeof endpoint === "object") {
      const id = String(endpoint.id || endpoint.component || endpoint.node || endpoint.ref || "").trim();
      const pin = String(endpoint.pin || endpoint.port || endpoint.terminal || fallbackPin || "").trim();
      return id ? { id, pin } : null;
    }
    return null;
  }

  function normalizeCircuitSpec(rawSpec) {
    let s = rawSpec && typeof rawSpec === "object" ? rawSpec : {};
    if (!Array.isArray(s.components)) {
      if (s.circuit && typeof s.circuit === "object") s = s.circuit;
      else if (s.schematic && typeof s.schematic === "object") s = s.schematic;
      else if (s.diagram && typeof s.diagram === "object") s = s.diagram;
    }

    const title = String(s.title || s.name || s.circuit_name || s.label || "Schéma d'électronique numérique").trim();

    // Extraction tolérante des composants (components / nodes / elements / parts / groupes séparés)
    const rawItems = [];
    const primaryList = s.components || s.nodes || s.elements || s.parts || s.chips || s.ics || s.devices;
    if (Array.isArray(primaryList)) {
      rawItems.push(...primaryList);
    } else if (primaryList && typeof primaryList === "object") {
      Object.entries(primaryList).forEach(([k, v]) => {
        if (v && typeof v === "object") rawItems.push({ id: v.id || k, ...v });
      });
    }

    const groupedAliases = [
      [s.clocks || s.sources, "CLOCK"],
      [s.inputs, "INPUT"],
      [s.flip_flops || s.flipFlops || s.bascules, "JK_FF"],
      [s.gates || s.portes, "NAND"],
      [s.probes || s.leds || s.outputs, "PROBE"],
      [s.displays, "DCD_HEX"],
    ];
    for (const [grp, defaultType] of groupedAliases) {
      if (Array.isArray(grp)) {
        grp.forEach((item) => {
          if (item && typeof item === "object") rawItems.push({ type: defaultType, ...item });
        });
      }
    }

    // Normalisation de chaque composant
    let seqId = 1;
    const normComps = [];
    for (const rc of rawItems) {
      if (!rc || typeof rc !== "object") continue;
      const id = String(rc.id || rc.ref || rc.designator || rc.name || `U${seqId++}`).trim();
      const rawType = String(rc.type || rc.component || rc.kind || rc.gate || rc.model || rc.subtype || "").trim();
      const pos = rc.position || rc.pos || {};
      const xRaw = rc.x ?? pos.x ?? rc.col ?? rc.column;
      const yRaw = rc.y ?? pos.y ?? rc.row;
      const gx = Number(xRaw);
      const gy = Number(yRaw);
      normComps.push({
        id,
        type: normalizeCircuitCompType(rawType, id),
        rawType,
        type_label: String(rc.type_label || "").trim(),
        label: rc.label !== undefined ? String(rc.label) : (rc.text !== undefined ? String(rc.text) : ""),
        value: rc.value !== undefined ? String(rc.value) : "0",
        active: Boolean(rc.active || rc.on || rc.state === 1 || rc.state === true),
        x: Number.isFinite(gx) ? gx : NaN,
        y: Number.isFinite(gy) ? gy : NaN,
      });
    }

    // Si le LLM a fourni des coordonnées en pixels (ex: x=200, y=150), on les quantifie proprement en grille 1..N
    const finiteXs = normComps.map((c) => c.x).filter(Number.isFinite);
    const finiteYs = normComps.map((c) => c.y).filter(Number.isFinite);
    const quantizeAxis = (vals, tol = 28) => {
      const sorted = [...vals].sort((a, b) => a - b);
      const buckets = [];
      for (const v of sorted) {
        if (!buckets.length || Math.abs(v - buckets[buckets.length - 1]) > tol) {
          buckets.push(v);
        }
      }
      return (v) => {
        let bestIdx = 0;
        let bestDist = Infinity;
        buckets.forEach((b, idx) => {
          const d = Math.abs(v - b);
          if (d < bestDist) {
            bestDist = d;
            bestIdx = idx;
          }
        });
        return bestIdx + 1;
      };
    };
    if (finiteXs.length && Math.max(...finiteXs) > 16) {
      const mapX = quantizeAxis(finiteXs);
      normComps.forEach((c) => {
        if (Number.isFinite(c.x)) c.x = mapX(c.x);
      });
    }
    if (finiteYs.length && Math.max(...finiteYs) > 12) {
      const mapY = quantizeAxis(finiteYs);
      normComps.forEach((c) => {
        if (Number.isFinite(c.y)) c.y = mapY(c.y);
      });
    }

    // Auto-placement propre + anti-collision si x/y manquent ou se chevauchent
    const occupied = new Set();
    let autoRowCol = { 1: 2, 2: 1, 3: 1 };
    for (const c of normComps) {
      if (!Number.isFinite(c.y) || c.y <= 0) {
        if (c.type === "PROBE" || c.type === "DCD_HEX") c.y = 1;
        else if (c.type === "CLOCK" || c.type === "VCC" || c.type === "GND") c.y = 3;
        else c.y = 2;
      }
      if (!Number.isFinite(c.x) || c.x <= 0) {
        const rowKey = Math.round(c.y);
        c.x = autoRowCol[rowKey] || 1;
        autoRowCol[rowKey] = c.x + 1;
      }
      while (occupied.has(`${Math.round(c.x * 2)},${Math.round(c.y * 2)}`)) {
        c.x += 1;
      }
      occupied.add(`${Math.round(c.x * 2)},${Math.round(c.y * 2)}`);
    }

    // Extraction tolérante des fils (wires / connections / edges / links / netlist + fan-out array)
    const rawWires = Array.isArray(s.wires) ? s.wires
      : (Array.isArray(s.connections) ? s.connections
        : (Array.isArray(s.edges) ? s.edges
          : (Array.isArray(s.links) ? s.links
            : (Array.isArray(s.netlist) ? s.netlist
              : (Array.isArray(s.cables) ? s.cables : [])))));

    const normWires = [];
    for (const rw of rawWires) {
      if (!rw || typeof rw !== "object") continue;
      const fromRaw = rw.from ?? rw.source ?? rw.src ?? rw.start;
      const toRaw = rw.to ?? rw.target ?? rw.dst ?? rw.end;
      const fromPin = rw.from_pin ?? rw.fromPin ?? rw.source_pin ?? rw.sourcePin ?? rw.src_pin ?? "";
      const toPin = rw.to_pin ?? rw.toPin ?? rw.target_pin ?? rw.targetPin ?? rw.dst_pin ?? "";
      const fromEp = normalizeCircuitEndpoint(fromRaw, fromPin);
      if (!fromEp) continue;

      const targets = Array.isArray(toRaw) ? toRaw : [toRaw];
      for (const tgt of targets) {
        const toEp = normalizeCircuitEndpoint(tgt, toPin);
        if (!toEp) continue;
        normWires.push({
          from: fromEp.pin ? `${fromEp.id}.${fromEp.pin}` : fromEp.id,
          to: toEp.pin ? `${toEp.id}.${toEp.pin}` : toEp.id,
          label: String(rw.label || ""),
        });
      }
    }

    return { title, components: normComps, wires: normWires };
  }

  function renderDigitalCircuitSvg(spec) {
    const normalized = normalizeCircuitSpec(spec);
    const rawComps = normalized.components;
    const rawWires = normalized.wires;

    // 1. Indexation des composants normalisés (exact + insensible à la casse)
    const comps = new Map();
    const compsLower = new Map();
    const compList = [];
    for (const rc of rawComps) {
      const c = {
        id: rc.id,
        type: rc.type,
        displayType: rc.type_label || (rc.type === "SR_FF" && /RS/i.test(String(rc.rawType || "")) ? "RS_FF" : rc.type),
        label: rc.label,
        value: rc.value,
        active: rc.active,
        gx: rc.x,
        gy: rc.y,
        usedPins: new Set(),
        pins: {},
      };
      comps.set(c.id, c);
      compsLower.set(c.id.toLowerCase(), c);
      compList.push(c);
    }

    const findComp = (id) => {
      const k = String(id || "").trim();
      return comps.get(k) || compsLower.get(k.toLowerCase()) || null;
    };

    // Normalise les fils et repère les broches réellement câblées (auto-attribue A/B/C/D sur portes si broche générique IN)
    const gateAutoIdx = new Map();
    const gatePinOrder = ["A", "B", "C", "D"];
    const wires = [];
    for (const rw of rawWires) {
      if (!rw || !rw.from || !rw.to) continue;
      const [fId, fPinRaw] = String(rw.from).split(".");
      const [tId, tPinRaw] = String(rw.to).split(".");
      const fc = findComp(fId);
      const tc = findComp(tId);
      if (!fc || !tc) continue;
      let fPin = normalizeCircuitPin(fc.type, fPinRaw || "OUT");
      let tPin = normalizeCircuitPin(tc.type, tPinRaw || "IN");
      if (fPin === "__AUTO_IN__") fPin = "Y";
      if (tPin === "__AUTO_IN__") {
        const curIdx = gateAutoIdx.get(tc.id) || 0;
        tPin = gatePinOrder[Math.min(curIdx, gatePinOrder.length - 1)];
        gateAutoIdx.set(tc.id, curIdx + 1);
      }
      fc.usedPins.add(fPin);
      tc.usedPins.add(tPin);
      wires.push({ fromId: fc.id, fromPin: fPin, toId: tc.id, toPin: tPin, label: String(rw.label || "") });
    }

    // Coordonnées pixels sur la grille Multisim (avec marges haut/bas généreuses pour ne jamais couper un rail)
    const minGx = compList.length ? Math.min(...compList.map((c) => c.gx)) : 1;
    const minGy = compList.length ? Math.min(...compList.map((c) => c.gy)) : 1;
    const maxGx = compList.length ? Math.max(...compList.map((c) => c.gx)) : 4;
    const maxGy = compList.length ? Math.max(...compList.map((c) => c.gy)) : 3;

    const colStep = 168;
    const rowStep = 152;
    const padLeft = 104;
    const ffOnTopRow = compList.some((c) => ["D_FF", "JK_FF", "T_FF", "SR_FF"].includes(c.type) && c.gy === minGy);
    const padTop = ffOnTopRow ? 116 : 82;

    const gridToX = (gx) => padLeft + (gx - minGx) * colStep;
    const gridToY = (gy) => padTop + (gy - minGy) * rowStep;

    const svgW = Math.max(560, padLeft + (maxGx - minGx) * colStep + 140);
    const bottomWireAllowance = Math.max(96, Math.min(180, wires.length * 7 + 58));
    const svgH = Math.max(320, padTop + (maxGy - minGy) * rowStep + bottomWireAllowance);

    // Pré-calcul des coordonnées + détection des sondes horizontales (logigrammes combinatoires avec sortie S à droite)
    for (const c of compList) {
      c.cx = gridToX(c.gx);
      c.cy = gridToY(c.gy);
      c.probeSide = "down";
    }
    for (const w of wires) {
      const fc = comps.get(w.fromId);
      const tc = comps.get(w.toId);
      if (fc && tc && tc.type === "PROBE" && fc.cx < tc.cx - 40 && Math.abs(fc.cy - tc.cy) <= 60) {
        tc.probeSide = "left";
      }
    }

    // 2. Calcul exact des coordonnées de broches + rendu des symboles Multisim/IEEE
    const compSvg = [];
    const ink = "#111827";
    const mono = "ui-monospace, SFMono-Regular, Consolas, monospace";
    const sans = "system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif";

    for (const c of compList) {
      const cx = c.cx;
      const cy = c.cy;

      if (["D_FF", "JK_FF", "T_FF", "SR_FF"].includes(c.type)) {
        const isSR = c.type === "SR_FF";
        const hasSrClk = isSR && c.usedPins.has("CLK");
        const hasSrSetRst = isSR && (c.usedPins.has("SET") || c.usedPins.has("RESET"));
        const w = 78;
        const h = isSR && !hasSrClk && !hasSrSetRst ? 68 : 92;
        const x0 = cx - w / 2;
        const y0 = cy - h / 2;
        const stub = 18;
        c.bbox = { x0, y0, x1: x0 + w, y1: y0 + h };

        compSvg.push(`<rect x="${x0}" y="${y0}" width="${w}" height="${h}" fill="#ffffff" stroke="${ink}" stroke-width="1.5" />`);
        // Identifiant U1 en haut à droite + type D_FF / JK_FF / T_FF / SR_FF en bas à droite
        compSvg.push(`<text x="${x0 + w + 4}" y="${y0 - 4}" font-family="${sans}" font-size="12" font-weight="700" fill="${ink}">${escapeXmlAttr(c.id)}</text>`);
        compSvg.push(`<text x="${x0 + w + 4}" y="${y0 + h + 13}" font-family="${mono}" font-size="11" font-weight="600" fill="#334155">${escapeXmlAttr(c.displayType)}</text>`);

        // Broches SET / RESET (toujours sur D/JK/T, optionnel sur SR)
        if (!isSR || hasSrSetRst) {
          c.pins.SET = { x: cx, y: y0 - stub, dir: "up" };
          c.pins.RESET = { x: cx, y: y0 + h + stub, dir: "down" };
          compSvg.push(`<line x1="${cx}" y1="${y0}" x2="${cx}" y2="${y0 - stub}" stroke="${ink}" stroke-width="1.3" />`);
          compSvg.push(`<line x1="${cx}" y1="${y0 + h}" x2="${cx}" y2="${y0 + h + stub}" stroke="${ink}" stroke-width="1.3" />`);
          compSvg.push(`<text x="${cx}" y="${y0 + 13}" text-anchor="middle" font-family="${mono}" font-size="9.5" fill="${ink}">SET</text>`);
          compSvg.push(`<text x="${cx}" y="${y0 + h - 6}" text-anchor="middle" font-family="${mono}" font-size="9.5" fill="${ink}">RESET</text>`);
        }

        // Broches de sortie Q et ~Q (avec bulle d'inversion o)
        const qY = cy - 16;
        const qnY = cy + 16;
        c.pins.Q = { x: x0 + w + stub, y: qY, dir: "right" };
        c.pins["~Q"] = { x: x0 + w + stub, y: qnY, dir: "right" };
        compSvg.push(`<line x1="${x0 + w}" y1="${qY}" x2="${x0 + w + stub}" y2="${qY}" stroke="${ink}" stroke-width="1.3" />`);
        compSvg.push(`<circle cx="${x0 + w + 3.5}" cy="${qnY}" r="3.5" fill="#ffffff" stroke="${ink}" stroke-width="1.3" />`);
        compSvg.push(`<line x1="${x0 + w + 7}" y1="${qnY}" x2="${x0 + w + stub}" y2="${qnY}" stroke="${ink}" stroke-width="1.3" />`);
        compSvg.push(`<text x="${x0 + w - 7}" y="${qY + 3.5}" text-anchor="end" font-family="${mono}" font-size="10.5" fill="${ink}">Q</text>`);
        compSvg.push(`<text x="${x0 + w - 7}" y="${qnY + 3.5}" text-anchor="end" font-family="${mono}" font-size="10.5" fill="${ink}">~Q</text>`);

        // Broches d'entrée à gauche selon le type de bascule
        const drawLeftPin = (pinName, py, isClk = false) => {
          c.pins[pinName] = { x: x0 - stub, y: py, dir: "left" };
          compSvg.push(`<line x1="${x0 - stub}" y1="${py}" x2="${x0}" y2="${py}" stroke="${ink}" stroke-width="1.3" />`);
          if (isClk) {
            compSvg.push(`<polyline points="${x0},${py - 5} ${x0 + 7},${py} ${x0},${py + 5}" fill="none" stroke="${ink}" stroke-width="1.3" />`);
            compSvg.push(`<text x="${x0 + 10}" y="${py + 3.5}" font-family="${mono}" font-size="10" fill="${ink}">CLK</text>`);
          } else {
            compSvg.push(`<text x="${x0 + 7}" y="${py + 3.5}" font-family="${mono}" font-size="10.5" fill="${ink}">${pinName}</text>`);
          }
        };

        if (c.type === "D_FF") {
          drawLeftPin("D", cy - 16, false);
          drawLeftPin("CLK", cy + 16, true);
        } else if (c.type === "T_FF") {
          drawLeftPin("T", cy - 16, false);
          drawLeftPin("CLK", cy + 16, true);
        } else if (c.type === "JK_FF") {
          drawLeftPin("J", cy - 22, false);
          drawLeftPin("CLK", cy, true);
          drawLeftPin("K", cy + 22, false);
        } else {
          if (hasSrClk) {
            drawLeftPin("S", cy - 22, false);
            drawLeftPin("CLK", cy, true);
            drawLeftPin("R", cy + 22, false);
          } else {
            drawLeftPin("S", cy - 16, false);
            drawLeftPin("R", cy + 16, false);
          }
        }
      } else if (c.type === "NOT") {
        c.bbox = { x0: cx - 22, y0: cy - 16, x1: cx + 22, y1: cy + 16 };
        c.pins.A = { x: cx - 34, y: cy, dir: "left" };
        c.pins.Y = { x: cx + 34, y: cy, dir: "right" };
        compSvg.push(`<line x1="${cx - 34}" y1="${cy}" x2="${cx - 18}" y2="${cy}" stroke="${ink}" stroke-width="1.4" />`);
        compSvg.push(`<polygon points="${cx - 18},${cy - 14} ${cx + 12},${cy} ${cx - 18},${cy + 14}" fill="#ffffff" stroke="${ink}" stroke-width="1.5" stroke-linejoin="round" />`);
        compSvg.push(`<circle cx="${cx + 15.8}" cy="${cy}" r="3.6" fill="#ffffff" stroke="${ink}" stroke-width="1.4" />`);
        compSvg.push(`<line x1="${cx + 19.4}" y1="${cy}" x2="${cx + 34}" y2="${cy}" stroke="${ink}" stroke-width="1.4" />`);
        compSvg.push(`<text x="${cx}" y="${cy - 20}" text-anchor="middle" font-family="${sans}" font-size="11.5" font-weight="700" fill="${ink}">${escapeXmlAttr(c.id)}</text>`);
        compSvg.push(`<text x="${cx}" y="${cy + 27}" text-anchor="middle" font-family="${mono}" font-size="10.5" font-weight="600" fill="#334155">NOT</text>`);
      } else if (["AND", "NAND", "OR", "NOR", "XOR", "XNOR"].includes(c.type)) {
        const hasBubble = c.type === "NAND" || c.type === "NOR" || c.type === "XNOR";
        const isOrFamily = c.type === "OR" || c.type === "NOR" || c.type === "XOR" || c.type === "XNOR";
        const isXor = c.type === "XOR" || c.type === "XNOR";
        const hasC = c.usedPins.has("C");
        const hasD = c.usedPins.has("D");
        const inPins = hasD ? ["A", "B", "C", "D"] : (hasC ? ["A", "B", "C"] : ["A", "B"]);
        const inYs = inPins.length === 2
          ? [cy - 10, cy + 10]
          : (inPins.length === 3 ? [cy - 12, cy, cy + 12] : [cy - 14, cy - 5, cy + 5, cy + 14]);

        c.bbox = { x0: cx - 26, y0: cy - 20, x1: cx + 28, y1: cy + 20 };
        inPins.forEach((pn, idx) => {
          const py = inYs[idx];
          c.pins[pn] = { x: cx - 38, y: py, dir: "left" };
          const xEnd = isOrFamily ? (cx - 17) : (cx - 20);
          compSvg.push(`<line x1="${cx - 38}" y1="${py}" x2="${xEnd}" y2="${py}" stroke="${ink}" stroke-width="1.4" />`);
        });

        if (isOrFamily) {
          compSvg.push(`<path d="M ${cx - 22} ${cy - 18} Q ${cx - 11} ${cy} ${cx - 22} ${cy + 18} L ${cx - 3} ${cy + 18} Q ${cx + 15} ${cy + 18} ${cx + 22} ${cy} Q ${cx + 15} ${cy - 18} ${cx - 3} ${cy - 18} Z" fill="#ffffff" stroke="${ink}" stroke-width="1.5" stroke-linejoin="round" />`);
          if (isXor) {
            compSvg.push(`<path d="M ${cx - 27} ${cy - 18} Q ${cx - 16} ${cy} ${cx - 27} ${cy + 18}" fill="none" stroke="${ink}" stroke-width="1.5" stroke-linecap="round" />`);
          }
        } else {
          compSvg.push(`<path d="M ${cx - 20} ${cy - 18} L ${cx - 1} ${cy - 18} A 18 18 0 0 1 ${cx - 1} ${cy + 18} L ${cx - 20} ${cy + 18} Z" fill="#ffffff" stroke="${ink}" stroke-width="1.5" stroke-linejoin="round" />`);
        }

        const outStart = isOrFamily ? (cx + 22) : (cx + 17);
        if (hasBubble) {
          compSvg.push(`<circle cx="${outStart + 3.8}" cy="${cy}" r="3.6" fill="#ffffff" stroke="${ink}" stroke-width="1.4" />`);
          compSvg.push(`<line x1="${outStart + 7.4}" y1="${cy}" x2="${cx + 38}" y2="${cy}" stroke="${ink}" stroke-width="1.4" />`);
        } else {
          compSvg.push(`<line x1="${outStart}" y1="${cy}" x2="${cx + 38}" y2="${cy}" stroke="${ink}" stroke-width="1.4" />`);
        }
        c.pins.Y = { x: cx + 38, y: cy, dir: "right" };
        compSvg.push(`<text x="${cx}" y="${cy - 24}" text-anchor="middle" font-family="${sans}" font-size="11.5" font-weight="700" fill="${ink}">${escapeXmlAttr(c.id)}</text>`);
        compSvg.push(`<text x="${cx}" y="${cy + 31}" text-anchor="middle" font-family="${mono}" font-size="10.5" font-weight="600" fill="#334155">${escapeXmlAttr(c.type + (inPins.length > 1 ? String(inPins.length) : ""))}</text>`);
      } else if (c.type === "CLOCK") {
        c.bbox = { x0: cx - 18, y0: cy - 12, x1: cx + 18, y1: cy + 12 };
        c.pins.OUT = { x: cx + 32, y: cy, dir: "right" };
        compSvg.push(`<rect x="${cx - 18}" y="${cy - 12}" width="36" height="24" rx="2" fill="#ffffff" stroke="${ink}" stroke-width="1.5" />`);
        compSvg.push(`<polyline points="${cx - 13},${cy + 5} ${cx - 13},${cy - 5} ${cx - 5},${cy - 5} ${cx - 5},${cy + 5} ${cx + 3},${cy + 5} ${cx + 3},${cy - 5} ${cx + 11},${cy - 5} ${cx + 11},${cy + 5}" fill="none" stroke="${ink}" stroke-width="1.4" />`);
        compSvg.push(`<line x1="${cx + 18}" y1="${cy}" x2="${cx + 32}" y2="${cy}" stroke="${ink}" stroke-width="1.4" />`);
        compSvg.push(`<text x="${cx}" y="${cy - 17}" text-anchor="middle" font-family="${sans}" font-size="11.5" font-weight="700" fill="${ink}">${escapeXmlAttr(c.id)}</text>`);
        compSvg.push(`<text x="${cx}" y="${cy + 26}" text-anchor="middle" font-family="${sans}" font-size="11" font-weight="600" fill="#334155">${escapeXmlAttr(c.label || "1 Hz")}</text>`);
      } else if (c.type === "PROBE") {
        const isLeftPin = c.probeSide === "left";
        c.bbox = { x0: cx - 14, y0: cy - 14, x1: cx + 14, y1: cy + 14 };
        c.pins.IN = isLeftPin ? { x: cx - 26, y: cy, dir: "left" } : { x: cx, y: cy + 26, dir: "down" };
        if (c.active) {
          // Rayons lumineux rouges style sonde allumée Multisim (X1 / S)
          const skipDeg = isLeftPin ? 180 : 90;
          const rays = [0, 45, 90, 135, 180, 225, 270, 315];
          rays.forEach((deg) => {
            if (deg === skipDeg) return;
            const rad = (deg * Math.PI) / 180;
            const r1 = 12, r2 = 19;
            compSvg.push(`<line x1="${(cx + Math.cos(rad) * r1).toFixed(1)}" y1="${(cy + Math.sin(rad) * r1).toFixed(1)}" x2="${(cx + Math.cos(rad) * r2).toFixed(1)}" y2="${(cy + Math.sin(rad) * r2).toFixed(1)}" stroke="#ef4444" stroke-width="1.4" stroke-linecap="round" />`);
          });
          compSvg.push(`<circle cx="${cx}" cy="${cy}" r="10" fill="#ef4444" stroke="#b91c1c" stroke-width="1.5" />`);
        } else {
          compSvg.push(`<circle cx="${cx}" cy="${cy}" r="10" fill="#ffffff" stroke="${ink}" stroke-width="1.5" />`);
        }
        if (isLeftPin) {
          compSvg.push(`<line x1="${cx - 26}" y1="${cy}" x2="${cx - 10}" y2="${cy}" stroke="${ink}" stroke-width="1.4" />`);
        } else {
          compSvg.push(`<line x1="${cx}" y1="${cy + 10}" x2="${cx}" y2="${cy + 26}" stroke="${ink}" stroke-width="1.4" />`);
        }
        compSvg.push(`<text x="${cx}" y="${cy - 17}" text-anchor="middle" font-family="${sans}" font-size="12" font-weight="700" fill="${ink}">${escapeXmlAttr(c.id)}</text>`);
        if (c.label && c.label !== c.id) {
          compSvg.push(`<text x="${cx + 16}" y="${cy + 4}" font-family="${sans}" font-size="11" font-weight="600" fill="#334155">${escapeXmlAttr(c.label)}</text>`);
        }
      } else if (c.type === "DCD_HEX") {
        const w = 66, h = 84;
        const x0 = cx - w / 2, y0 = cy - h / 2;
        c.bbox = { x0, y0, x1: x0 + w, y1: y0 + h };
        compSvg.push(`<rect x="${x0}" y="${y0}" width="${w}" height="${h}" rx="3" fill="#09090b" stroke="#94a3b8" stroke-width="2.5" />`);
        compSvg.push(renderSevenSegmentSvg(cx, cy, c.value));
        const pinXs = [cx - 21, cx - 7, cx + 7, cx + 21];
        ["D3", "D2", "D1", "D0"].forEach((pn, idx) => {
          const px = pinXs[idx];
          c.pins[pn] = { x: px, y: y0 + h + 18, dir: "down" };
          compSvg.push(`<line x1="${px}" y1="${y0 + h}" x2="${px}" y2="${y0 + h + 18}" stroke="${ink}" stroke-width="1.4" />`);
        });
        compSvg.push(`<text x="${cx}" y="${y0 - 8}" text-anchor="middle" font-family="${sans}" font-size="12" font-weight="700" fill="${ink}">${escapeXmlAttr(c.id)}</text>`);
        compSvg.push(`<text x="${x0 + w + 6}" y="${cy + 4}" font-family="${mono}" font-size="11" font-weight="600" fill="#334155">DCD_HEX</text>`);
      } else {
        // VCC / GND / INPUT (largeur dynamique pour ne jamais tronquer un nom d'entrée)
        const txt = c.type === "VCC" ? (c.label || "+5V (1)") : (c.type === "GND" ? (c.label || "GND (0)") : (c.label || c.id));
        const bw = Math.max(44, Math.min(96, txt.length * 7.2 + 18));
        const half = bw / 2;
        c.bbox = { x0: cx - half, y0: cy - 12, x1: cx + half, y1: cy + 12 };
        c.pins.OUT = { x: cx + half + 10, y: cy, dir: "right" };
        compSvg.push(`<rect x="${(cx - half).toFixed(1)}" y="${cy - 12}" width="${bw.toFixed(1)}" height="24" rx="5" fill="#f8fafc" stroke="${ink}" stroke-width="1.4" />`);
        compSvg.push(`<text x="${cx}" y="${cy + 4}" text-anchor="middle" font-family="${mono}" font-size="10.5" font-weight="700" fill="${ink}">${escapeXmlAttr(txt)}</text>`);
        compSvg.push(`<line x1="${(cx + half).toFixed(1)}" y1="${cy}" x2="${(cx + half + 10).toFixed(1)}" y2="${cy}" stroke="${ink}" stroke-width="1.4" />`);
      }
    }

    // 3. Routage orthogonal Manhattan rouge (style Multisim) avec rails dédiés sans collision
    const wireSvg = [];
    const wireColor = "#dc2626";
    const junctionPoints = new Map();
    const recordPoint = (x, y) => {
      const k = `${Math.round(x)},${Math.round(y)}`;
      junctionPoints.set(k, { x, y, count: (junctionPoints.get(k)?.count || 0) + 1 });
    };

    const drawPoly = (pts) => {
      const str = pts.map((p) => `${p[0].toFixed(1)},${p[1].toFixed(1)}`).join(" ");
      wireSvg.push(`<polyline points="${str}" fill="none" stroke="${wireColor}" stroke-width="1.65" stroke-linejoin="round" stroke-linecap="round" />`);
    };

    // Calcule les limites verticales de la rangée principale de bascules pour placer les couloirs haut/bas proprement
    const ffComps = compList.filter((c) => ["D_FF", "JK_FF", "T_FF", "SR_FF"].includes(c.type));
    const mainRowY = ffComps.length ? ffComps[0].cy : gridToY(2);
    const upperLaneBase = mainRowY - 68;
    const lowerLaneBase = mainRowY + 72;

    let upperTrackIdx = 0;
    let lowerTrackIdx = 0;

    // Groupe les fils partant d'une même horloge OU d'une même source RESET/SET multi-cibles en bus propres avec nœuds de jonction
    const clkBySource = new Map();
    const resetBusBySource = new Map();
    const otherWires = [];
    for (const w of wires) {
      const fc = comps.get(w.fromId);
      if (fc?.type === "CLOCK" && w.toPin === "CLK") {
        if (!clkBySource.has(w.fromId)) clkBySource.set(w.fromId, []);
        clkBySource.get(w.fromId).push(w);
      } else if (w.toPin === "RESET") {
        const k = `${w.fromId}.${w.fromPin}`;
        if (!resetBusBySource.has(k)) resetBusBySource.set(k, []);
        resetBusBySource.get(k).push(w);
      } else {
        otherWires.push(w);
      }
    }

    const clampY = (y) => Math.max(16, Math.min(svgH - 16, y));
    const resolveOutPin = (c, pinName) => c?.pins[pinName] || c?.pins.Q || c?.pins.Y || c?.pins.OUT || Object.values(c?.pins || {})[0] || null;
    const resolveInPin = (c, pinName) => c?.pins[pinName] || c?.pins.CLK || c?.pins.D || c?.pins.J || c?.pins.A || c?.pins.IN || Object.values(c?.pins || {})[0] || null;

    // 3A. Bus d'horloge (ligne horizontale rouge continue + montées/descentes vers chaque CLK)
    for (const [clkId, clkWires] of clkBySource.entries()) {
      const clkComp = comps.get(clkId);
      const srcPin = clkComp?.pins.OUT;
      if (!srcPin) continue;
      const busY = srcPin.y;
      const targets = clkWires
        .map((w) => ({ w, p: resolveInPin(comps.get(w.toId), w.toPin) }))
        .filter((t) => Boolean(t.p))
        .sort((a, b) => a.p.x - b.p.x);
      if (!targets.length) continue;

      const maxTx = Math.max(...targets.map((t) => t.p.x - 10));
      drawPoly([[srcPin.x, busY], [maxTx, busY]]);
      targets.forEach((t, idx) => {
        const tapX = t.p.x - 10;
        drawPoly([[tapX, busY], [tapX, t.p.y], [t.p.x, t.p.y]]);
        if (idx < targets.length - 1) {
          recordPoint(tapX, busY);
          recordPoint(tapX, busY); // garantit le point de jonction rouge au T
        }
      });
    }

    // 3A-bis. Bus RESET (ex: porte NAND/AND -> tous les CLR/RESET des bascules)
    for (const [, rWires] of resetBusBySource.entries()) {
      const first = rWires[0];
      const fc = comps.get(first.fromId);
      const p1 = resolveOutPin(fc, first.fromPin);
      const targets = rWires
        .map((w) => ({ w, p: resolveInPin(comps.get(w.toId), w.toPin) }))
        .filter((t) => Boolean(t.p))
        .sort((a, b) => a.p.x - b.p.x);
      if (!p1 || !targets.length) continue;

      const busY = clampY(Math.max(...targets.map((t) => t.p.y + 12), lowerLaneBase + (lowerTrackIdx++) * 12));
      const exitX = p1.x + 12;
      const minX = Math.min(exitX, targets[0].p.x);
      const maxX = Math.max(exitX, targets[targets.length - 1].p.x);
      drawPoly([[p1.x, p1.y], [exitX, p1.y], [exitX, busY]]);
      drawPoly([[minX, busY], [maxX, busY]]);
      if (exitX > minX && exitX < maxX) {
        recordPoint(exitX, busY);
        recordPoint(exitX, busY);
      }
      targets.forEach((t) => {
        drawPoly([[t.p.x, busY], [t.p.x, t.p.y]]);
        if (targets.length > 1 && t.p.x > minX && t.p.x < maxX) {
          recordPoint(t.p.x, busY);
          recordPoint(t.p.x, busY);
        }
      });
    }

    // 3B. Autres connexions (étage-à-étage, sondes, logigrammes combinatoires, boucles de rétroaction, bus DCD_HEX)
    const colLaneCounter = new Map();
    for (const w of otherWires) {
      const fc = comps.get(w.fromId);
      const tc = comps.get(w.toId);
      const p1 = resolveOutPin(fc, w.fromPin);
      const p2 = resolveInPin(tc, w.toPin);
      if (!p1 || !p2) continue;

      recordPoint(p1.x, p1.y);
      recordPoint(p2.x, p2.y);

      // Cas 1 : sonde PROBE (horizontale à droite d'une porte OU verticale au-dessus d'une bascule)
      if (tc.type === "PROBE") {
        if (tc.probeSide === "left" && p2.x > p1.x + 2) {
          if (Math.abs(p1.y - p2.y) <= 2) {
            drawPoly([[p1.x, p1.y], [p2.x, p2.y]]);
          } else {
            const midX = (p1.x + p2.x) / 2;
            drawPoly([[p1.x, p1.y], [midX, p1.y], [midX, p2.y], [p2.x, p2.y]]);
          }
          continue;
        }
        const tapX = p1.x + 12;
        if (Math.abs(p2.x - tapX) < 60) {
          drawPoly([[p1.x, p1.y], [p2.x, p1.y], [p2.x, p2.y]]);
          recordPoint(p2.x, p1.y);
        } else {
          const laneY = clampY(upperLaneBase - (upperTrackIdx++) * 10);
          drawPoly([[p1.x, p1.y], [tapX, p1.y], [tapX, laneY], [p2.x, laneY], [p2.x, p2.y]]);
        }
        continue;
      }

      // Cas 2 : liaison vers l'afficheur 7 segments DCD_HEX (routage propre par couloir bas ou haut sans couper les bascules)
      if (tc.type === "DCD_HEX") {
        const tapX = p1.x + 10 + (lowerTrackIdx % 2) * 5;
        const laneY = clampY(lowerLaneBase + (lowerTrackIdx++) * 12);
        drawPoly([[p1.x, p1.y], [tapX, p1.y], [tapX, laneY], [p2.x, laneY], [p2.x, p2.y]]);
        recordPoint(tapX, p1.y);
        continue;
      }

      // Cas 3 : entrée verticale SET
      if (w.toPin === "SET") {
        const laneY = clampY(Math.min(p2.y - 10, upperLaneBase - (upperTrackIdx++) * 10));
        const exitX = p1.x + 10;
        drawPoly([[p1.x, p1.y], [exitX, p1.y], [exitX, laneY], [p2.x, laneY], [p2.x, p2.y]]);
        continue;
      }

      // Cas 4 : connexion directe gauche -> droite entre colonnes voisines (même multi-lignes pour logigrammes combinatoires !)
      if (p2.x > p1.x + 4 && Math.abs(tc.gx - fc.gx) <= 1.25) {
        if (Math.abs(p1.y - p2.y) <= 2) {
          drawPoly([[p1.x, p1.y], [p2.x, p2.y]]);
        } else {
          const colKey = `${Math.round(fc.gx)}->${Math.round(tc.gx)}`;
          const idx = colLaneCounter.get(colKey) || 0;
          colLaneCounter.set(colKey, idx + 1);
          const span = Math.max(12, p2.x - p1.x);
          const offset = ((idx % 5) - 2) * Math.min(7, span / 8);
          const midX = Math.max(p1.x + 8, Math.min(p2.x - 8, (p1.x + p2.x) / 2 + offset));
          drawPoly([[p1.x, p1.y], [midX, p1.y], [midX, p2.y], [p2.x, p2.y]]);
        }
        continue;
      }

      // Cas 4-bis : logigramme combinatoire sans obstacle sur la ligne directe gauche -> droite sautant 1+ colonne
      if (p2.x > p1.x + 4) {
        const minY = Math.min(p1.y, p2.y) - 22;
        const maxY = Math.max(p1.y, p2.y) + 22;
        const blocked = compList.some((o) => o.id !== fc.id && o.id !== tc.id && o.bbox
          && o.cx > p1.x + 12 && o.cx < p2.x - 12 && o.cy >= minY && o.cy <= maxY);
        if (!blocked) {
          const colKey = `skip-${Math.round(tc.gx)}`;
          const idx = colLaneCounter.get(colKey) || 0;
          colLaneCounter.set(colKey, idx + 1);
          const turnX = Math.max(p1.x + 14, p2.x - 24 - (idx % 4) * 8);
          drawPoly([[p1.x, p1.y], [turnX, p1.y], [turnX, p2.y], [p2.x, p2.y]]);
          continue;
        }
      }

      // Cas 5 : boucle de rétroaction droite -> gauche (ex: U4.Q -> U5.A) via couloir supérieur ou inférieur dégagé
      if (p2.x <= p1.x + 4) {
        const useLower = p2.y > mainRowY + 40;
        const laneY = useLower
          ? clampY(lowerLaneBase + (lowerTrackIdx++) * 11)
          : clampY(upperLaneBase - (upperTrackIdx++) * 11);
        const exitX = p1.x + 12;
        const entryX = p2.x - 14;
        drawPoly([[p1.x, p1.y], [exitX, p1.y], [exitX, laneY], [entryX, laneY], [entryX, p2.y], [p2.x, p2.y]]);
        continue;
      }

      // Cas 6 : connexion longue gauche -> droite sautant des composants -> couloir bas ou haut dégagé
      const laneY = (p1.y >= mainRowY || p2.y > mainRowY + 40)
        ? clampY(lowerLaneBase + (lowerTrackIdx++) * 11)
        : clampY(upperLaneBase - (upperTrackIdx++) * 11);
      const exitX = p1.x + 12;
      const entryX = p2.x - 12;
      drawPoly([[p1.x, p1.y], [exitX, p1.y], [exitX, laneY], [entryX, laneY], [entryX, p2.y], [p2.x, p2.y]]);
    }

    // Points de jonction rouges aux embranchements (>= 2 fils)
    const dotSvg = [];
    for (const pt of junctionPoints.values()) {
      if (pt.count >= 2) {
        dotSvg.push(`<circle cx="${pt.x.toFixed(1)}" cy="${pt.y.toFixed(1)}" r="2.9" fill="${wireColor}" />`);
      }
    }

    const patId = `sekou-cgrid-${++circuitSeq}`;
    const titleSafe = escapeXmlAttr(String(spec?.title || "Schéma numérique"));
    return [
      `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${svgW} ${svgH}" width="${svgW}" height="${svgH}" role="img" aria-label="${titleSafe}" class="circuit-svg">`,
      `<defs><pattern id="${patId}" width="12" height="12" patternUnits="userSpaceOnUse"><circle cx="2" cy="2" r="0.85" fill="#94a3b8" opacity="0.7" /></pattern></defs>`,
      `<rect x="0" y="0" width="${svgW}" height="${svgH}" rx="8" fill="#ffffff" />`,
      `<rect x="0" y="0" width="${svgW}" height="${svgH}" rx="8" fill="url(#${patId})" />`,
      ...compSvg,
      ...wireSvg,
      ...dotSvg,
      "</svg>",
    ].join("");
  }

  function createDigitalCircuitCard(spec) {
    const normalized = normalizeCircuitSpec(spec);
    const title = normalized.title || "Schéma d'électronique numérique";
    const hasComponents = normalized.components.length > 0;
    const svgMarkup = hasComponents ? renderDigitalCircuitSvg(normalized) : "";
    const jsonSource = JSON.stringify(spec, null, 2);

    const card = document.createElement("div");
    card.className = "viz-card mermaid-card circuit-card";

    const head = document.createElement("div");
    head.className = "viz-head";
    const titles = document.createElement("div");
    const hTitle = document.createElement("div");
    hTitle.className = "viz-title";
    hTitle.textContent = title;
    const hSub = document.createElement("div");
    hSub.className = "viz-subtitle";
    hSub.textContent = hasComponents
      ? `Électronique Numérique · ${normalized.components.length} composants · ${normalized.wires.length} connexions`
      : "Électronique Numérique · Schéma Multisim / IEEE";
    titles.append(hTitle, hSub);

    const actions = document.createElement("div");
    actions.className = "viz-head-actions";
    const expandBtn = document.createElement("button");
    expandBtn.type = "button";
    expandBtn.className = "mermaid-act-pill";
    expandBtn.textContent = "Agrandir";

    const codeBtn = document.createElement("button");
    codeBtn.type = "button";
    codeBtn.className = "mermaid-act-pill";
    codeBtn.textContent = "Netlist";

    const svgBtn = document.createElement("button");
    svgBtn.type = "button";
    svgBtn.className = "mermaid-act-pill";
    svgBtn.textContent = "SVG";

    const pngBtn = document.createElement("button");
    pngBtn.type = "button";
    pngBtn.className = "mermaid-act-pill";
    pngBtn.textContent = "PNG";

    if (hasComponents) {
      actions.append(expandBtn, codeBtn, svgBtn, pngBtn);
    } else {
      actions.append(codeBtn);
    }
    head.append(titles, actions);
    card.appendChild(head);

    const stage = document.createElement("div");
    stage.className = "mermaid-stage circuit-stage";
    if (hasComponents) {
      stage.innerHTML = svgMarkup;
    } else {
      const fb = document.createElement("div");
      fb.className = "mermaid-fallback";
      fb.textContent = "Aucun composant exploitable n'a été fourni dans ce schéma. Clique sur « Netlist » pour inspecter les données ou demande à Sekou de régénérer le schéma.";
      stage.appendChild(fb);
    }
    card.appendChild(stage);

    const touchHint = document.createElement("div");
    touchHint.className = "diagram-touch-hint";
    touchHint.textContent = "Glisse ↔ pour parcourir · Appuie sur le schéma pour zoomer";
    if (hasComponents) card.appendChild(touchHint);

    let tapStart = null;
    stage.addEventListener("touchstart", (e) => {
      const t = e.touches && e.touches[0];
      tapStart = t ? { x: t.clientX, y: t.clientY } : null;
    }, { passive: true });
    stage.addEventListener("touchend", (e) => {
      const t = e.changedTouches && e.changedTouches[0];
      if (!tapStart || !t) return;
      if (Math.hypot(t.clientX - tapStart.x, t.clientY - tapStart.y) < 10) {
        openMermaidLightbox(stage.innerHTML, title);
      }
      tapStart = null;
    }, { passive: true });

    const sourceBox = document.createElement("pre");
    sourceBox.className = "md-pre mermaid-source";
    sourceBox.hidden = true;
    const sourceCode = document.createElement("code");
    sourceCode.textContent = jsonSource;
    sourceBox.appendChild(sourceCode);
    card.appendChild(sourceBox);

    codeBtn.addEventListener("click", () => {
      sourceBox.hidden = !sourceBox.hidden;
      codeBtn.textContent = sourceBox.hidden ? "Netlist" : "Masquer";
    });
    expandBtn.addEventListener("click", () => openMermaidLightbox(stage.innerHTML, title));
    svgBtn.addEventListener("click", () => {
      const blob = new Blob([stage.innerHTML], { type: "image/svg+xml;charset=utf-8" });
      const u = URL.createObjectURL(blob);
      downloadDataUrl(u, "schema_numerique_sekou.svg");
      setTimeout(() => URL.revokeObjectURL(u), 1000);
    });
    pngBtn.addEventListener("click", () => exportSvgAsPng(stage.querySelector("svg"), "schema_numerique_sekou.png"));

    return card;
  }

  // ===== MOTEUR GRAPHIQUE NATIF CISCO PACKET TRACER (Topologies Réseaux & CLI IOS) =====
  let ptSeq = 0;

  function normalizePtDeviceType(rawType, idHint = "", modelHint = "") {
    const t = String(rawType || "").trim().toUpperCase().replace(/[^A-Z0-9]+/g, "_").replace(/^_+|_+$/g, "");
    const m = String(modelHint || "").trim().toUpperCase();
    const idU = String(idHint || "").trim().toUpperCase();
    const combined = `${t} ${m}`;

    if (/(?:L3|LAYER_?3|MULTILAYER|MLS|3560|3650|3750|3850|9300)/.test(combined)) return "L3_SWITCH";
    if (/(?:FIREWALL|ASA|FORTI|PFSENSE|FW|SECURITY)/.test(combined)) return "FIREWALL";
    if (/(?:ROUTER|ROUTEUR|ISR|2911|2901|1941|1841|2811|4321|4331|GATEWAY|GW)/.test(combined)) return "ROUTER";
    if (/(?:SWITCH|COMMUTATEUR|2960|2950|CATALYST)/.test(combined)) return "SWITCH";
    if (/(?:CLOUD|INTERNET|ISP|WAN|FAI)/.test(combined)) return "CLOUD";
    if (/(?:^|_)(?:AP|WAP|WIFI|WI_FI|WIRELESS|ACCESS_POINT|WLC|BORNE)/.test(combined)) return "AP";
    if (/(?:SERVER|SERVEUR|DHCP|DNS|WEB|HTTP|MAIL|FTP|SYSLOG|RADIUS|TFTP|NTP)/.test(combined)) return "SERVER";
    if (/(?:LAPTOP|PORTABLE|NOTEBOOK)/.test(combined)) return "LAPTOP";
    if (/(?:PHONE|VOIP|IP_PHONE|TELEPHONE|7960)/.test(combined)) return "PHONE";
    if (/(?:PRINTER|IMPRIMANTE)/.test(combined)) return "PRINTER";
    if (/(?:HUB|CONCENTRATEUR)/.test(combined)) return "HUB";
    if (/(?:PC|HOST|CLIENT|WORKSTATION|POSTE|ORDINATEUR|END_DEVICE|TERMINAL)/.test(combined)) return "PC";

    // Secours par préfixe d'identifiant (R1, SW1, MLS1, ASA1, SRV1, PC0, AP1, CLOUD)
    if (/^(?:MLS|L3|SWL3)/.test(idU)) return "L3_SWITCH";
    if (/^(?:FW|ASA)/.test(idU)) return "FIREWALL";
    if (/^R\d+$|^RT\d*$|^ROUTER/.test(idU)) return "ROUTER";
    if (/^SW\d*$|^S\d+$|^SWITCH/.test(idU)) return "SWITCH";
    if (/^(?:ISP|WAN|CLOUD|INT)/.test(idU)) return "CLOUD";
    if (/^(?:AP|WIFI|WAP)\d*$/.test(idU)) return "AP";
    if (/^(?:SRV|SERV|DNS|DHCP|WEB|FTP)/.test(idU)) return "SERVER";
    if (/^(?:LAP|NB|PORT)\d*/.test(idU)) return "LAPTOP";
    if (/^(?:PH|VOIP|TEL)\d*/.test(idU)) return "PHONE";
    if (/^(?:PRN|PRT)\d*/.test(idU)) return "PRINTER";
    return "PC";
  }

  function normalizePtCableType(rawCable) {
    const c = String(rawCable || "").trim().toLowerCase().replace(/[\s-]+/g, "_");
    if (c.includes("serial") || c.includes("dce") || c.includes("dte") || c.includes("wan") || c.includes("s0")) return "serial";
    if (c.includes("cross") || c.includes("crois")) return "crossover";
    if (c.includes("fiber") || c.includes("fibre") || c.includes("optic") || c.includes("sfp")) return "fiber";
    if (c.includes("console") || c.includes("rs232") || c.includes("rollover")) return "console";
    if (c.includes("wire") || c.includes("wifi") || c.includes("wi_fi") || c.includes("sans_fil") || c.includes("radio")) return "wireless";
    return "straight";
  }

  function normalizePtStatus(rawStatus) {
    const s = String(rawStatus || "up").trim().toLowerCase();
    if (s === "down" || s === "off" || s === "red" || s === "shutdown" || s === "err") return "down";
    if (s === "stp" || s === "orange" || s === "amber" || s === "blocking" || s === "listening" || s === "learning") return "stp";
    return "up";
  }

  function normalizeNetworkSpec(rawSpec) {
    let s = rawSpec && typeof rawSpec === "object" ? rawSpec : {};
    if (!Array.isArray(s.devices)) {
      if (s.topology && typeof s.topology === "object") s = s.topology;
      else if (s.network && typeof s.network === "object") s = s.network;
    }

    const title = String(s.title || s.name || s.topology_name || "Topologie Cisco Packet Tracer").trim();

    // Extraction tolérante des équipements
    const rawDevs = [];
    const primaryList = s.devices || s.nodes || s.equipments || s.hosts || s.components;
    if (Array.isArray(primaryList)) {
      rawDevs.push(...primaryList);
    } else if (primaryList && typeof primaryList === "object") {
      Object.entries(primaryList).forEach(([k, v]) => {
        if (v && typeof v === "object") rawDevs.push({ id: v.id || k, ...v });
      });
    }

    const groupedAliases = [
      [s.clouds, "CLOUD"],
      [s.firewalls, "FIREWALL"],
      [s.routers, "ROUTER"],
      [s.switches, "SWITCH"],
      [s.servers, "SERVER"],
      [s.pcs || s.clients || s.endpoints, "PC"],
      [s.access_points || s.aps, "AP"],
    ];
    for (const [grp, defType] of groupedAliases) {
      if (Array.isArray(grp)) {
        grp.forEach((item) => {
          if (item && typeof item === "object") rawDevs.push({ type: defType, ...item });
        });
      }
    }

    let seqId = 1;
    const devices = [];
    for (const rd of rawDevs) {
      if (!rd || typeof rd !== "object") continue;
      const id = String(rd.id || rd.hostname || rd.name || `DEV${seqId++}`).trim();
      const model = String(rd.model || rd.hardware || "").trim();
      const rawType = String(rd.type || rd.device_type || rd.kind || rd.role || "").trim();
      const type = normalizePtDeviceType(rawType, id, model);
      const pos = rd.position || rd.pos || {};
      const gx = Number(rd.x ?? pos.x ?? rd.col ?? rd.column);
      const gy = Number(rd.y ?? pos.y ?? rd.row);
      const label = String(rd.label || rd.hostname || id).trim();
      const ip = String(rd.ip || rd.ip_address || rd.address || "").trim();
      const vlan = String(rd.vlan || "").trim();
      devices.push({
        id,
        type,
        model,
        label,
        ip,
        vlan,
        x: Number.isFinite(gx) ? gx : NaN,
        y: Number.isFinite(gy) ? gy : NaN,
      });
    }

    // Quantification pixels -> grille si x/y > 16
    const finiteXs = devices.map((d) => d.x).filter(Number.isFinite);
    const finiteYs = devices.map((d) => d.y).filter(Number.isFinite);
    const quantize = (vals, tol = 36) => {
      const sorted = [...vals].sort((a, b) => a - b);
      const buckets = [];
      for (const v of sorted) {
        if (!buckets.length || Math.abs(v - buckets[buckets.length - 1]) > tol) buckets.push(v);
      }
      return (v) => {
        let bestIdx = 0;
        let bestDist = Infinity;
        buckets.forEach((b, idx) => {
          const dist = Math.abs(v - b);
          if (dist < bestDist) {
            bestDist = dist;
            bestIdx = idx;
          }
        });
        return bestIdx + 1;
      };
    };
    if (finiteXs.length && Math.max(...finiteXs) > 16) {
      const mx = quantize(finiteXs);
      devices.forEach((d) => {
        if (Number.isFinite(d.x)) d.x = mx(d.x);
      });
    }
    if (finiteYs.length && Math.max(...finiteYs) > 12) {
      const my = quantize(finiteYs);
      devices.forEach((d) => {
        if (Number.isFinite(d.y)) d.y = my(d.y);
      });
    }

    // Auto-layout hiérarchique Packet Tracer (Cloud -> Firewall/Router -> Switch/L3/AP -> PC/Laptop/Server/Phone) + anti-collision
    const defaultRowForType = (t) => {
      if (t === "CLOUD") return 1;
      if (t === "FIREWALL" || t === "ROUTER") return 1;
      if (t === "L3_SWITCH" || t === "SWITCH" || t === "HUB" || t === "AP") return 2;
      return 3;
    };
    const rowCols = {};
    const occupied = new Set();
    for (const d of devices) {
      if (!Number.isFinite(d.y) || d.y <= 0) d.y = defaultRowForType(d.type);
      const rk = Math.round(d.y);
      if (!Number.isFinite(d.x) || d.x <= 0) {
        rowCols[rk] = (rowCols[rk] || 0) + 1;
        d.x = rowCols[rk];
      }
      while (occupied.has(`${Math.round(d.x * 2)},${Math.round(d.y * 2)}`)) {
        d.x += 1;
      }
      occupied.add(`${Math.round(d.x * 2)},${Math.round(d.y * 2)}`);
    }

    // Extraction tolérante des liens / câbles
    const rawLinks = Array.isArray(s.links) ? s.links
      : (Array.isArray(s.connections) ? s.connections
        : (Array.isArray(s.cables) ? s.cables
          : (Array.isArray(s.edges) ? s.edges
            : (Array.isArray(s.wires) ? s.wires : []))));

    const links = [];
    for (const rl of rawLinks) {
      if (!rl || typeof rl !== "object") continue;
      const fromEp = normalizeCircuitEndpoint(rl.from ?? rl.source ?? rl.src ?? rl.a, rl.from_port ?? rl.fromPort ?? rl.source_port ?? rl.src_port ?? rl.port_a ?? "");
      const toEp = normalizeCircuitEndpoint(rl.to ?? rl.target ?? rl.dst ?? rl.b, rl.to_port ?? rl.toPort ?? rl.target_port ?? rl.dst_port ?? rl.port_b ?? "");
      if (!fromEp || !toEp) continue;
      const cableRaw = rl.cable ?? rl.type ?? rl.media ?? rl.link_type ?? (
        /^(?:s|se|serial)\d/i.test(fromEp.pin) || /^(?:s|se|serial)\d/i.test(toEp.pin) ? "serial" : "straight"
      );
      links.push({
        from: fromEp.id,
        fromPort: fromEp.pin,
        to: toEp.id,
        toPort: toEp.pin,
        cable: normalizePtCableType(cableRaw),
        label: String(rl.label || rl.network || rl.subnet || rl.vlan || "").trim(),
        status: normalizePtStatus(rl.status || rl.state || "up"),
        dce: String(rl.dce || "").trim().toLowerCase(),
      });
    }

    // Extraction des zones VLAN / Sous-réseaux
    const rawZones = Array.isArray(s.zones) ? s.zones
      : (Array.isArray(s.subnets) ? s.subnets
        : (Array.isArray(s.vlans) ? s.vlans : []));
    const zones = rawZones
      .filter((z) => z && typeof z === "object" && Array.isArray(z.devices || z.members || z.nodes))
      .map((z) => ({
        label: String(z.label || z.name || z.title || "Zone").trim(),
        color: String(z.color || "#dbeafe").trim(),
        devices: (z.devices || z.members || z.nodes).map((id) => String(id).trim()).filter(Boolean),
      }));

    // Extraction des configurations CLI Cisco IOS
    const configs = {};
    const rawCfg = s.configs || s.cli || s.ios_configs || s.configurations;
    if (rawCfg && typeof rawCfg === "object" && !Array.isArray(rawCfg)) {
      Object.entries(rawCfg).forEach(([k, v]) => {
        if (typeof v === "string" && v.trim()) {
          configs[String(k).trim()] = v.trim();
        } else if (Array.isArray(v) && v.length) {
          configs[String(k).trim()] = v.map(String).join("\n").trim();
        }
      });
    } else if (Array.isArray(rawCfg)) {
      rawCfg.forEach((item) => {
        if (item && typeof item === "object") {
          const k = String(item.device || item.id || item.hostname || "").trim();
          const v = Array.isArray(item.commands) ? item.commands.join("\n") : String(item.config || item.cli || "");
          if (k && v.trim()) configs[k] = v.trim();
        }
      });
    }
    // Supporte aussi device.config embarqué directement sur un équipement
    for (const rd of rawDevs) {
      if (rd && typeof rd === "object" && (rd.config || rd.cli)) {
        const k = String(rd.id || rd.hostname || rd.name || "").trim();
        const v = Array.isArray(rd.config || rd.cli) ? (rd.config || rd.cli).join("\n") : String(rd.config || rd.cli);
        if (k && v.trim() && !configs[k]) configs[k] = v.trim();
      }
    }

    return { title, devices, links, zones, configs };
  }

  function renderPtDeviceIconSvg(type, cx, cy) {
    const ciscoBlue = "#1565c0";
    const ciscoLight = "#38bdf8";
    const ciscoTop = "#1e88e5";
    const ciscoDark = "#0d47a1";

    if (type === "ROUTER") {
      // Cylindre bleu Cisco classique + 4 flèches blanches croisées
      return [
        `<g class="pt-icon pt-router">`,
        `<path d="M ${cx - 26} ${cy - 8} L ${cx - 26} ${cy + 12} A 26 11 0 0 0 ${cx + 26} ${cy + 12} L ${cx + 26} ${cy - 8} Z" fill="${ciscoBlue}" stroke="${ciscoDark}" stroke-width="1.4" />`,
        `<ellipse cx="${cx}" cy="${cy - 8}" rx="26" ry="11" fill="${ciscoTop}" stroke="${ciscoDark}" stroke-width="1.4" />`,
        // 4 flèches blanches sur le dessus du cylindre
        `<path d="M ${cx - 14} ${cy - 13} L ${cx - 3} ${cy - 9} M ${cx - 3} ${cy - 9} L ${cx - 8} ${cy - 9} M ${cx - 3} ${cy - 9} L ${cx - 6} ${cy - 13}" stroke="#ffffff" stroke-width="1.7" fill="none" stroke-linecap="round" stroke-linejoin="round" />`,
        `<path d="M ${cx + 14} ${cy - 3} L ${cx + 3} ${cy - 7} M ${cx + 3} ${cy - 7} L ${cx + 8} ${cy - 7} M ${cx + 3} ${cy - 7} L ${cx + 6} ${cy - 3}" stroke="#ffffff" stroke-width="1.7" fill="none" stroke-linecap="round" stroke-linejoin="round" />`,
        `<path d="M ${cx - 14} ${cy - 3} L ${cx - 3} ${cy - 7} M ${cx - 14} ${cy - 3} L ${cx - 9} ${cy - 3} M ${cx - 14} ${cy - 3} L ${cx - 11} ${cy - 7}" stroke="#ffffff" stroke-width="1.7" fill="none" stroke-linecap="round" stroke-linejoin="round" />`,
        `<path d="M ${cx + 14} ${cy - 13} L ${cx + 3} ${cy - 9} M ${cx + 14} ${cy - 13} L ${cx + 9} ${cy - 13} M ${cx + 14} ${cy - 13} L ${cx + 11} ${cy - 9}" stroke="#ffffff" stroke-width="1.7" fill="none" stroke-linecap="round" stroke-linejoin="round" />`,
        `</g>`,
      ].join("");
    }

    if (type === "SWITCH" || type === "L3_SWITCH") {
      // Pavé isométrique bleu Cisco (L2 = 4 flèches horizontales, L3 = étoile + cercle central)
      const isL3 = type === "L3_SWITCH";
      const topFace = `<polygon points="${cx - 28},${cy - 4} ${cx - 16},${cy - 16} ${cx + 28},${cy - 16} ${cx + 16},${cy - 4}" fill="${ciscoTop}" stroke="${ciscoDark}" stroke-width="1.3" stroke-linejoin="round" />`;
      const frontFace = `<rect x="${cx - 28}" y="${cy - 4}" width="44" height="18" fill="${ciscoBlue}" stroke="${ciscoDark}" stroke-width="1.3" />`;
      const rightFace = `<polygon points="${cx + 16},${cy - 4} ${cx + 28},${cy - 16} ${cx + 28},${cy + 2} ${cx + 16},${cy + 14}" fill="${ciscoDark}" stroke="${ciscoDark}" stroke-width="1.3" stroke-linejoin="round" />`;
      const symbols = isL3
        ? [
            `<circle cx="${cx - 6}" cy="${cy + 5}" r="5" fill="none" stroke="#ffffff" stroke-width="1.6" />`,
            `<line x1="${cx - 18}" y1="${cy + 5}" x2="${cx - 11}" y2="${cy + 5}" stroke="#ffffff" stroke-width="1.6" />`,
            `<line x1="${cx - 1}" y1="${cy + 5}" x2="${cx + 6}" y2="${cy + 5}" stroke="#ffffff" stroke-width="1.6" />`,
            `<line x1="${cx - 6}" y1="${cy - 2}" x2="${cx - 6}" y2="${cy}" stroke="#ffffff" stroke-width="1.6" />`,
            `<line x1="${cx - 6}" y1="${cy + 10}" x2="${cx - 6}" y2="${cy + 13}" stroke="#ffffff" stroke-width="1.6" />`,
            `<text x="${cx + 2}" y="${cy - 7}" font-family="ui-monospace,monospace" font-size="7.5" font-weight="800" fill="#ffffff">L3</text>`,
          ].join("")
        : [
            `<path d="M ${cx - 20} ${cy + 1} L ${cx + 6} ${cy + 1} M ${cx + 2} ${cy - 2} L ${cx + 6} ${cy + 1} L ${cx + 2} ${cy + 4}" stroke="#ffffff" stroke-width="1.5" fill="none" stroke-linecap="round" stroke-linejoin="round" />`,
            `<path d="M ${cx + 8} ${cy + 9} L ${cx - 18} ${cy + 9} M ${cx - 14} ${cy + 6} L ${cx - 18} ${cy + 9} L ${cx - 14} ${cy + 12}" stroke="#ffffff" stroke-width="1.5" fill="none" stroke-linecap="round" stroke-linejoin="round" />`,
          ].join("");
      return `<g class="pt-icon pt-switch">${topFace}${frontFace}${rightFace}${symbols}</g>`;
    }

    if (type === "FIREWALL") {
      // Mur de briques rouge Cisco ASA + bouclier
      return [
        `<g class="pt-icon pt-firewall">`,
        `<rect x="${cx - 24}" y="${cy - 16}" width="48" height="32" rx="3" fill="#b91c1c" stroke="#7f1d1d" stroke-width="1.5" />`,
        `<line x1="${cx - 24}" y1="${cy - 5}" x2="${cx + 24}" y2="${cy - 5}" stroke="#fecaca" stroke-width="1.2" />`,
        `<line x1="${cx - 24}" y1="${cy + 6}" x2="${cx + 24}" y2="${cy + 6}" stroke="#fecaca" stroke-width="1.2" />`,
        `<line x1="${cx - 8}" y1="${cy - 16}" x2="${cx - 8}" y2="${cy - 5}" stroke="#fecaca" stroke-width="1.2" />`,
        `<line x1="${cx + 8}" y1="${cy - 16}" x2="${cx + 8}" y2="${cy - 5}" stroke="#fecaca" stroke-width="1.2" />`,
        `<line x1="${cx}" y1="${cy - 5}" x2="${cx}" y2="${cy + 6}" stroke="#fecaca" stroke-width="1.2" />`,
        `<line x1="${cx - 10}" y1="${cy + 6}" x2="${cx - 10}" y2="${cy + 16}" stroke="#fecaca" stroke-width="1.2" />`,
        `<line x1="${cx + 10}" y1="${cy + 6}" x2="${cx + 10}" y2="${cy + 16}" stroke="#fecaca" stroke-width="1.2" />`,
        `<path d="M ${cx} ${cy - 11} C ${cx + 6} ${cy - 4} ${cx + 5} ${cy + 4} ${cx} ${cy + 9} C ${cx - 5} ${cy + 4} ${cx - 6} ${cy - 4} ${cx} ${cy - 11} Z" fill="#fbbf24" stroke="#7f1d1d" stroke-width="1" />`,
        `</g>`,
      ].join("");
    }

    if (type === "CLOUD") {
      return [
        `<g class="pt-icon pt-cloud">`,
        `<path d="M ${cx - 22} ${cy + 10} C ${cx - 32} ${cy + 10} ${cx - 34} ${cy - 4} ${cx - 22} ${cy - 6} C ${cx - 20} ${cy - 19} ${cx - 2} ${cy - 22} ${cx + 6} ${cy - 12} C ${cx + 18} ${cy - 16} ${cx + 30} ${cy - 6} ${cx + 26} ${cy + 4} C ${cx + 32} ${cy + 10} ${cx + 24} ${cy + 14} ${cx + 16} ${cy + 14} L ${cx - 18} ${cy + 14} C ${cx - 21} ${cy + 14} ${cx - 22} ${cy + 12} ${cx - 22} ${cy + 10} Z" fill="#e0f2fe" stroke="#0284c7" stroke-width="1.8" stroke-linejoin="round" />`,
        `<text x="${cx}" y="${cy + 3}" text-anchor="middle" font-family="system-ui,sans-serif" font-size="9.5" font-weight="700" fill="#0369a1">WAN</text>`,
        `</g>`,
      ].join("");
    }

    if (type === "AP") {
      return [
        `<g class="pt-icon pt-ap">`,
        `<line x1="${cx - 12}" y1="${cy - 4}" x2="${cx - 12}" y2="${cy - 18}" stroke="#334155" stroke-width="2" stroke-linecap="round" />`,
        `<line x1="${cx + 12}" y1="${cy - 4}" x2="${cx + 12}" y2="${cy - 18}" stroke="#334155" stroke-width="2" stroke-linecap="round" />`,
        `<path d="M ${cx - 7} ${cy - 16} Q ${cx} ${cy - 22} ${cx + 7} ${cy - 16}" fill="none" stroke="#0284c7" stroke-width="1.5" stroke-linecap="round" />`,
        `<path d="M ${cx - 4} ${cy - 12} Q ${cx} ${cy - 16} ${cx + 4} ${cy - 12}" fill="none" stroke="#0284c7" stroke-width="1.5" stroke-linecap="round" />`,
        `<rect x="${cx - 22}" y="${cy - 4}" width="44" height="16" rx="4" fill="#1e88e5" stroke="#0d47a1" stroke-width="1.4" />`,
        `<circle cx="${cx - 13}" cy="${cy + 4}" r="2" fill="#22c55e" />`,
        `<circle cx="${cx - 6}" cy="${cy + 4}" r="2" fill="#38bdf8" />`,
        `<rect x="${cx + 2}" y="${cy + 2}" width="14" height="4" rx="1" fill="#e0f2fe" />`,
        `</g>`,
      ].join("");
    }

    if (type === "SERVER") {
      return [
        `<g class="pt-icon pt-server">`,
        `<rect x="${cx - 16}" y="${cy - 21}" width="32" height="42" rx="3" fill="#334155" stroke="#0f172a" stroke-width="1.5" />`,
        `<rect x="${cx - 12}" y="${cy - 16}" width="24" height="6" rx="1" fill="#475569" stroke="#94a3b8" stroke-width="0.7" />`,
        `<rect x="${cx - 12}" y="${cy - 7}" width="24" height="6" rx="1" fill="#475569" stroke="#94a3b8" stroke-width="0.7" />`,
        `<rect x="${cx - 12}" y="${cy + 2}" width="24" height="6" rx="1" fill="#475569" stroke="#94a3b8" stroke-width="0.7" />`,
        `<circle cx="${cx + 8}" cy="${cy - 13}" r="1.7" fill="#22c55e" />`,
        `<circle cx="${cx + 8}" cy="${cy - 4}" r="1.7" fill="#38bdf8" />`,
        `<circle cx="${cx + 8}" cy="${cy + 5}" r="1.7" fill="#22c55e" />`,
        `<line x1="${cx - 10}" y1="${cy + 14}" x2="${cx + 10}" y2="${cy + 14}" stroke="#94a3b8" stroke-width="1.3" />`,
        `</g>`,
      ].join("");
    }

    if (type === "LAPTOP") {
      return [
        `<g class="pt-icon pt-laptop">`,
        `<rect x="${cx - 18}" y="${cy - 16}" width="36" height="22" rx="2.5" fill="#1e293b" stroke="#0f172a" stroke-width="1.4" />`,
        `<rect x="${cx - 15}" y="${cy - 13}" width="30" height="16" rx="1" fill="${ciscoLight}" />`,
        `<polygon points="${cx - 24},${cy + 13} ${cx - 18},${cy + 6} ${cx + 18},${cy + 6} ${cx + 24},${cy + 13}" fill="#94a3b8" stroke="#334155" stroke-width="1.3" stroke-linejoin="round" />`,
        `</g>`,
      ].join("");
    }

    if (type === "PHONE") {
      return [
        `<g class="pt-icon pt-phone">`,
        `<rect x="${cx - 16}" y="${cy - 12}" width="32" height="26" rx="4" fill="#1e3a8a" stroke="#0f172a" stroke-width="1.4" />`,
        `<rect x="${cx - 11}" y="${cy - 8}" width="22" height="9" rx="1.5" fill="#bae6fd" />`,
        `<rect x="${cx - 10}" y="${cy + 4}" width="20" height="7" rx="1" fill="#64748b" />`,
        `<path d="M ${cx - 18} ${cy - 14} Q ${cx} ${cy - 22} ${cx + 18} ${cy - 14}" fill="none" stroke="#1e293b" stroke-width="4" stroke-linecap="round" />`,
        `</g>`,
      ].join("");
    }

    if (type === "PRINTER") {
      return [
        `<g class="pt-icon pt-printer">`,
        `<rect x="${cx - 12}" y="${cy - 17}" width="24" height="10" fill="#ffffff" stroke="#475569" stroke-width="1.2" />`,
        `<rect x="${cx - 20}" y="${cy - 7}" width="40" height="18" rx="3" fill="#64748b" stroke="#1e293b" stroke-width="1.4" />`,
        `<rect x="${cx - 11}" y="${cy + 5}" width="22" height="10" fill="#f8fafc" stroke="#475569" stroke-width="1.2" />`,
        `<circle cx="${cx + 13}" cy="${cy - 1}" r="2" fill="#22c55e" />`,
        `</g>`,
      ].join("");
    }

    if (type === "HUB") {
      return [
        `<g class="pt-icon pt-hub">`,
        `<rect x="${cx - 24}" y="${cy - 10}" width="48" height="20" rx="3" fill="#475569" stroke="#1e293b" stroke-width="1.4" />`,
        `<path d="M ${cx - 14} ${cy} L ${cx + 14} ${cy} M ${cx - 10} ${cy - 4} L ${cx - 14} ${cy} L ${cx - 10} ${cy + 4} M ${cx + 10} ${cy - 4} L ${cx + 14} ${cy} L ${cx + 10} ${cy + 4}" stroke="#ffffff" stroke-width="1.7" fill="none" stroke-linecap="round" stroke-linejoin="round" />`,
        `</g>`,
      ].join("");
    }

    // PC Packet Tracer par défaut (moniteur écran bleu + socle + clavier)
    return [
      `<g class="pt-icon pt-pc">`,
      `<rect x="${cx - 20}" y="${cy - 18}" width="40" height="26" rx="3" fill="#334155" stroke="#0f172a" stroke-width="1.4" />`,
      `<rect x="${cx - 16.5}" y="${cy - 14.5}" width="33" height="19" rx="1.5" fill="${ciscoLight}" />`,
      `<rect x="${cx - 5}" y="${cy + 8}" width="10" height="5" fill="#475569" />`,
      `<rect x="${cx - 15}" y="${cy + 13}" width="30" height="4" rx="1.5" fill="#64748b" stroke="#334155" stroke-width="1" />`,
      `</g>`,
    ].join("");
  }

  function renderPacketTracerSvg(spec) {
    const norm = normalizeNetworkSpec(spec);
    const devices = norm.devices;
    const links = norm.links;
    const zones = norm.zones;
    const configs = norm.configs || {};

    const minGx = devices.length ? Math.min(...devices.map((d) => d.x)) : 1;
    const minGy = devices.length ? Math.min(...devices.map((d) => d.y)) : 1;
    const maxGx = devices.length ? Math.max(...devices.map((d) => d.x)) : 4;
    const maxGy = devices.length ? Math.max(...devices.map((d) => d.y)) : 3;

    const colStep = 178;
    const rowStep = 156;
    const padLeft = 112;
    const padTop = 92;

    const gridToX = (gx) => padLeft + (gx - minGx) * colStep;
    const gridToY = (gy) => padTop + (gy - minGy) * rowStep;

    const svgW = Math.max(600, padLeft + (maxGx - minGx) * colStep + 130);
    const legendHeight = 46;
    const svgH = Math.max(360, padTop + (maxGy - minGy) * rowStep + 110 + legendHeight);

    const devMap = new Map();
    const devMapLower = new Map();
    for (const d of devices) {
      d.cx = gridToX(d.x);
      d.cy = gridToY(d.y);
      devMap.set(d.id, d);
      devMapLower.set(d.id.toLowerCase(), d);
    }
    const findDev = (id) => {
      const k = String(id || "").trim();
      return devMap.get(k) || devMapLower.get(k.toLowerCase()) || null;
    };

    const sans = "system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif";
    const mono = "ui-monospace, SFMono-Regular, Consolas, monospace";

    // 1. Zones VLAN / Sous-réseaux en arrière-plan
    const zoneSvg = [];
    const zonePalettes = [
      { fill: "#dbeafe", stroke: "#3b82f6", text: "#1e40af" },
      { fill: "#fef3c7", stroke: "#d97706", text: "#92400e" },
      { fill: "#dcfce7", stroke: "#16a34a", text: "#166534" },
      { fill: "#f3e8ff", stroke: "#9333ea", text: "#6b21a8" },
      { fill: "#ffe4e6", stroke: "#e11d48", text: "#9f1239" },
    ];
    zones.forEach((z, idx) => {
      const members = z.devices.map(findDev).filter(Boolean);
      if (!members.length) return;
      const pal = zonePalettes[idx % zonePalettes.length];
      const fill = /^#[0-9a-f]{3,8}$/i.test(z.color) ? z.color : pal.fill;
      const xMin = Math.min(...members.map((m) => m.cx)) - 64;
      const xMax = Math.max(...members.map((m) => m.cx)) + 64;
      const yMin = Math.min(...members.map((m) => m.cy)) - 52;
      const yMax = Math.max(...members.map((m) => m.cy)) + 60;
      zoneSvg.push(`<rect x="${xMin.toFixed(1)}" y="${yMin.toFixed(1)}" width="${(xMax - xMin).toFixed(1)}" height="${(yMax - yMin).toFixed(1)}" rx="14" fill="${fill}" fill-opacity="0.52" stroke="${pal.stroke}" stroke-width="1.3" stroke-dasharray="6 4" />`);
      zoneSvg.push(`<text x="${(xMin + 12).toFixed(1)}" y="${(yMin + 17).toFixed(1)}" font-family="${sans}" font-size="11" font-weight="700" fill="${pal.text}">${escapeXmlAttr(z.label)}</text>`);
    });

    // 2. Câbles Packet Tracer + voyants de port (vert UP / orange STP / rouge DOWN) + badges d'interfaces
    const linkSvg = [];
    const usedCables = new Set();
    const pairCount = new Map();
    const pairSeen = new Map();
    for (const l of links) {
      const d1 = findDev(l.from);
      const d2 = findDev(l.to);
      if (!d1 || !d2) continue;
      const pk = [d1.id, d2.id].sort().join("::");
      pairCount.set(pk, (pairCount.get(pk) || 0) + 1);
    }

    const drawStatusIndicator = (px, py, status) => {
      if (status === "stp") {
        return `<circle cx="${px.toFixed(1)}" cy="${py.toFixed(1)}" r="4.6" fill="#f59e0b" stroke="#ffffff" stroke-width="1.1" />`;
      }
      const col = status === "down" ? "#dc2626" : "#16a34a";
      // Triangle Packet Tracer caractéristique
      return `<polygon points="${px.toFixed(1)},${(py - 4.8).toFixed(1)} ${(px + 4.8).toFixed(1)},${(py + 3.8).toFixed(1)} ${(px - 4.8).toFixed(1)},${(py + 3.8).toFixed(1)}" fill="${col}" stroke="#ffffff" stroke-width="1" />`;
    };

    const drawPortBadge = (px, py, text) => {
      if (!text) return "";
      const tw = Math.max(24, text.length * 6.2 + 8);
      return [
        `<rect x="${(px - tw / 2).toFixed(1)}" y="${(py - 8).toFixed(1)}" width="${tw.toFixed(1)}" height="15" rx="4" fill="#ffffff" fill-opacity="0.92" stroke="#cbd5e1" stroke-width="0.9" />`,
        `<text x="${px.toFixed(1)}" y="${(py + 2.5).toFixed(1)}" text-anchor="middle" font-family="${mono}" font-size="9.2" font-weight="700" fill="#1e293b">${escapeXmlAttr(text)}</text>`,
      ].join("");
    };

    for (const l of links) {
      const d1 = findDev(l.from);
      const d2 = findDev(l.to);
      if (!d1 || !d2 || d1.id === d2.id) continue;
      usedCables.add(l.cable);

      const pk = [d1.id, d2.id].sort().join("::");
      const total = pairCount.get(pk) || 1;
      const idx = pairSeen.get(pk) || 0;
      pairSeen.set(pk, idx + 1);
      const offsetMag = total > 1 ? (idx - (total - 1) / 2) * 16 : 0;

      const dx = d2.cx - d1.cx;
      const dy = d2.cy - d1.cy;
      const dist = Math.hypot(dx, dy) || 1;
      const ux = dx / dist;
      const uy = dy / dist;
      const nx = -uy;
      const ny = ux;

      const rStart = 30;
      const rEnd = 30;
      const x1 = d1.cx + ux * rStart + nx * offsetMag;
      const y1 = d1.cy + uy * rStart + ny * offsetMag;
      const x2 = d2.cx - ux * rEnd + nx * offsetMag;
      const y2 = d2.cy - uy * rEnd + ny * offsetMag;
      const mx = (x1 + x2) / 2;
      const my = (y1 + y2) / 2;

      if (l.cable === "serial") {
        // Éclair / zigzag rouge caractéristique Cisco Packet Tracer (Serial DCE/DTE)
        const pA = [mx - ux * 14, my - uy * 14];
        const pB = [mx - ux * 4 + nx * 9, my - uy * 4 + ny * 9];
        const pC = [mx + ux * 4 - nx * 9, my + uy * 4 - ny * 9];
        const pD = [mx + ux * 14, my + uy * 14];
        const pts = [[x1, y1], pA, pB, pC, pD, [x2, y2]]
          .map((p) => `${p[0].toFixed(1)},${p[1].toFixed(1)}`)
          .join(" ");
        linkSvg.push(`<polyline points="${pts}" fill="none" stroke="#dc2626" stroke-width="2.2" stroke-linejoin="round" stroke-linecap="round" />`);
        if (l.dce === "from" || l.dce === "to") {
          const cxClk = l.dce === "from" ? (x1 + ux * 22 + nx * 12) : (x2 - ux * 22 + nx * 12);
          const cyClk = l.dce === "from" ? (y1 + uy * 22 + ny * 12) : (y2 - uy * 22 + ny * 12);
          linkSvg.push(`<text x="${cxClk.toFixed(1)}" y="${cyClk.toFixed(1)}" text-anchor="middle" font-family="${mono}" font-size="8.5" font-weight="800" fill="#dc2626">⏱DCE</text>`);
        }
      } else if (l.cable === "crossover") {
        linkSvg.push(`<line x1="${x1.toFixed(1)}" y1="${y1.toFixed(1)}" x2="${x2.toFixed(1)}" y2="${y2.toFixed(1)}" stroke="#111827" stroke-width="2" stroke-dasharray="7 5" stroke-linecap="round" />`);
      } else if (l.cable === "fiber") {
        linkSvg.push(`<line x1="${x1.toFixed(1)}" y1="${y1.toFixed(1)}" x2="${x2.toFixed(1)}" y2="${y2.toFixed(1)}" stroke="#f97316" stroke-width="2.5" stroke-linecap="round" />`);
      } else if (l.cable === "console") {
        const qx = mx + nx * 22;
        const qy = my + ny * 22;
        linkSvg.push(`<path d="M ${x1.toFixed(1)} ${y1.toFixed(1)} Q ${qx.toFixed(1)} ${qy.toFixed(1)} ${x2.toFixed(1)} ${y2.toFixed(1)}" fill="none" stroke="#0284c7" stroke-width="2.2" stroke-linecap="round" />`);
      } else if (l.cable === "wireless") {
        linkSvg.push(`<line x1="${x1.toFixed(1)}" y1="${y1.toFixed(1)}" x2="${x2.toFixed(1)}" y2="${y2.toFixed(1)}" stroke="#6366f1" stroke-width="1.8" stroke-dasharray="3 5" stroke-linecap="round" />`);
      } else {
        // Copper Straight-Through : noir continu
        linkSvg.push(`<line x1="${x1.toFixed(1)}" y1="${y1.toFixed(1)}" x2="${x2.toFixed(1)}" y2="${y2.toFixed(1)}" stroke="#111827" stroke-width="2" stroke-linecap="round" />`);
      }

      // Pastilles de statut UP/STP/DOWN près des deux ports (sauf sans-fil / console)
      if (l.cable !== "wireless" && l.cable !== "console") {
        linkSvg.push(drawStatusIndicator(x1 + ux * 8, y1 + uy * 8, l.status));
        linkSvg.push(drawStatusIndicator(x2 - ux * 8, y2 - uy * 8, l.status));
      }

      // Étiquettes de ports (Fa0/0, G0/1, S0/0/0)
      const portOffset = dist > 150 ? 28 : 22;
      if (l.fromPort) {
        linkSvg.push(drawPortBadge(x1 + ux * portOffset + nx * 11, y1 + uy * portOffset + ny * 11, l.fromPort));
      }
      if (l.toPort) {
        linkSvg.push(drawPortBadge(x2 - ux * portOffset + nx * 11, y2 - uy * portOffset + ny * 11, l.toPort));
      }

      // Étiquette centrale du lien (ex: Trunk 802.1Q, 10.0.0.0/30)
      if (l.label) {
        const lw = Math.max(44, l.label.length * 6.1 + 14);
        linkSvg.push(`<rect x="${(mx - lw / 2).toFixed(1)}" y="${(my - 9).toFixed(1)}" width="${lw.toFixed(1)}" height="17" rx="8.5" fill="#eff6ff" stroke="#93c5fd" stroke-width="1" />`);
        linkSvg.push(`<text x="${mx.toFixed(1)}" y="${(my + 3).toFixed(1)}" text-anchor="middle" font-family="${sans}" font-size="9.5" font-weight="700" fill="#1d4ed8">${escapeXmlAttr(l.label)}</text>`);
      }
    }

    // 3. Équipements Cisco Packet Tracer + Labels + Modèles + IPs + badge CLI cliquable
    const devSvg = [];
    for (const d of devices) {
      const hasCli = Boolean(configs[d.id] || configs[d.label]);
      const dataAttr = hasCli ? ` data-pt-device="${escapeXmlAttr(configs[d.id] ? d.id : d.label)}" style="cursor:pointer;"` : "";
      devSvg.push(`<g class="pt-device-node"${dataAttr}>`);
      devSvg.push(renderPtDeviceIconSvg(d.type, d.cx, d.cy));
      if (hasCli) {
        devSvg.push(`<rect x="${(d.cx + 15).toFixed(1)}" y="${(d.cy - 28).toFixed(1)}" width="24" height="13" rx="6.5" fill="#0f172a" stroke="#38bdf8" stroke-width="1" />`);
        devSvg.push(`<text x="${(d.cx + 27).toFixed(1)}" y="${(d.cy - 18.5).toFixed(1)}" text-anchor="middle" font-family="${mono}" font-size="8" font-weight="800" fill="#38bdf8">CLI</text>`);
      }
      // Nom principal
      devSvg.push(`<text x="${d.cx.toFixed(1)}" y="${(d.cy + 31).toFixed(1)}" text-anchor="middle" font-family="${sans}" font-size="12" font-weight="700" fill="#0f172a">${escapeXmlAttr(d.label)}</text>`);
      let nextY = d.cy + 44;
      if (d.model) {
        devSvg.push(`<text x="${d.cx.toFixed(1)}" y="${nextY.toFixed(1)}" text-anchor="middle" font-family="${mono}" font-size="9.5" font-weight="600" fill="#64748b">${escapeXmlAttr(d.model)}</text>`);
        nextY += 13;
      }
      if (d.ip) {
        devSvg.push(`<text x="${d.cx.toFixed(1)}" y="${nextY.toFixed(1)}" text-anchor="middle" font-family="${mono}" font-size="9.8" font-weight="700" fill="#1d4ed8">${escapeXmlAttr(d.ip)}</text>`);
      }
      devSvg.push(`</g>`);
    }

    // 4. Légende Packet Tracer en bas du schéma
    const legendY = svgH - 26;
    const legendItems = [];
    const cableMeta = {
      straight: { label: "Droit", stroke: "#111827", dash: "" },
      crossover: { label: "Croisé", stroke: "#111827", dash: 'stroke-dasharray="5 3"' },
      serial: { label: "Série DCE/DTE", stroke: "#dc2626", dash: "" },
      fiber: { label: "Fibre", stroke: "#f97316", dash: "" },
      console: { label: "Console", stroke: "#0284c7", dash: "" },
      wireless: { label: "Wi-Fi", stroke: "#6366f1", dash: 'stroke-dasharray="3 3"' },
    };
    const cableOrder = usedCables.size ? [...usedCables] : ["straight"];
    let lx = 24;
    legendItems.push(`<line x1="16" y1="${legendY - 16}" x2="${svgW - 16}" y2="${legendY - 16}" stroke="#e2e8f0" stroke-width="1" />`);
    for (const cKey of cableOrder) {
      const m = cableMeta[cKey];
      if (!m) continue;
      legendItems.push(`<line x1="${lx}" y1="${legendY}" x2="${lx + 24}" y2="${legendY}" stroke="${m.stroke}" stroke-width="2.2" ${m.dash} />`);
      legendItems.push(`<text x="${lx + 30}" y="${legendY + 3.5}" font-family="${sans}" font-size="10.5" font-weight="600" fill="#334155">${m.label}</text>`);
      lx += 44 + m.label.length * 6.4;
    }
    // Voyant UP
    legendItems.push(`<polygon points="${svgW - 130},${legendY - 4} ${svgW - 125.5},${legendY + 3.5} ${svgW - 134.5},${legendY + 3.5}" fill="#16a34a" />`);
    legendItems.push(`<text x="${svgW - 120}" y="${legendY + 3.5}" font-family="${sans}" font-size="10" font-weight="600" fill="#334155">UP</text>`);
    legendItems.push(`<circle cx="${svgW - 92}" cy="${legendY}" r="3.8" fill="#f59e0b" />`);
    legendItems.push(`<text x="${svgW - 84}" y="${legendY + 3.5}" font-family="${sans}" font-size="10" font-weight="600" fill="#334155">STP</text>`);
    legendItems.push(`<polygon points="${svgW - 52},${legendY - 4} ${svgW - 47.5},${legendY + 3.5} ${svgW - 56.5},${legendY + 3.5}" fill="#dc2626" />`);
    legendItems.push(`<text x="${svgW - 42}" y="${legendY + 3.5}" font-family="${sans}" font-size="10" font-weight="600" fill="#334155">DOWN</text>`);

    const patId = `sekou-ptgrid-${++ptSeq}`;
    const titleSafe = escapeXmlAttr(norm.title);
    return [
      `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${svgW} ${svgH}" width="${svgW}" height="${svgH}" role="img" aria-label="${titleSafe}" class="circuit-svg pt-svg">`,
      `<defs><pattern id="${patId}" width="20" height="20" patternUnits="userSpaceOnUse"><circle cx="2" cy="2" r="0.8" fill="#cbd5e1" opacity="0.7" /></pattern></defs>`,
      `<rect x="0" y="0" width="${svgW}" height="${svgH}" rx="8" fill="#f8fafc" />`,
      `<rect x="0" y="0" width="${svgW}" height="${svgH}" rx="8" fill="url(#${patId})" />`,
      ...zoneSvg,
      ...linkSvg,
      ...devSvg,
      ...legendItems,
      "</svg>",
    ].join("");
  }

  function createPacketTracerCard(spec) {
    const norm = normalizeNetworkSpec(spec);
    const title = norm.title || "Topologie Cisco Packet Tracer";
    const hasDevices = norm.devices.length > 0;
    const svgMarkup = hasDevices ? renderPacketTracerSvg(norm) : "";
    const jsonSource = JSON.stringify(spec, null, 2);
    const configKeys = Object.keys(norm.configs || {});

    const card = document.createElement("div");
    card.className = "viz-card mermaid-card circuit-card pt-card";

    const head = document.createElement("div");
    head.className = "viz-head";
    const titles = document.createElement("div");
    const hTitle = document.createElement("div");
    hTitle.className = "viz-title";
    hTitle.textContent = title;
    const hSub = document.createElement("div");
    hSub.className = "viz-subtitle";
    hSub.textContent = hasDevices
      ? `Cisco Packet Tracer · ${norm.devices.length} équipements · ${norm.links.length} liaisons${configKeys.length ? ` · ${configKeys.length} CLI IOS` : ""}`
      : "Cisco Packet Tracer · Topologie Réseau";
    titles.append(hTitle, hSub);

    const actions = document.createElement("div");
    actions.className = "viz-head-actions";
    const expandBtn = document.createElement("button");
    expandBtn.type = "button";
    expandBtn.className = "mermaid-act-pill";
    expandBtn.textContent = "Agrandir";

    const cliBtn = document.createElement("button");
    cliBtn.type = "button";
    cliBtn.className = "mermaid-act-pill pt-cli-toggle";
    cliBtn.textContent = "CLI Cisco";

    const codeBtn = document.createElement("button");
    codeBtn.type = "button";
    codeBtn.className = "mermaid-act-pill";
    codeBtn.textContent = "Topologie";

    const svgBtn = document.createElement("button");
    svgBtn.type = "button";
    svgBtn.className = "mermaid-act-pill";
    svgBtn.textContent = "SVG";

    const pngBtn = document.createElement("button");
    pngBtn.type = "button";
    pngBtn.className = "mermaid-act-pill";
    pngBtn.textContent = "PNG";

    if (hasDevices) {
      actions.append(expandBtn);
      if (configKeys.length) actions.append(cliBtn);
      actions.append(codeBtn, svgBtn, pngBtn);
    } else {
      actions.append(codeBtn);
    }
    head.append(titles, actions);
    card.appendChild(head);

    const stage = document.createElement("div");
    stage.className = "mermaid-stage circuit-stage pt-stage";
    if (hasDevices) {
      stage.innerHTML = svgMarkup;
    } else {
      const fb = document.createElement("div");
      fb.className = "mermaid-fallback";
      fb.textContent = "Aucun équipement réseau exploitable n'a été trouvé dans cette topologie. Clique sur « Topologie » pour inspecter les données ou demande à Sekou de la régénérer.";
      stage.appendChild(fb);
    }
    card.appendChild(stage);

    const touchHint = document.createElement("div");
    touchHint.className = "diagram-touch-hint";
    touchHint.textContent = configKeys.length
      ? "Glisse ↔ pour parcourir · Clique sur un équipement (badge CLI) pour voir ses commandes IOS"
      : "Glisse ↔ pour parcourir · Appuie sur la topologie pour zoomer";
    if (hasDevices) card.appendChild(touchHint);

    // Panneau interactif CLI Cisco IOS (onglets par équipement + Copier CLI)
    let cliPanel = null;
    let selectCliDevice = null;
    if (configKeys.length) {
      cliPanel = document.createElement("div");
      cliPanel.className = "pt-cli-panel";
      cliPanel.hidden = true;

      const cliBar = document.createElement("div");
      cliBar.className = "pt-cli-bar";
      const tabsWrap = document.createElement("div");
      tabsWrap.className = "pt-cli-tabs";
      const copyCliBtn = document.createElement("button");
      copyCliBtn.type = "button";
      copyCliBtn.className = "mermaid-act-pill";
      copyCliBtn.textContent = "Copier CLI";
      cliBar.append(tabsWrap, copyCliBtn);

      const cliPre = document.createElement("pre");
      cliPre.className = "md-pre pt-cli-code";
      const cliCode = document.createElement("code");
      cliPre.appendChild(cliCode);

      let activeDev = configKeys[0];
      const tabBtns = new Map();
      configKeys.forEach((devKey) => {
        const tb = document.createElement("button");
        tb.type = "button";
        tb.className = "pt-cli-tab";
        tb.textContent = devKey;
        tb.addEventListener("click", () => selectCliDevice(devKey));
        tabsWrap.appendChild(tb);
        tabBtns.set(devKey, tb);
      });

      selectCliDevice = (devKey) => {
        if (!norm.configs[devKey]) return;
        activeDev = devKey;
        cliCode.textContent = norm.configs[devKey];
        tabBtns.forEach((btn, k) => btn.classList.toggle("active", k === devKey));
      };
      selectCliDevice(activeDev);

      copyCliBtn.addEventListener("click", async () => {
        try {
          await navigator.clipboard.writeText(norm.configs[activeDev] || "");
          copyCliBtn.textContent = "Copié ✓";
          setTimeout(() => { copyCliBtn.textContent = "Copier CLI"; }, 1400);
        } catch {
          // presse-papier indisponible
        }
      });

      cliPanel.append(cliBar, cliPre);
      card.appendChild(cliPanel);

      cliBtn.addEventListener("click", () => {
        cliPanel.hidden = !cliPanel.hidden;
        cliBtn.textContent = cliPanel.hidden ? "CLI Cisco" : "Masquer CLI";
      });

      // Clic direct sur un équipement avec badge CLI dans le SVG
      stage.addEventListener("click", (e) => {
        const node = e.target?.closest?.("[data-pt-device]");
        if (!node) return;
        const devKey = node.getAttribute("data-pt-device");
        if (devKey && norm.configs[devKey]) {
          selectCliDevice(devKey);
          cliPanel.hidden = false;
          cliBtn.textContent = "Masquer CLI";
        }
      });
    }

    let tapStart = null;
    stage.addEventListener("touchstart", (e) => {
      const t = e.touches && e.touches[0];
      tapStart = t ? { x: t.clientX, y: t.clientY } : null;
    }, { passive: true });
    stage.addEventListener("touchend", (e) => {
      const t = e.changedTouches && e.changedTouches[0];
      if (!tapStart || !t) return;
      if (Math.hypot(t.clientX - tapStart.x, t.clientY - tapStart.y) < 10) {
        if (!e.target?.closest?.("[data-pt-device]")) {
          openMermaidLightbox(stage.innerHTML, title);
        }
      }
      tapStart = null;
    }, { passive: true });

    const sourceBox = document.createElement("pre");
    sourceBox.className = "md-pre mermaid-source";
    sourceBox.hidden = true;
    const sourceCode = document.createElement("code");
    sourceCode.textContent = jsonSource;
    sourceBox.appendChild(sourceCode);
    card.appendChild(sourceBox);

    codeBtn.addEventListener("click", () => {
      sourceBox.hidden = !sourceBox.hidden;
      codeBtn.textContent = sourceBox.hidden ? "Topologie" : "Masquer";
    });
    expandBtn.addEventListener("click", () => openMermaidLightbox(stage.innerHTML, title));
    svgBtn.addEventListener("click", () => {
      const blob = new Blob([stage.innerHTML], { type: "image/svg+xml;charset=utf-8" });
      const u = URL.createObjectURL(blob);
      downloadDataUrl(u, "topologie_cisco_sekou.svg");
      setTimeout(() => URL.revokeObjectURL(u), 1000);
    });
    pngBtn.addEventListener("click", () => exportSvgAsPng(stage.querySelector("svg"), "topologie_cisco_sekou.png"));

    return card;
  }

  // ===== MOTEUR GRAPHIQUE NATIF THÉORIE DES GRAPHES & RO (Dijkstra, PERT, Nim, Coloriage, Automates) =====
  let gtSeq = 0;

  const GT_ROLE_STYLES = {
    start:     { fill: "#dbeafe", stroke: "#2563eb", text: "#1e3a8a" },
    end:       { fill: "#ede9fe", stroke: "#7c3aed", text: "#4c1d95" },
    winning:   { fill: "#dcfce7", stroke: "#16a34a", text: "#14532d" },
    gagnant:   { fill: "#dcfce7", stroke: "#16a34a", text: "#14532d" },
    losing:    { fill: "#fee2e2", stroke: "#dc2626", text: "#7f1d1d" },
    perdant:   { fill: "#fee2e2", stroke: "#dc2626", text: "#7f1d1d" },
    highlight: { fill: "#fef3c7", stroke: "#d97706", text: "#78350f" },
    path:      { fill: "#fef3c7", stroke: "#d97706", text: "#78350f" },
    seta:      { fill: "#dbeafe", stroke: "#2563eb", text: "#1e3a8a" },
    setb:      { fill: "#fce7f3", stroke: "#db2777", text: "#831843" },
    neutral:   { fill: "#ffffff", stroke: "#334155", text: "#0f172a" },
  };

  const GT_COLOR_PALETTE = [
    { fill: "#dbeafe", stroke: "#2563eb", text: "#1e3a8a" },
    { fill: "#dcfce7", stroke: "#16a34a", text: "#14532d" },
    { fill: "#fee2e2", stroke: "#dc2626", text: "#7f1d1d" },
    { fill: "#fef3c7", stroke: "#d97706", text: "#78350f" },
    { fill: "#f3e8ff", stroke: "#9333ea", text: "#581c87" },
    { fill: "#cffafe", stroke: "#0891b2", text: "#164e63" },
  ];

  function normalizeTheoryGraphSpec(rawSpec) {
    let s = rawSpec && typeof rawSpec === "object" ? rawSpec : {};
    if (!Array.isArray(s.nodes) && !Array.isArray(s.vertices) && !Array.isArray(s.sommets)) {
      if (s.graph && typeof s.graph === "object") s = s.graph;
    }

    const title = String(s.title || s.name || "Graphe — Théorie des Graphes").trim();
    const directed = s.directed !== undefined
      ? Boolean(s.directed)
      : !/undirected|non[-_ ]?orient/i.test(String(s.type || s.kind || ""));

    const rawNodes = Array.isArray(s.nodes) ? s.nodes
      : (Array.isArray(s.vertices) ? s.vertices
        : (Array.isArray(s.sommets) ? s.sommets
          : (Array.isArray(s.states) ? s.states : [])));

    const nodes = [];
    const nodeMap = new Map();
    const addNode = (rn) => {
      if (typeof rn === "string" || typeof rn === "number") {
        const id = String(rn).trim();
        if (!id || nodeMap.has(id)) return;
        const n = { id, label: id, role: "neutral", color: "", colorIndex: null, sublabel: "", double: false, group: "", x: NaN, y: NaN };
        nodeMap.set(id, n);
        nodes.push(n);
        return;
      }
      if (!rn || typeof rn !== "object") return;
      const id = String(rn.id ?? rn.name ?? rn.label ?? "").trim();
      if (!id || nodeMap.has(id)) return;
      const roleRaw = String(rn.role || rn.state || rn.status || rn.category || "neutral").trim().toLowerCase();
      const pos = rn.position || rn.pos || {};
      const gx = Number(rn.x ?? pos.x);
      const gy = Number(rn.y ?? pos.y);
      const n = {
        id,
        label: String(rn.label ?? rn.name ?? id).trim() || id,
        role: roleRaw,
        color: String(rn.color || "").trim(),
        colorIndex: Number.isFinite(Number(rn.color_index ?? rn.colorIndex)) ? Number(rn.color_index ?? rn.colorIndex) : null,
        sublabel: String(rn.sublabel ?? rn.badge ?? rn.distance ?? rn.note ?? "").trim(),
        double: Boolean(rn.double || rn.final || rn.accepting || rn.terminal),
        group: String(rn.group ?? rn.set ?? rn.partition ?? "").trim(),
        x: Number.isFinite(gx) ? gx : NaN,
        y: Number.isFinite(gy) ? gy : NaN,
      };
      nodeMap.set(id, n);
      nodes.push(n);
    };

    rawNodes.forEach(addNode);

    const rawEdges = Array.isArray(s.edges) ? s.edges
      : (Array.isArray(s.arcs) ? s.arcs
        : (Array.isArray(s.links) ? s.links
          : (Array.isArray(s.transitions) ? s.transitions : [])));

    const edges = [];
    for (const re of rawEdges) {
      if (!re || typeof re !== "object") continue;
      const from = String(re.from ?? re.source ?? re.u ?? re.src ?? "").trim();
      const to = String(re.to ?? re.target ?? re.v ?? re.dst ?? "").trim();
      if (!from || !to) continue;
      if (!nodeMap.has(from)) addNode(from);
      if (!nodeMap.has(to)) addNode(to);
      const weightStr = re.weight !== undefined && re.weight !== null && String(re.weight).trim() !== ""
        ? String(re.weight).trim()
        : String(re.label ?? re.cost ?? re.capacity ?? "").trim();
      edges.push({
        from,
        to,
        label: weightStr,
        directed: re.directed !== undefined ? Boolean(re.directed) : directed,
        highlight: Boolean(re.highlight || re.critical || re.in_path || re.selected || re.mst),
        dashed: Boolean(re.dashed || re.virtual || re.fictive),
        color: String(re.color || "").trim(),
      });
    }

    // Détection automatique du layout le plus lisible
    let layout = String(s.layout || "").trim().toLowerCase();
    if (!["dag", "layered", "circular", "circle", "bipartite", "grid"].includes(layout)) {
      const groups = new Set(nodes.map((n) => n.group.toUpperCase()).filter(Boolean));
      if (groups.size === 2) {
        layout = "bipartite";
      } else if (directed && nodes.length >= 2) {
        // Si au moins un sommet a un degré entrant nul (racine/source -> DAG, arbre, jeu de Nim, PERT), vue Niveaux
        const inDeg = new Map(nodes.map((n) => [n.id, 0]));
        edges.forEach((e) => {
          if (e.from !== e.to) inDeg.set(e.to, (inDeg.get(e.to) || 0) + 1);
        });
        const hasRoot = [...inDeg.values()].some((d) => d === 0);
        layout = hasRoot ? "dag" : "circular";
      } else {
        layout = "circular";
      }
    }
    if (layout === "layered") layout = "dag";
    if (layout === "circle") layout = "circular";

    const legend = Array.isArray(s.legend)
      ? s.legend.filter((l) => l && typeof l === "object" && l.label).map((l) => ({
          label: String(l.label).trim(),
          color: String(l.color || "#334155").trim(),
        }))
      : [];

    return { title, directed, layout, nodes, edges, legend };
  }

  function computeTheoryGraphPositions(norm, forcedLayout = null) {
    const layout = forcedLayout || norm.layout || "circular";
    const nodes = norm.nodes;
    const edges = norm.edges;
    const nCount = nodes.length;

    // Largeur/hauteur de chaque sommet (cercle parfait si court, pilule arrondie si tuple ex. "(3, 2)")
    const dims = new Map();
    for (const n of nodes) {
      const len = n.label.length;
      const rx = len <= 3 ? 23 : Math.min(78, Math.max(28, len * 4.5 + 16));
      const ry = 22;
      dims.set(n.id, { rx, ry });
    }

    const pos = new Map();
    let svgW = 640;
    let svgH = 380;

    if (layout === "bipartite" && nCount >= 2) {
      const groups = [...new Set(nodes.map((n) => n.group || "A"))];
      const gA = groups[0];
      const leftNodes = nodes.filter((n) => (n.group || "A") === gA);
      const rightNodes = nodes.filter((n) => (n.group || "A") !== gA);
      const maxCol = Math.max(leftNodes.length, rightNodes.length, 1);
      const rowGap = 78;
      svgW = 580;
      svgH = Math.max(300, maxCol * rowGap + 110);
      leftNodes.forEach((n, i) => {
        const y = (svgH - (leftNodes.length - 1) * rowGap) / 2 + i * rowGap;
        pos.set(n.id, { x: 145, y, level: 0 });
      });
      rightNodes.forEach((n, i) => {
        const y = (svgH - (rightNodes.length - 1) * rowGap) / 2 + i * rowGap;
        pos.set(n.id, { x: svgW - 145, y, level: 1 });
      });
    } else if (layout === "dag" && nCount >= 2) {
      // Calcul robuste des niveaux topologiques (résistant aux cycles)
      const adj = new Map(nodes.map((n) => [n.id, []]));
      const parents = new Map(nodes.map((n) => [n.id, []]));
      const inDeg = new Map(nodes.map((n) => [n.id, 0]));
      for (const e of edges) {
        if (e.from === e.to) continue;
        adj.get(e.from)?.push(e.to);
        parents.get(e.to)?.push(e.from);
        inDeg.set(e.to, (inDeg.get(e.to) || 0) + 1);
      }

      const level = new Map();
      const queue = [];
      for (const n of nodes) {
        if ((inDeg.get(n.id) || 0) === 0 || n.role === "start") {
          level.set(n.id, 0);
          queue.push(n.id);
        }
      }
      if (!queue.length && nodes.length) {
        level.set(nodes[0].id, 0);
        queue.push(nodes[0].id);
      }

      // BFS borné (évite toute boucle infinie en présence de cycle)
      const maxSteps = nCount * (edges.length + 2) + 20;
      let steps = 0;
      while (queue.length && steps++ < maxSteps) {
        const u = queue.shift();
        const lu = level.get(u) || 0;
        for (const v of adj.get(u) || []) {
          const nextLvl = Math.min(nCount - 1, lu + 1);
          if (!level.has(v) || (nextLvl > level.get(v) && nextLvl < nCount)) {
            level.set(v, nextLvl);
            queue.push(v);
          }
        }
      }
      for (const n of nodes) {
        if (!level.has(n.id)) level.set(n.id, 0);
      }

      const layers = new Map();
      for (const n of nodes) {
        const l = level.get(n.id) || 0;
        if (!layers.has(l)) layers.set(l, []);
        layers.get(l).push(n);
      }
      const sortedLvls = [...layers.keys()].sort((a, b) => a - b);

      // Tri barycentrique léger pour limiter les croisements d'arêtes
      const orderIdx = new Map();
      sortedLvls.forEach((l, li) => {
        const list = layers.get(l);
        if (li > 0) {
          list.sort((a, b) => {
            const avg = (node) => {
              const ps = (parents.get(node.id) || []).filter((p) => orderIdx.has(p));
              if (!ps.length) return 999;
              return ps.reduce((acc, p) => acc + orderIdx.get(p), 0) / ps.length;
            };
            return avg(a) - avg(b);
          });
        }
        list.forEach((n, idx) => orderIdx.set(n.id, idx));
      });

      const maxRowWidth = Math.max(
        ...sortedLvls.map((l) => {
          const list = layers.get(l);
          return list.reduce((sum, n) => sum + dims.get(n.id).rx * 2 + 44, 0);
        }),
        420
      );
      const rowStep = 108;
      svgW = Math.max(580, Math.min(1080, maxRowWidth + 90));
      svgH = Math.max(320, sortedLvls.length * rowStep + 100);

      sortedLvls.forEach((l, li) => {
        const list = layers.get(l);
        const y = 66 + li * rowStep;
        const totalW = list.reduce((sum, n) => sum + dims.get(n.id).rx * 2, 0) + Math.max(0, list.length - 1) * 44;
        let curX = (svgW - totalW) / 2;
        list.forEach((n) => {
          const rx = dims.get(n.id).rx;
          pos.set(n.id, { x: curX + rx, y, level: li });
          curX += rx * 2 + 44;
        });
      });
    } else {
      // Layout circulaire élégant (Dijkstra, Kruskal/Prim, coloriage, Markov, cycles)
      const radiusX = Math.max(125, Math.min(245, nCount * 30 + 60));
      const radiusY = Math.max(108, Math.min(195, nCount * 24 + 48));
      svgW = Math.max(560, radiusX * 2 + 210);
      svgH = Math.max(360, radiusY * 2 + 190);
      const cx = svgW / 2;
      const cy = svgH / 2 - 6;
      nodes.forEach((n, i) => {
        const angle = -Math.PI / 2 + (2 * Math.PI * i) / Math.max(1, nCount);
        pos.set(n.id, {
          x: cx + Math.cos(angle) * radiusX,
          y: cy + Math.sin(angle) * radiusY,
          level: 0,
        });
      });
    }

    return { pos, dims, svgW, svgH, layout };
  }

  function renderTheoryGraphSvg(spec, forcedLayout = null) {
    const norm = normalizeTheoryGraphSpec(spec);
    const { pos, dims, svgW, svgH, layout } = computeTheoryGraphPositions(norm, forcedLayout);
    const legendExtra = norm.legend.length ? 40 : 0;
    const finalH = svgH + legendExtra;

    const uid = ++gtSeq;
    const sans = "system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif";
    const mono = "ui-monospace, SFMono-Regular, Consolas, monospace";

    // Repère les arêtes bidirectionnelles et multiples pour les courber proprement
    const pairDirected = new Set(norm.edges.map((e) => `${e.from}->${e.to}`));
    const pairCounts = new Map();
    const pairSeen = new Map();
    norm.edges.forEach((e) => {
      const k = [e.from, e.to].sort().join("::");
      pairCounts.set(k, (pairCounts.get(k) || 0) + 1);
    });

    // Helper : point d'intersection exact sur l'ellipse/pilule du sommet
    const borderPoint = (cx, cy, rx, ry, ux, uy, extraPad = 0) => {
      const denom = Math.hypot(ux / (rx + extraPad), uy / (ry + extraPad)) || 1;
      return [cx + ux / denom, cy + uy / denom];
    };

    const edgeSvg = [];
    const customMarkers = new Map();
    const ensureMarker = (color) => {
      const key = color.replace(/[^a-z0-9]/gi, "");
      const id = `gt-arr-${uid}-${key}`;
      if (!customMarkers.has(id)) {
        customMarkers.set(
          id,
          `<marker id="${id}" viewBox="0 0 10 10" refX="8.5" refY="5" markerWidth="7.5" markerHeight="7.5" orient="auto-start-reverse"><path d="M 1 1.5 L 9 5 L 1 8.5 z" fill="${color}" /></marker>`
        );
      }
      return id;
    };

    for (const e of norm.edges) {
      const pA = pos.get(e.from);
      const pB = pos.get(e.to);
      const dA = dims.get(e.from);
      const dB = dims.get(e.to);
      if (!pA || !pB || !dA || !dB) continue;

      const strokeCol = e.color || (e.highlight ? "#2563eb" : "#475569");
      const strokeW = e.highlight ? 2.7 : 1.7;
      const dashAttr = e.dashed ? ' stroke-dasharray="6 4"' : "";
      const markerAttr = e.directed ? ` marker-end="url(#${ensureMarker(strokeCol)})"` : "";

      // Boucle réflexive A -> A
      if (e.from === e.to) {
        const sx = pA.x - 12;
        const sy = pA.y - dA.ry;
        const ex = pA.x + 12;
        const ey = pA.y - dA.ry - 2;
        edgeSvg.push(
          `<path d="M ${sx.toFixed(1)} ${sy.toFixed(1)} C ${(pA.x - 30).toFixed(1)} ${(pA.y - dA.ry - 42).toFixed(1)} ${(pA.x + 30).toFixed(1)} ${(pA.y - dA.ry - 42).toFixed(1)} ${ex.toFixed(1)} ${ey.toFixed(1)}" fill="none" stroke="${strokeCol}" stroke-width="${strokeW}"${dashAttr}${markerAttr} />`
        );
        if (e.label) {
          const lx = pA.x;
          const ly = pA.y - dA.ry - 34;
          const lw = Math.max(22, e.label.length * 6.5 + 10);
          edgeSvg.push(`<rect x="${(lx - lw / 2).toFixed(1)}" y="${(ly - 9).toFixed(1)}" width="${lw.toFixed(1)}" height="17" rx="8" fill="#ffffff" stroke="${e.highlight ? "#93c5fd" : "#cbd5e1"}" stroke-width="1" />`);
          edgeSvg.push(`<text x="${lx.toFixed(1)}" y="${(ly + 3).toFixed(1)}" text-anchor="middle" font-family="${mono}" font-size="10.5" font-weight="700" fill="${e.highlight ? "#1d4ed8" : "#1e293b"}">${escapeXmlAttr(e.label)}</text>`);
        }
        continue;
      }

      const dx = pB.x - pA.x;
      const dy = pB.y - pA.y;
      const dist = Math.hypot(dx, dy) || 1;
      const ux = dx / dist;
      const uy = dy / dist;
      const nx = -uy;
      const ny = ux;

      // Détermine la courbure (bidirectionnel, multi-arêtes, ou arc sautant >=2 niveaux en DAG)
      const pk = [e.from, e.to].sort().join("::");
      const totalPair = pairCounts.get(pk) || 1;
      const seenIdx = pairSeen.get(pk) || 0;
      pairSeen.set(pk, seenIdx + 1);

      let curve = 0;
      const hasReverse = pairDirected.has(`${e.to}->${e.from}`);
      if (hasReverse && e.directed) {
        curve = 28;
      } else if (totalPair > 1) {
        curve = (seenIdx - (totalPair - 1) / 2) * 32;
      } else if (layout === "dag" && Math.abs((pB.level || 0) - (pA.level || 0)) >= 2) {
        curve = pA.x <= svgW / 2 ? -34 : 34;
      }

      const [x1, y1] = borderPoint(pA.x, pA.y, dA.rx, dA.ry, ux, uy, 2);
      const [x2, y2] = borderPoint(pB.x, pB.y, dB.rx, dB.ry, -ux, -uy, e.directed ? 4 : 2);
      const qx = (x1 + x2) / 2 + nx * curve;
      const qy = (y1 + y2) / 2 + ny * curve;

      if (Math.abs(curve) < 1) {
        edgeSvg.push(`<line x1="${x1.toFixed(1)}" y1="${y1.toFixed(1)}" x2="${x2.toFixed(1)}" y2="${y2.toFixed(1)}" stroke="${strokeCol}" stroke-width="${strokeW}"${dashAttr}${markerAttr} stroke-linecap="round" />`);
      } else {
        edgeSvg.push(`<path d="M ${x1.toFixed(1)} ${y1.toFixed(1)} Q ${qx.toFixed(1)} ${qy.toFixed(1)} ${x2.toFixed(1)} ${y2.toFixed(1)}" fill="none" stroke="${strokeCol}" stroke-width="${strokeW}"${dashAttr}${markerAttr} stroke-linecap="round" />`);
      }

      if (e.label) {
        // Point exact à t = 0.5 sur la courbe quadratique Bézier
        const lx = 0.25 * x1 + 0.5 * qx + 0.25 * x2;
        const ly = 0.25 * y1 + 0.5 * qy + 0.25 * y2;
        const lw = Math.max(22, e.label.length * 6.4 + 12);
        edgeSvg.push(`<rect x="${(lx - lw / 2).toFixed(1)}" y="${(ly - 9).toFixed(1)}" width="${lw.toFixed(1)}" height="18" rx="9" fill="${e.highlight ? "#eff6ff" : "#ffffff"}" stroke="${e.highlight ? "#60a5fa" : "#cbd5e1"}" stroke-width="1" />`);
        edgeSvg.push(`<text x="${lx.toFixed(1)}" y="${(ly + 3.5).toFixed(1)}" text-anchor="middle" font-family="${mono}" font-size="10.5" font-weight="700" fill="${e.highlight ? "#1d4ed8" : "#1e293b"}">${escapeXmlAttr(e.label)}</text>`);
      }
    }

    // Sommets
    const nodeSvg = [];
    for (const n of norm.nodes) {
      const p = pos.get(n.id);
      const d = dims.get(n.id);
      if (!p || !d) continue;

      let st = GT_ROLE_STYLES[n.role] || GT_ROLE_STYLES.neutral;
      if (n.colorIndex !== null) {
        st = GT_COLOR_PALETTE[Math.abs(n.colorIndex) % GT_COLOR_PALETTE.length];
      } else if (n.color && /^#[0-9a-f]{3,8}$/i.test(n.color)) {
        st = { fill: n.color, stroke: "#0f172a", text: "#0f172a" };
      }

      const isCircle = d.rx <= 24;
      if (isCircle) {
        nodeSvg.push(`<circle cx="${p.x.toFixed(1)}" cy="${p.y.toFixed(1)}" r="${d.rx}" fill="${st.fill}" stroke="${st.stroke}" stroke-width="2.2" />`);
        if (n.double) {
          nodeSvg.push(`<circle cx="${p.x.toFixed(1)}" cy="${p.y.toFixed(1)}" r="${d.rx - 4.5}" fill="none" stroke="${st.stroke}" stroke-width="1.3" />`);
        }
      } else {
        const w = d.rx * 2;
        const h = d.ry * 2;
        nodeSvg.push(`<rect x="${(p.x - d.rx).toFixed(1)}" y="${(p.y - d.ry).toFixed(1)}" width="${w.toFixed(1)}" height="${h.toFixed(1)}" rx="22" fill="${st.fill}" stroke="${st.stroke}" stroke-width="2.2" />`);
        if (n.double) {
          nodeSvg.push(`<rect x="${(p.x - d.rx + 4).toFixed(1)}" y="${(p.y - d.ry + 4).toFixed(1)}" width="${(w - 8).toFixed(1)}" height="${(h - 8).toFixed(1)}" rx="18" fill="none" stroke="${st.stroke}" stroke-width="1.3" />`);
        }
      }

      nodeSvg.push(`<text x="${p.x.toFixed(1)}" y="${(p.y + 4.5).toFixed(1)}" text-anchor="middle" font-family="${sans}" font-size="13" font-weight="700" fill="${st.text}">${escapeXmlAttr(n.label)}</text>`);

      if (n.sublabel) {
        const sw = Math.max(30, n.sublabel.length * 6.1 + 12);
        const sy = p.y + d.ry + 12;
        nodeSvg.push(`<rect x="${(p.x - sw / 2).toFixed(1)}" y="${(sy - 8.5).toFixed(1)}" width="${sw.toFixed(1)}" height="16" rx="8" fill="#f8fafc" stroke="${st.stroke}" stroke-opacity="0.45" stroke-width="1" />`);
        nodeSvg.push(`<text x="${p.x.toFixed(1)}" y="${(sy + 3).toFixed(1)}" text-anchor="middle" font-family="${mono}" font-size="9.5" font-weight="700" fill="${st.text}">${escapeXmlAttr(n.sublabel)}</text>`);
      }
    }

    // Légende optionnelle en bas
    const legendSvg = [];
    if (norm.legend.length) {
      const ly = finalH - 22;
      legendSvg.push(`<line x1="18" y1="${ly - 16}" x2="${svgW - 18}" y2="${ly - 16}" stroke="#e2e8f0" stroke-width="1" />`);
      let lx = 26;
      for (const item of norm.legend) {
        const col = /^#[0-9a-f]{3,8}$/i.test(item.color) ? item.color : "#334155";
        legendSvg.push(`<circle cx="${lx}" cy="${ly}" r="5.5" fill="${col}" />`);
        legendSvg.push(`<text x="${lx + 11}" y="${ly + 3.5}" font-family="${sans}" font-size="11" font-weight="600" fill="#334155">${escapeXmlAttr(item.label)}</text>`);
        lx += 28 + item.label.length * 6.4;
      }
    }

    const titleSafe = escapeXmlAttr(norm.title);
    return [
      `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${svgW} ${finalH}" width="${svgW}" height="${finalH}" role="img" aria-label="${titleSafe}" class="circuit-svg gt-svg">`,
      `<defs>${[...customMarkers.values()].join("")}</defs>`,
      `<rect x="0" y="0" width="${svgW}" height="${finalH}" rx="10" fill="#ffffff" />`,
      ...edgeSvg,
      ...nodeSvg,
      ...legendSvg,
      "</svg>",
    ].join("");
  }

  function createTheoryGraphCard(spec) {
    const norm = normalizeTheoryGraphSpec(spec);
    const title = norm.title || "Graphe — Théorie des Graphes";
    const hasNodes = norm.nodes.length > 0;
    let currentLayout = norm.layout || "dag";
    const jsonSource = JSON.stringify(spec, null, 2);

    const card = document.createElement("div");
    card.className = "viz-card mermaid-card circuit-card gt-card";

    const head = document.createElement("div");
    head.className = "viz-head";
    const titles = document.createElement("div");
    const hTitle = document.createElement("div");
    hTitle.className = "viz-title";
    hTitle.textContent = title;
    const hSub = document.createElement("div");
    hSub.className = "viz-subtitle";
    hSub.textContent = hasNodes
      ? `Théorie des Graphes · ${norm.directed ? "Orienté" : "Non orienté"} · ${norm.nodes.length} sommets · ${norm.edges.length} ${norm.directed ? "arcs" : "arêtes"}`
      : "Théorie des Graphes";
    titles.append(hTitle, hSub);

    const actions = document.createElement("div");
    actions.className = "viz-head-actions";
    const layoutBtn = document.createElement("button");
    layoutBtn.type = "button";
    layoutBtn.className = "mermaid-act-pill";
    layoutBtn.textContent = currentLayout === "circular" ? "Vue Niveaux" : "Vue Circulaire";

    const expandBtn = document.createElement("button");
    expandBtn.type = "button";
    expandBtn.className = "mermaid-act-pill";
    expandBtn.textContent = "Agrandir";

    const codeBtn = document.createElement("button");
    codeBtn.type = "button";
    codeBtn.className = "mermaid-act-pill";
    codeBtn.textContent = "Données";

    const svgBtn = document.createElement("button");
    svgBtn.type = "button";
    svgBtn.className = "mermaid-act-pill";
    svgBtn.textContent = "SVG";

    const pngBtn = document.createElement("button");
    pngBtn.type = "button";
    pngBtn.className = "mermaid-act-pill";
    pngBtn.textContent = "PNG";

    if (hasNodes) {
      actions.append(layoutBtn, expandBtn, codeBtn, svgBtn, pngBtn);
    } else {
      actions.append(codeBtn);
    }
    head.append(titles, actions);
    card.appendChild(head);

    const stage = document.createElement("div");
    stage.className = "mermaid-stage circuit-stage gt-stage";
    if (hasNodes) {
      stage.innerHTML = renderTheoryGraphSvg(norm, currentLayout);
    } else {
      const fb = document.createElement("div");
      fb.className = "mermaid-fallback";
      fb.textContent = "Aucun sommet n'a été trouvé dans ce graphe. Clique sur « Données » pour inspecter le JSON ou demande à Sekou de le régénérer.";
      stage.appendChild(fb);
    }
    card.appendChild(stage);

    const touchHint = document.createElement("div");
    touchHint.className = "diagram-touch-hint";
    touchHint.textContent = "Glisse ↔ pour parcourir · Appuie sur le graphe pour zoomer";
    if (hasNodes) card.appendChild(touchHint);

    layoutBtn.addEventListener("click", () => {
      currentLayout = currentLayout === "circular" ? "dag" : "circular";
      layoutBtn.textContent = currentLayout === "circular" ? "Vue Niveaux" : "Vue Circulaire";
      stage.innerHTML = renderTheoryGraphSvg(norm, currentLayout);
    });

    let tapStart = null;
    stage.addEventListener("touchstart", (e) => {
      const t = e.touches && e.touches[0];
      tapStart = t ? { x: t.clientX, y: t.clientY } : null;
    }, { passive: true });
    stage.addEventListener("touchend", (e) => {
      const t = e.changedTouches && e.changedTouches[0];
      if (!tapStart || !t) return;
      if (Math.hypot(t.clientX - tapStart.x, t.clientY - tapStart.y) < 10) {
        openMermaidLightbox(stage.innerHTML, title);
      }
      tapStart = null;
    }, { passive: true });

    const sourceBox = document.createElement("pre");
    sourceBox.className = "md-pre mermaid-source";
    sourceBox.hidden = true;
    const sourceCode = document.createElement("code");
    sourceCode.textContent = jsonSource;
    sourceBox.appendChild(sourceCode);
    card.appendChild(sourceBox);

    codeBtn.addEventListener("click", () => {
      sourceBox.hidden = !sourceBox.hidden;
      codeBtn.textContent = sourceBox.hidden ? "Données" : "Masquer";
    });
    expandBtn.addEventListener("click", () => openMermaidLightbox(stage.innerHTML, title));
    svgBtn.addEventListener("click", () => {
      const blob = new Blob([stage.innerHTML], { type: "image/svg+xml;charset=utf-8" });
      const u = URL.createObjectURL(blob);
      downloadDataUrl(u, "graphe_theorie_sekou.svg");
      setTimeout(() => URL.revokeObjectURL(u), 1000);
    });
    pngBtn.addEventListener("click", () => exportSvgAsPng(stage.querySelector("svg"), "graphe_theorie_sekou.png"));

    return card;
  }

  // ===== MOTEUR GRAPHIQUE NATIF MERISE MCT (Formalisme exact ESP Dakar / Pr. Samba DIAW) =====
  let mctSeq = 0;

  function wrapSvgTextLines(text, maxChars = 22, maxLines = 3) {
    const clean = String(text || "").replace(/\s+/g, " ").trim();
    if (!clean) return [""];
    const words = clean.split(" ");
    const lines = [];
    let cur = "";
    for (const w of words) {
      if (!cur) {
        cur = w;
      } else if ((cur.length + 1 + w.length) <= maxChars) {
        cur += " " + w;
      } else {
        lines.push(cur);
        cur = w;
        if (lines.length >= maxLines - 1) break;
      }
    }
    if (cur) {
      const restIdx = words.indexOf(cur.split(" ")[0]);
      if (lines.length === maxLines - 1 && restIdx !== -1) {
        // Garde la fin sur la dernière ligne sans perte silencieuse courte
        lines.push(cur);
      } else {
        lines.push(cur);
      }
    }
    // Recalcule proprement si on a coupé avant la fin des mots
    const joinedLen = lines.join(" ").length;
    if (joinedLen < clean.length && lines.length === maxLines) {
      const rebuilt = [];
      let line = "";
      for (const w of words) {
        if (!line) line = w;
        else if (line.length + 1 + w.length <= maxChars || rebuilt.length >= maxLines - 1) line += " " + w;
        else {
          rebuilt.push(line);
          line = w;
        }
      }
      if (line) rebuilt.push(line);
      return rebuilt;
    }
    return lines;
  }

  function normalizeMctSpec(rawSpec) {
    let s = rawSpec && typeof rawSpec === "object" ? rawSpec : {};
    if (!Array.isArray(s.operations) && !Array.isArray(s.opérations)) {
      if (s.mct && typeof s.mct === "object") s = s.mct;
    }

    const title = String(s.title || s.name || s.titre || "MCT — Modèle Conceptuel des Traitements").trim();
    const rawEvents = Array.isArray(s.events) ? s.events
      : (Array.isArray(s.evenements) ? s.evenements
        : (Array.isArray(s.événements) ? s.événements : []));

    const eventsMap = new Map();
    const events = [];
    const registerEvent = (re, defaultType = "internal") => {
      if (typeof re === "string") {
        const id = re.trim();
        if (!id) return null;
        if (eventsMap.has(id)) return eventsMap.get(id);
        const isExt = /^ext/i.test(id);
        const ev = {
          id,
          code: id,
          label: id,
          type: isExt ? "external" : defaultType,
        };
        eventsMap.set(id, ev);
        events.push(ev);
        return ev;
      }
      if (!re || typeof re !== "object") return null;
      const id = String(re.id || re.code || re.name || re.label || "").trim();
      if (!id) return null;
      if (eventsMap.has(id)) return eventsMap.get(id);
      const rawType = String(re.type || re.kind || re.category || "").trim().toLowerCase();
      const isExt = rawType.includes("ext") || rawType.includes("declench") || rawType.includes("déclench")
        || (!rawType && /^ext/i.test(String(re.code || id)));
      const code = String(re.code || id).trim();
      const label = String(re.label || re.name || re.nom || re.title || id).trim();
      const ev = {
        id,
        code,
        label,
        type: isExt ? "external" : "internal",
      };
      eventsMap.set(id, ev);
      events.push(ev);
      return ev;
    };

    rawEvents.forEach((re) => registerEvent(re, "internal"));

    const rawOps = Array.isArray(s.operations) ? s.operations
      : (Array.isArray(s.opérations) ? s.opérations
        : (Array.isArray(s.ops) ? s.ops : []));

    const operations = [];
    rawOps.forEach((ro, idx) => {
      if (!ro || typeof ro !== "object") return;
      const id = String(ro.id || ro.code || `OP${idx + 1}`).trim();
      const name = String(ro.name || ro.nom || ro.title || ro.label || `Opération ${idx + 1}`).trim();

      const rawInputs = Array.isArray(ro.inputs) ? ro.inputs
        : (Array.isArray(ro.entrees) ? ro.entrees
          : (Array.isArray(ro.entrées) ? ro.entrées
            : (Array.isArray(ro.triggers) ? ro.triggers : (ro.input ? [ro.input] : []))));
      const inputs = [];
      rawInputs.forEach((inp) => {
        const ev = registerEvent(inp, "external");
        if (ev && !inputs.includes(ev.id)) inputs.push(ev.id);
      });

      const defaultSync = inputs
        .map((eid) => eventsMap.get(eid)?.code || eid)
        .join(" et ");
      const sync = String(ro.sync || ro.synchronisation || ro.synchronization || defaultSync || "Toujours").trim();
      const syncCondition = String(ro.sync_condition || ro.syncCondition || ro.condition_emission || ro.condition || "").trim();

      const rawActions = Array.isArray(ro.actions) ? ro.actions
        : (Array.isArray(ro.tasks) ? ro.tasks
          : (Array.isArray(ro.taches) ? ro.taches
            : (typeof ro.actions === "string" ? ro.actions.split("\n") : [])));
      const actions = rawActions.map((a) => String(a || "").trim()).filter(Boolean);
      if (!actions.length) actions.push(name);

      const rawRules = Array.isArray(ro.rules) ? ro.rules
        : (Array.isArray(ro.regles) ? ro.regles
          : (Array.isArray(ro.regles_emission) ? ro.regles_emission
            : (Array.isArray(ro.emission_rules) ? ro.emission_rules : [])));

      const rules = [];
      for (const rr of rawRules) {
        if (!rr || typeof rr !== "object") continue;
        const rLabel = String(rr.label || rr.name || rr.condition || rr.regle || "Toujours").trim() || "Toujours";
        const rOutsRaw = Array.isArray(rr.outputs) ? rr.outputs
          : (Array.isArray(rr.sorties) ? rr.sorties
            : (Array.isArray(rr.results) ? rr.results
              : (rr.output ? [rr.output] : (rr.sortie ? [rr.sortie] : (rr.result ? [rr.result] : [])))));
        const rOuts = [];
        rOutsRaw.forEach((out) => {
          const ev = registerEvent(out, "internal");
          if (ev && !rOuts.includes(ev.id)) rOuts.push(ev.id);
        });
        rules.push({ label: rLabel, outputs: rOuts });
      }

      if (!rules.length) {
        const fallbackOuts = Array.isArray(ro.outputs) ? ro.outputs : (Array.isArray(ro.sorties) ? ro.sorties : []);
        const outs = [];
        fallbackOuts.forEach((o) => {
          const ev = registerEvent(o, "internal");
          if (ev) outs.push(ev.id);
        });
        rules.push({ label: "Toujours", outputs: outs });
      }

      operations.push({ id, name, inputs, sync, syncCondition, actions, rules });
    });

    return { title, events, eventsMap, operations };
  }

  function renderMctSvg(spec, filterOpIndex = null) {
    const norm = normalizeMctSpec(spec);
    const ops = filterOpIndex !== null && norm.operations[filterOpIndex]
      ? [norm.operations[filterOpIndex]]
      : norm.operations;
    const isSingleView = filterOpIndex !== null && ops.length === 1;

    const uid = ++mctSeq;
    const sans = "system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif";
    const fillLav = "#aeb5ff";
    const strokeLav = "#4e569b";
    const redInk = "#dc2626";
    const darkInk = "#0f172a";

    // Constantes géométriques fidèles aux slides Pr. Samba DIAW
    const evRx = 86;
    const evRy = 34;
    const opW = 356;
    const triHalfW = 74;
    const triH = 38;
    const centerX = 360;

    let extraRightForCond = 0;
    for (const op of ops) {
      if (op.syncCondition) {
        const condW = Math.min(280, op.syncCondition.length * 6.8 + 20);
        extraRightForCond = Math.max(extraRightForCond, condW);
      }
    }

    const svgW = Math.max(720, centerX + Math.max(opW / 2 + 120, triHalfW + 30 + extraRightForCond + 60));

    const drawnEvents = new Map(); // eventId -> { cx, cy, rx, ry, ev }
    const shapesSvg = [];
    const arrowsSvg = [];

    const drawEventOval = (ev, cx, cy) => {
      const isExt = ev.type === "external";
      const dash = isExt ? ' stroke-dasharray="8 5"' : "";
      const labelLines = wrapSvgTextLines(ev.label, 21, 2);
      const codeStr = ev.code && ev.code.toLowerCase() !== ev.label.toLowerCase() ? `(${ev.code})` : "";
      const totalLines = labelLines.length + (codeStr ? 1 : 0);
      const ry = totalLines >= 3 ? 38 : evRy;
      const rx = Math.max(evRx, Math.min(114, Math.max(...labelLines.map((l) => l.length)) * 4.5 + 28));

      shapesSvg.push(
        `<ellipse cx="${cx.toFixed(1)}" cy="${cy.toFixed(1)}" rx="${rx.toFixed(1)}" ry="${ry.toFixed(1)}" fill="${fillLav}" stroke="${strokeLav}" stroke-width="${isExt ? 2.6 : 2.1}"${dash} class="mct-event mct-${ev.type}" />`
      );
      const lineH = 15;
      const startY = cy - ((totalLines - 1) * lineH) / 2 + 4;
      labelLines.forEach((ln, idx) => {
        shapesSvg.push(
          `<text x="${cx.toFixed(1)}" y="${(startY + idx * lineH).toFixed(1)}" text-anchor="middle" font-family="${sans}" font-size="12.5" font-weight="600" fill="${darkInk}">${escapeXmlAttr(ln)}</text>`
        );
      });
      if (codeStr) {
        shapesSvg.push(
          `<text x="${cx.toFixed(1)}" y="${(startY + labelLines.length * lineH).toFixed(1)}" text-anchor="middle" font-family="${sans}" font-size="12.5" font-weight="700" fill="${redInk}">${escapeXmlAttr(codeStr)}</text>`
        );
      }
      const rec = { cx, cy, rx, ry, ev };
      drawnEvents.set(ev.id, rec);
      return rec;
    };

    const drawArrowLine = (pts) => {
      const str = pts.map((p) => `${p[0].toFixed(1)},${p[1].toFixed(1)}`).join(" ");
      arrowsSvg.push(
        `<polyline points="${str}" fill="none" stroke="#111827" stroke-width="1.9" stroke-linejoin="round" stroke-linecap="round" marker-end="url(#mct-arr-${uid})" />`
      );
    };

    let curY = 56;
    let rightLoopTrack = 0;
    let leftLoopTrack = 0;

    for (let oi = 0; oi < ops.length; oi++) {
      const op = ops[oi];

      // 1. Place au-dessus de l'opération les événements d'entrée non encore dessinés
      const missingInputs = op.inputs.filter((eid) => !drawnEvents.has(eid));
      if (missingInputs.length) {
        const count = missingInputs.length;
        const gapX = 215;
        const startX = centerX - ((count - 1) * gapX) / 2;
        missingInputs.forEach((eid, idx) => {
          const ev = norm.eventsMap.get(eid) || { id: eid, code: eid, label: eid, type: "external" };
          drawEventOval(ev, startX + idx * gapX, curY);
        });
        curY += 74;
      } else {
        curY += 24;
      }

      // 2. Triangle de synchronisation inversé ▼ + condition d'émission rouge à droite
      const triTopY = curY;
      const triBotY = triTopY + triH;
      const syncW = Math.max(triHalfW, Math.min(130, op.sync.length * 4.6 + 34));
      shapesSvg.push(
        `<polygon points="${(centerX - syncW).toFixed(1)},${triTopY.toFixed(1)} ${(centerX + syncW).toFixed(1)},${triTopY.toFixed(1)} ${centerX.toFixed(1)},${triBotY.toFixed(1)}" fill="${fillLav}" stroke="${strokeLav}" stroke-width="2" stroke-linejoin="round" class="mct-sync" />`
      );
      shapesSvg.push(
        `<text x="${centerX.toFixed(1)}" y="${(triTopY + 18).toFixed(1)}" text-anchor="middle" font-family="${sans}" font-size="12.5" font-weight="700" fill="${redInk}">${escapeXmlAttr(op.sync)}</text>`
      );

      if (op.syncCondition) {
        const condLines = wrapSvgTextLines(op.syncCondition, 36, 2);
        condLines.forEach((cl, ci) => {
          shapesSvg.push(
            `<text x="${(centerX + syncW + 12).toFixed(1)}" y="${(triTopY + 18 + ci * 15).toFixed(1)}" font-family="${sans}" font-size="11.8" font-weight="700" fill="${redInk}">${escapeXmlAttr(cl)}</text>`
          );
        });
      }

      // Flèches des événements d'entrée vers le bord haut du triangle ▼
      op.inputs.forEach((eid, idx) => {
        const rec = drawnEvents.get(eid);
        if (!rec) return;
        const targetX = op.inputs.length === 1
          ? centerX
          : centerX + ((idx / Math.max(1, op.inputs.length - 1)) - 0.5) * (syncW * 0.9);
        const startY = rec.cy + rec.ry + 2;
        if (triTopY - startY <= 115 && Math.abs(rec.cx - targetX) <= 230) {
          drawArrowLine([[rec.cx, startY], [targetX, triTopY - 2]]);
        } else {
          // Événement venant d'une opération plus haut -> coude orthogonal propre
          const elbowY = triTopY - 18;
          drawArrowLine([[rec.cx, startY], [rec.cx, elbowY], [targetX, elbowY], [targetX, triTopY - 2]]);
        }
      });

      // 3. Bloc Opération en 3 compartiments (Nom / Actions / Règles d'émission)
      const opTopY = triBotY + 4;
      const opX = centerX - opW / 2;

      const headerTitle = op.name.toUpperCase().startsWith(op.id.toUpperCase())
        ? op.name
        : `${op.id}: ${op.name}`;
      const headerLines = wrapSvgTextLines(headerTitle, 38, 2);
      const headerH = 18 + headerLines.length * 18;

      // Actions numérotées
      const formattedActionLines = [];
      op.actions.forEach((act, ai) => {
        const prefixed = /^\d+[.)]\s+/.test(act) ? act : `${ai + 1}. ${act}`;
        const wrapped = wrapSvgTextLines(prefixed, 42, 2);
        wrapped.forEach((wl, wi) => formattedActionLines.push({ text: wl, indent: wi > 0 }));
      });
      const actionsH = Math.max(46, 20 + formattedActionLines.length * 18);

      // Compartiment règles d'émission
      const ruleCount = Math.max(1, op.rules.length);
      const ruleW = opW / ruleCount;
      const ruleWrapped = op.rules.map((r) => wrapSvgTextLines(r.label, Math.max(12, Math.floor(ruleW / 7.2)), 2));
      const maxRuleLines = Math.max(...ruleWrapped.map((l) => l.length), 1);
      const rulesH = 22 + maxRuleLines * 17;

      const opTotalH = headerH + actionsH + rulesH;
      const opBotY = opTopY + opTotalH;

      shapesSvg.push(`<g class="mct-operation">`);
      shapesSvg.push(`<rect x="${opX.toFixed(1)}" y="${opTopY.toFixed(1)}" width="${opW}" height="${opTotalH}" fill="${fillLav}" stroke="${strokeLav}" stroke-width="2" />`);
      // Séparateurs horizontaux entre les 3 compartiments
      shapesSvg.push(`<line x1="${opX.toFixed(1)}" y1="${(opTopY + headerH).toFixed(1)}" x2="${(opX + opW).toFixed(1)}" y2="${(opTopY + headerH).toFixed(1)}" stroke="${strokeLav}" stroke-width="1.5" />`);
      shapesSvg.push(`<line x1="${opX.toFixed(1)}" y1="${(opTopY + headerH + actionsH).toFixed(1)}" x2="${(opX + opW).toFixed(1)}" y2="${(opTopY + headerH + actionsH).toFixed(1)}" stroke="${strokeLav}" stroke-width="1.5" />`);

      // Texte en-tête OP
      headerLines.forEach((hl, hi) => {
        shapesSvg.push(`<text x="${(opX + 14).toFixed(1)}" y="${(opTopY + 22 + hi * 18).toFixed(1)}" font-family="${sans}" font-size="14" font-weight="700" fill="${darkInk}">${escapeXmlAttr(hl)}</text>`);
      });

      // Texte actions numérotées
      formattedActionLines.forEach((al, ai) => {
        const ax = opX + (al.indent ? 30 : 16);
        const ay = opTopY + headerH + 22 + ai * 18;
        shapesSvg.push(`<text x="${ax.toFixed(1)}" y="${ay.toFixed(1)}" font-family="${sans}" font-size="13" font-weight="500" fill="${darkInk}">${escapeXmlAttr(al.text)}</text>`);
      });

      // Cases des règles d'émission + séparateurs verticaux
      const rulesTopY = opTopY + headerH + actionsH;
      op.rules.forEach((r, ri) => {
        if (ri > 0) {
          const sx = opX + ri * ruleW;
          shapesSvg.push(`<line x1="${sx.toFixed(1)}" y1="${rulesTopY.toFixed(1)}" x2="${sx.toFixed(1)}" y2="${opBotY.toFixed(1)}" stroke="${strokeLav}" stroke-width="1.5" />`);
        }
        const rcx = opX + (ri + 0.5) * ruleW;
        const lines = ruleWrapped[ri];
        const rStartY = rulesTopY + (rulesH - (lines.length - 1) * 16) / 2 + 4;
        lines.forEach((rl, li) => {
          shapesSvg.push(`<text x="${rcx.toFixed(1)}" y="${(rStartY + li * 16).toFixed(1)}" text-anchor="middle" font-family="${sans}" font-size="13" font-weight="600" fill="${darkInk}">${escapeXmlAttr(rl)}</text>`);
        });
      });
      shapesSvg.push(`</g>`);

      // 4. Événements résultats (nouveaux dessinés dessous, existants reliés par flèche de retour orthogonale propre !)
      const newOutputs = [];
      op.rules.forEach((r, ri) => {
        const rcx = opX + (ri + 0.5) * ruleW;
        r.outputs.forEach((outId) => {
          if (!drawnEvents.has(outId) && !newOutputs.some((x) => x.id === outId)) {
            newOutputs.push({ id: outId, prefX: rcx });
          }
        });
      });

      const outRowY = opBotY + 86;
      if (newOutputs.length) {
        if (newOutputs.length === 1) {
          const ev = norm.eventsMap.get(newOutputs[0].id) || { id: newOutputs[0].id, code: newOutputs[0].id, label: newOutputs[0].id, type: "internal" };
          drawEventOval(ev, newOutputs[0].prefX, outRowY);
        } else {
          const gapOut = Math.max(220, Math.min(280, (svgW - 180) / newOutputs.length));
          const startOutX = centerX - ((newOutputs.length - 1) * gapOut) / 2;
          newOutputs.forEach((item, idx) => {
            const ev = norm.eventsMap.get(item.id) || { id: item.id, code: item.id, label: item.id, type: "internal" };
            drawEventOval(ev, startOutX + idx * gapOut, outRowY);
          });
        }
      }

      // Flèches sortant de chaque case de règle d'émission vers ses événements résultats
      op.rules.forEach((r, ri) => {
        const rcx = opX + (ri + 0.5) * ruleW;
        r.outputs.forEach((outId) => {
          const targetRec = drawnEvents.get(outId);
          if (!targetRec) return;
          if (targetRec.cy > opBotY) {
            // Sortie normale vers le bas
            drawArrowLine([[rcx, opBotY], [targetRec.cx, targetRec.cy - targetRec.ry - 2]]);
          } else {
            // Boucle de retour vers un événement déjà dessiné plus haut (ex: OP2 NON Complet -> int 2, OP2 Complet -> int 1)
            const goRight = targetRec.cx >= centerX - 10;
            const dropY = opBotY + 26 + (goRight ? rightLoopTrack : leftLoopTrack) * 14;
            if (goRight) {
              const railX = Math.min(svgW - 24, Math.max(opX + opW + 44, targetRec.cx + targetRec.rx + 28) + (rightLoopTrack++) * 22);
              drawArrowLine([
                [rcx, opBotY],
                [rcx, dropY],
                [railX, dropY],
                [railX, targetRec.cy],
                [targetRec.cx + targetRec.rx + 3, targetRec.cy],
              ]);
            } else {
              const railX = Math.max(24, Math.min(opX - 44, targetRec.cx - targetRec.rx - 28) - (leftLoopTrack++) * 22);
              drawArrowLine([
                [rcx, opBotY],
                [rcx, dropY],
                [railX, dropY],
                [railX, targetRec.cy],
                [targetRec.cx - targetRec.rx - 3, targetRec.cy],
              ]);
            }
          }
        });
      });

      curY = newOutputs.length ? outRowY + 76 : opBotY + 72;
      if (!isSingleView && oi < ops.length - 1) {
        curY += 16;
      }
    }

    // Légende discrète en bas du MCT
    const legendY = curY + 12;
    const svgH = Math.max(320, legendY + 34);
    const legendSvg = [
      `<line x1="20" y1="${(legendY - 18).toFixed(1)}" x2="${(svgW - 20).toFixed(1)}" y2="${(legendY - 18).toFixed(1)}" stroke="#e2e8f0" stroke-width="1" />`,
      `<ellipse cx="44" cy="${legendY.toFixed(1)}" rx="16" ry="8" fill="${fillLav}" stroke="${strokeLav}" stroke-width="1.8" stroke-dasharray="4 3" />`,
      `<text x="68" y="${(legendY + 4).toFixed(1)}" font-family="${sans}" font-size="11" font-weight="600" fill="#334155">Événement externe (ext)</text>`,
      `<ellipse cx="242" cy="${legendY.toFixed(1)}" rx="16" ry="8" fill="${fillLav}" stroke="${strokeLav}" stroke-width="1.8" />`,
      `<text x="266" y="${(legendY + 4).toFixed(1)}" font-family="${sans}" font-size="11" font-weight="600" fill="#334155">Événement interne / résultat (int)</text>`,
      `<polygon points="470,${(legendY - 6).toFixed(1)} 492,${(legendY - 6).toFixed(1)} 481,${(legendY + 7).toFixed(1)}" fill="${fillLav}" stroke="${strokeLav}" stroke-width="1.6" />`,
      `<text x="500" y="${(legendY + 4).toFixed(1)}" font-family="${sans}" font-size="11" font-weight="600" fill="#334155">Synchronisation (booléenne)</text>`,
    ];

    const titleSafe = escapeXmlAttr(norm.title);
    return [
      `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${svgW} ${svgH}" width="${svgW}" height="${svgH}" role="img" aria-label="${titleSafe}" class="circuit-svg mct-svg">`,
      `<defs><marker id="mct-arr-${uid}" viewBox="0 0 10 10" refX="8.5" refY="5" markerWidth="7.5" markerHeight="7.5" orient="auto-start-reverse"><path d="M 1 1.5 L 9 5 L 1 8.5 z" fill="#111827" /></marker></defs>`,
      `<rect x="0" y="0" width="${svgW}" height="${svgH}" rx="10" fill="#ffffff" />`,
      ...shapesSvg,
      ...arrowsSvg,
      ...legendSvg,
      "</svg>",
    ].join("");
  }

  function createMctCard(spec) {
    const norm = normalizeMctSpec(spec);
    const title = norm.title || "MCT — Modèle Conceptuel des Traitements";
    const hasOps = norm.operations.length > 0;
    const jsonSource = JSON.stringify(spec, null, 2);

    const card = document.createElement("div");
    card.className = "viz-card mermaid-card circuit-card mct-card";

    const head = document.createElement("div");
    head.className = "viz-head";
    const titles = document.createElement("div");
    const hTitle = document.createElement("div");
    hTitle.className = "viz-title";
    hTitle.textContent = title;
    const hSub = document.createElement("div");
    hSub.className = "viz-subtitle";
    hSub.textContent = hasOps
      ? `MERISE · MCT · ${norm.operations.length} opération${norm.operations.length > 1 ? "s" : ""} · ${norm.events.length} événements`
      : "MERISE · Modèle Conceptuel des Traitements";
    titles.append(hTitle, hSub);

    const actions = document.createElement("div");
    actions.className = "viz-head-actions";
    const expandBtn = document.createElement("button");
    expandBtn.type = "button";
    expandBtn.className = "mermaid-act-pill";
    expandBtn.textContent = "Agrandir";

    const codeBtn = document.createElement("button");
    codeBtn.type = "button";
    codeBtn.className = "mermaid-act-pill";
    codeBtn.textContent = "Modèle";

    const svgBtn = document.createElement("button");
    svgBtn.type = "button";
    svgBtn.className = "mermaid-act-pill";
    svgBtn.textContent = "SVG";

    const pngBtn = document.createElement("button");
    pngBtn.type = "button";
    pngBtn.className = "mermaid-act-pill";
    pngBtn.textContent = "PNG";

    if (hasOps) {
      actions.append(expandBtn, codeBtn, svgBtn, pngBtn);
    } else {
      actions.append(codeBtn);
    }
    head.append(titles, actions);
    card.appendChild(head);

    // Onglets par opération (Tout | OP1 | OP2 | OP3...) quand >= 2 opérations, comme les slides du cours !
    const stage = document.createElement("div");
    stage.className = "mermaid-stage circuit-stage mct-stage";
    if (hasOps && norm.operations.length > 1) {
      const bar = document.createElement("div");
      bar.className = "mct-op-tabs";
      const allBtn = document.createElement("button");
      allBtn.type = "button";
      allBtn.className = "mct-op-tab active";
      allBtn.textContent = "MCT complet";
      const tabButtons = [allBtn];
      const setView = (opIdx) => {
        stage.innerHTML = renderMctSvg(norm, opIdx);
        tabButtons.forEach((b, bi) => b.classList.toggle("active", (opIdx === null && bi === 0) || (opIdx !== null && bi === opIdx + 1)));
      };
      allBtn.addEventListener("click", () => setView(null));
      bar.appendChild(allBtn);
      norm.operations.forEach((op, idx) => {
        const ob = document.createElement("button");
        ob.type = "button";
        ob.className = "mct-op-tab";
        ob.textContent = op.id || `OP${idx + 1}`;
        ob.addEventListener("click", () => setView(idx));
        bar.appendChild(ob);
        tabButtons.push(ob);
      });
      card.appendChild(bar);
    }

    if (hasOps) {
      stage.innerHTML = renderMctSvg(norm, null);
    } else {
      const fb = document.createElement("div");
      fb.className = "mermaid-fallback";
      fb.textContent = "Aucune opération MCT exploitable n'a été trouvée. Clique sur « Modèle » pour inspecter les données ou demande à Sekou de régénérer le MCT.";
      stage.appendChild(fb);
    }
    card.appendChild(stage);

    const touchHint = document.createElement("div");
    touchHint.className = "diagram-touch-hint";
    touchHint.textContent = "Glisse ↔ pour parcourir · Appuie sur le MCT pour zoomer";
    if (hasOps) card.appendChild(touchHint);

    let tapStart = null;
    stage.addEventListener("touchstart", (e) => {
      const t = e.touches && e.touches[0];
      tapStart = t ? { x: t.clientX, y: t.clientY } : null;
    }, { passive: true });
    stage.addEventListener("touchend", (e) => {
      const t = e.changedTouches && e.changedTouches[0];
      if (!tapStart || !t) return;
      if (Math.hypot(t.clientX - tapStart.x, t.clientY - tapStart.y) < 10) {
        openMermaidLightbox(stage.innerHTML, title);
      }
      tapStart = null;
    }, { passive: true });

    const sourceBox = document.createElement("pre");
    sourceBox.className = "md-pre mermaid-source";
    sourceBox.hidden = true;
    const sourceCode = document.createElement("code");
    sourceCode.textContent = jsonSource;
    sourceBox.appendChild(sourceCode);
    card.appendChild(sourceBox);

    codeBtn.addEventListener("click", () => {
      sourceBox.hidden = !sourceBox.hidden;
      codeBtn.textContent = sourceBox.hidden ? "Modèle" : "Masquer";
    });
    expandBtn.addEventListener("click", () => openMermaidLightbox(stage.innerHTML, title));
    svgBtn.addEventListener("click", () => {
      const blob = new Blob([stage.innerHTML], { type: "image/svg+xml;charset=utf-8" });
      const u = URL.createObjectURL(blob);
      downloadDataUrl(u, "mct_merise_sekou.svg");
      setTimeout(() => URL.revokeObjectURL(u), 1000);
    });
    pngBtn.addEventListener("click", () => exportSvgAsPng(stage.querySelector("svg"), "mct_merise_sekou.png"));

    return card;
  }

  window.SekouVisuals = {
    compileMathExpr,
    createChartCard,
    createMathGraphCard,
    createMermaidCard,
    createUseCaseCard,
    createPlantUmlCard,
    createQuizCard,
    createDigitalCircuitCard,
    normalizeCircuitSpec,
    renderDigitalCircuitSvg,
    createPacketTracerCard,
    normalizeNetworkSpec,
    renderPacketTracerSvg,
    createTheoryGraphCard,
    normalizeTheoryGraphSpec,
    renderTheoryGraphSvg,
    createMctCard,
    normalizeMctSpec,
    renderMctSvg,
    sanitizeMermaidCode,
    parseUseCaseModel,
    renderUseCaseSvg,
    transpileUseCaseToMermaid,
    buildDrawioXml,
    buildUseCaseDrawioXml,
    createImageCard,
  };
})();
