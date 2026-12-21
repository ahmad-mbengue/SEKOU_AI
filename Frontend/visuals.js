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

    canvas.addEventListener("mousemove", (e) => {
      const rect = canvas.getBoundingClientRect();
      const mx = e.clientX - rect.left;
      const my = e.clientY - rect.top;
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
        series.forEach((s, sIdx) => {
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
        tooltip.style.left = Math.min(rect.width - 150, Math.max(8, mx + 12)) + "px";
        tooltip.style.top = Math.max(8, my - 24) + "px";
      } else {
        tooltip.hidden = true;
      }
    });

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

  function isUseCaseDiagram(rawCode) {
    const s = String(rawCode || "").trim();
    if (/^\s*usecaseDiagram\b/im.test(s)) return true;
    const hasUsecase = /^\s*(?:usecase\s+|\([^)\n]+\)\s+as\s+[A-Za-z0-9_]+)/im.test(s);
    const hasActorOrPkg = /^\s*(?:actor\s+|package\s+|rectangle\s+|system\s+)/im.test(s);
    return hasUsecase && hasActorOrPkg;
  }

  function transpileUseCaseToMermaid(rawCode) {
    const lines = String(rawCode || "").replace(/\r\n?/g, "\n").split("\n");
    const actors = new Map();
    const usecases = new Map();
    const packages = []; // { id, title, ucIds: [] }
    const pkgStack = [];
    const edges = [];
    let autoId = 0;

    const ensureId = (alias, fallbackPrefix) => safeMermaidId(alias, `${fallbackPrefix}_${++autoId}`);

    for (const rawLine of lines) {
      const line = rawLine.trim();
      if (!line) continue;
      if (/^(?:usecaseDiagram|@startuml|@enduml|left\s+to\s+right|top\s+to\s+bottom|skinparam\b|title\b|'|\/\/|%%)/i.test(line)) {
        continue;
      }

      // Fermeture d'un bloc package / rectangle / system
      if (line === "}") {
        if (pkgStack.length > 0) pkgStack.pop();
        continue;
      }

      // Ouverture package / rectangle / system "Nom" {
      const pkgMatch = line.match(/^(?:package|rectangle|system|boundary)\s+(?:"([^"]+)"|'([^']+)'|([^{\n]+?))(?:\s+as\s+([A-Za-z0-9_]+))?\s*\{\s*$/i);
      if (pkgMatch) {
        const title = cleanDiagramLabel(pkgMatch[1] || pkgMatch[2] || pkgMatch[3] || "Système");
        const id = ensureId(pkgMatch[4] || `pkg_${packages.length + 1}`, "pkg");
        const pkg = { id, title, ucIds: [] };
        packages.push(pkg);
        pkgStack.push(pkg);
        continue;
      }

      // Déclaration actor : actor "Label" as ID <<Stereotype>> | actor :Label: as ID | actor ID as "Label" | actor ID
      const actorQuoted = line.match(/^actor\s+(?:"([^"]+)"|'([^']+)'|:([^:]+):)\s+as\s+([A-Za-z0-9_]+)(?:\s*(<<[^>]+>>|«[^»]+»))?\s*$/i);
      if (actorQuoted) {
        const label = cleanDiagramLabel(actorQuoted[1] || actorQuoted[2] || actorQuoted[3]);
        const id = ensureId(actorQuoted[4], "actor");
        const stereo = cleanDiagramLabel(actorQuoted[5] || "");
        actors.set(id, { id, label, stereo });
        continue;
      }
      const actorReverse = line.match(/^actor\s+([A-Za-z0-9_]+)\s+as\s+(?:"([^"]+)"|'([^']+)')(?:\s*(<<[^>]+>>|«[^»]+»))?\s*$/i);
      if (actorReverse) {
        const id = ensureId(actorReverse[1], "actor");
        const label = cleanDiagramLabel(actorReverse[2] || actorReverse[3]);
        const stereo = cleanDiagramLabel(actorReverse[4] || "");
        actors.set(id, { id, label, stereo });
        continue;
      }
      const actorSimple = line.match(/^actor\s+(?:"([^"]+)"|'([^']+)'|:([^:]+):|([A-Za-z0-9_]+))(?:\s*(<<[^>]+>>|«[^»]+»))?\s*$/i);
      if (actorSimple) {
        const rawName = actorSimple[1] || actorSimple[2] || actorSimple[3] || actorSimple[4];
        const label = cleanDiagramLabel(rawName);
        const id = ensureId(actorSimple[4] || rawName, "actor");
        const stereo = cleanDiagramLabel(actorSimple[5] || "");
        actors.set(id, { id, label, stereo });
        continue;
      }

      // Déclaration usecase : usecase "Label" as UC1 | usecase (Label) as UC1 | (Label) as UC1
      const ucQuoted = line.match(/^(?:usecase\s+)?(?:"([^"]+)"|'([^']+)'|\(([^)\n]+)\))\s+as\s+([A-Za-z0-9_]+)(?:\s*(<<[^>]+>>|«[^»]+»))?\s*$/i);
      if (ucQuoted) {
        const label = cleanDiagramLabel(ucQuoted[1] || ucQuoted[2] || ucQuoted[3]);
        const id = ensureId(ucQuoted[4], "UC");
        usecases.set(id, { id, label });
        if (pkgStack.length > 0) pkgStack[pkgStack.length - 1].ucIds.push(id);
        continue;
      }
      const ucReverse = line.match(/^usecase\s+([A-Za-z0-9_]+)\s+as\s+(?:"([^"]+)"|'([^']+)'|\(([^)\n]+)\))\s*$/i);
      if (ucReverse) {
        const id = ensureId(ucReverse[1], "UC");
        const label = cleanDiagramLabel(ucReverse[2] || ucReverse[3] || ucReverse[4]);
        usecases.set(id, { id, label });
        if (pkgStack.length > 0) pkgStack[pkgStack.length - 1].ucIds.push(id);
        continue;
      }

      // Relations : A --> B : label | A ..> B : <<include>> | A <|-- B | A -- B
      const edgeMatch = line.match(/^([A-Za-z0-9_]+)\s*(<\|--|--\|>|<\.\.|\.\.>|<\.|\.>|<-+|-+>|---+|--)\s*([A-Za-z0-9_]+)(?:\s*:\s*(.+))?$/);
      if (edgeMatch) {
        const left = ensureId(edgeMatch[1], "n");
        const op = edgeMatch[2];
        const right = ensureId(edgeMatch[3], "n");
        const lbl = cleanDiagramLabel(edgeMatch[4] || "");
        edges.push({ left, op, right, lbl });
      }
    }

    const out = ["flowchart LR"];
    const inAnyPkg = new Set(packages.flatMap((p) => p.ucIds));
    const humanActorIds = [];
    const sysActorIds = [];
    const ucIds = [];

    for (const a of actors.values()) {
      const isSystem = /system|syst[eè]me|externe|service|api|banque/i.test(`${a.stereo} ${a.label}`);
      const fullLabel = a.stereo ? `${a.stereo} · ${a.label}` : a.label;
      if (isSystem) {
        out.push(`  ${a.id}["${fullLabel}"]`);
        sysActorIds.push(a.id);
      } else {
        out.push(`  ${a.id}(["${fullLabel}"])`);
        humanActorIds.push(a.id);
      }
    }

    for (const pkg of packages) {
      out.push(`  subgraph ${pkg.id}["${pkg.title}"]`);
      for (const uid of pkg.ucIds) {
        const uc = usecases.get(uid);
        if (uc) {
          out.push(`    ${uc.id}(["${uc.label}"])`);
          ucIds.push(uc.id);
        }
      }
      out.push("  end");
    }

    for (const uc of usecases.values()) {
      if (!inAnyPkg.has(uc.id)) {
        out.push(`  ${uc.id}(["${uc.label}"])`);
        ucIds.push(uc.id);
      }
    }

    for (const e of edges) {
      let from = e.left;
      let to = e.right;
      let arrow = "-->";
      const isDotted = e.op.includes(".");
      if (e.op.startsWith("<")) {
        from = e.right;
        to = e.left;
        arrow = isDotted ? "-.->" : "-->";
      } else if (e.op === "--" || e.op === "---") {
        arrow = "---";
      } else if (isDotted) {
        arrow = "-.->";
      } else {
        arrow = "-->";
      }

      if (e.lbl) {
        if (arrow === "-.->") {
          out.push(`  ${from} -.->|"${e.lbl}"| ${to}`);
        } else if (arrow === "---") {
          out.push(`  ${from} ---|"${e.lbl}"| ${to}`);
        } else {
          out.push(`  ${from} -->|"${e.lbl}"| ${to}`);
        }
      } else {
        out.push(`  ${from} ${arrow} ${to}`);
      }
    }

    // Styles visuels UML propres (acteurs vs cas d'utilisation)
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

      // Répare les labels carrés non quotés contenant parenthèses, slash ou deux-points : A[Label (Info) / détail]
      s = s.replace(
        /(\b[A-Za-z0-9_-]+\s*)\[([^\]"\n]*[()\/:][^\]"\n]*)\]/g,
        (_, pre, inner) => `${pre}["${inner.replace(/"/g, "'").trim()}"]`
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
    // Si c'est un diagramme de cas d'utilisation PlantUML, on le rend localement via Mermaid (instantané et hors-ligne)
    if (isUseCaseDiagram(trimmed)) {
      return createMermaidCard(trimmed, {
        sourceLang: "plantuml",
        originalCode: trimmed,
        titleOverride: "Diagramme de cas d'utilisation UML",
        subtitle: "PlantUML · rendu interactif",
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

  window.SekouVisuals = {
    compileMathExpr,
    createChartCard,
    createMathGraphCard,
    createMermaidCard,
    createPlantUmlCard,
    sanitizeMermaidCode,
    transpileUseCaseToMermaid,
    buildDrawioXml,
    createImageCard,
  };
})();
