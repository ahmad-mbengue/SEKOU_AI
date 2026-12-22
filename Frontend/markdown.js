// Moteur Markdown + KaTeX + coloration syntaxique + détection Mermaid pour Sekou
((root) => {
  const ICON_COPY = '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>';
  const ICON_CHECK = '<svg viewBox="0 0 24 24" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>';

  function renderKatexElement(container, tex, displayMode) {
    const cleanTex = String(tex || "").trim();
    const wrap = document.createElement(displayMode ? "div" : "span");
    wrap.className = displayMode ? "md-math-block" : "md-math-inline";

    if (root.katex && typeof root.katex.render === "function") {
      try {
        root.katex.render(cleanTex, wrap, {
          displayMode: Boolean(displayMode),
          throwOnError: false,
          strict: false,
          trust: false,
          output: "htmlAndMathml",
        });
        container.appendChild(wrap);
        return;
      } catch {
        // Repli propre ci-dessous
      }
    }

    const fallback = document.createElement("code");
    fallback.className = displayMode ? "md-math-fallback-block" : "md-math-fallback";
    fallback.textContent = cleanTex;
    wrap.appendChild(fallback);
    container.appendChild(wrap);
  }

  function findClosingDollar(str, startIdx) {
    for (let i = startIdx; i < str.length; i++) {
      if (str[i] === "\n") return -1;
      if (str[i] === "\\" && i + 1 < str.length) {
        i++; // saute caractère échappé
        continue;
      }
      if (str[i] === "`") {
        // Ignore un $ à l'intérieur d'un backtick éventuel
        const endCode = str.indexOf("`", i + 1);
        if (endCode !== -1) {
          i = endCode;
          continue;
        }
      }
      if (str[i] === "$" && str[i + 1] !== "$") {
        if (i === startIdx) return -1;
        if (/\s/.test(str[i - 1])) continue;
        if (i + 1 < str.length && /\d/.test(str[i + 1])) continue;
        const inner = str.slice(startIdx, i);
        // Évite de prendre des montants "$10 et $20" pour une formule
        if (/^\d/.test(inner) && /\s+[a-zA-Zéèêàç]/.test(inner) && !/[=+\-*/^_\\{}]/.test(inner)) {
          continue;
        }
        return i;
      }
    }
    return -1;
  }

  // Formatage inline sécurisé : `code`, maths ($...$, \(...\), $$...$$, \[...\]), **gras**, *italique*, ~~barré~~, [lien](url)
  function appendInlineFormatted(container, rawText) {
    const str = String(rawText || "");
    let i = 0;
    let buf = "";

    const flushBuf = () => {
      if (buf) {
        container.appendChild(document.createTextNode(buf));
        buf = "";
      }
    };

    while (i < str.length) {
      const ch = str[i];

      // 1. Caractère échappé (\$ -> $, \* -> *, etc.)
      if (ch === "\\" && i + 1 < str.length && "$*_`[]()\\~".includes(str[i + 1])) {
        const next = str[i + 1];
        // Sauf \( et \[ qui ouvrent des formules LaTeX !
        if (next !== "(" && next !== "[") {
          buf += next;
          i += 2;
          continue;
        }
      }

      // 2. Code en ligne `...` (prioritaire : jamais interprété comme KaTeX ou gras)
      if (ch === "`") {
        const end = str.indexOf("`", i + 1);
        if (end !== -1 && str.slice(i + 1, end).indexOf("\n") === -1) {
          flushBuf();
          const code = document.createElement("code");
          code.className = "md-code";
          code.textContent = str.slice(i + 1, end);
          container.appendChild(code);
          i = end + 1;
          continue;
        }
      }

      // 3. Formules \[...\] ou \(...\)
      if (ch === "\\" && (str[i + 1] === "[" || str[i + 1] === "(")) {
        const closeSeq = str[i + 1] === "[" ? "\\]" : "\\)";
        const isDisp = str[i + 1] === "[";
        const end = str.indexOf(closeSeq, i + 2);
        if (end !== -1) {
          flushBuf();
          renderKatexElement(container, str.slice(i + 2, end), isDisp);
          i = end + 2;
          continue;
        }
      }

      // 4. Formules $$...$$ sur une ligne
      if (ch === "$" && str[i + 1] === "$") {
        const end = str.indexOf("$$", i + 2);
        if (end !== -1) {
          flushBuf();
          renderKatexElement(container, str.slice(i + 2, end), true);
          i = end + 2;
          continue;
        }
      }

      // 5. Formules $...$ en ligne
      if (ch === "$" && str[i + 1] !== "$" && i + 1 < str.length && !/\s/.test(str[i + 1])) {
        const end = findClosingDollar(str, i + 1);
        if (end !== -1) {
          flushBuf();
          renderKatexElement(container, str.slice(i + 1, end), false);
          i = end + 1;
          continue;
        }
      }

      // 6. Gras **...** ou __...__
      if ((ch === "*" && str[i + 1] === "*") || (ch === "_" && str[i + 1] === "_")) {
        const delim = ch + ch;
        const end = str.indexOf(delim, i + 2);
        if (end !== -1 && end > i + 2 && str.slice(i + 2, end).indexOf("\n\n") === -1) {
          flushBuf();
          const strong = document.createElement("strong");
          appendInlineFormatted(strong, str.slice(i + 2, end));
          container.appendChild(strong);
          i = end + 2;
          continue;
        }
      }

      // 7. Barré ~~...~~
      if (ch === "~" && str[i + 1] === "~") {
        const end = str.indexOf("~~", i + 2);
        if (end !== -1 && end > i + 2 && str.slice(i + 2, end).indexOf("\n") === -1) {
          flushBuf();
          const del = document.createElement("del");
          appendInlineFormatted(del, str.slice(i + 2, end));
          container.appendChild(del);
          i = end + 2;
          continue;
        }
      }

      // 8. Lien Markdown [label](https://...)
      if (ch === "[") {
        const mLink = str.slice(i).match(/^\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/);
        if (mLink) {
          flushBuf();
          const a = document.createElement("a");
          a.className = "md-link";
          a.href = mLink[2];
          a.target = "_blank";
          a.rel = "noopener noreferrer";
          a.textContent = mLink[1];
          container.appendChild(a);
          i += mLink[0].length;
          continue;
        }
      }

      // 9. Italique *...* (hors listes / expressions isolées)
      if (ch === "*" && str[i + 1] !== "*" && i + 1 < str.length && !/\s/.test(str[i + 1])) {
        const mEm = str.slice(i).match(/^\*([^*\n]+?)\*/);
        if (mEm && !/\s$/.test(mEm[1])) {
          flushBuf();
          const em = document.createElement("em");
          appendInlineFormatted(em, mEm[1]);
          container.appendChild(em);
          i += mEm[0].length;
          continue;
        }
      }

      buf += ch;
      i++;
    }

    flushBuf();
  }

  function createCodeBlockElement(langRaw, codeText) {
    const lang = String(langRaw || "").trim().toLowerCase().replace(/[^a-z0-9_+#.-]/g, "");
    const wrap = document.createElement("div");
    wrap.className = "md-code-wrap";

    const bar = document.createElement("div");
    bar.className = "md-code-bar";
    const langLbl = document.createElement("span");
    langLbl.className = "md-code-lang";
    langLbl.textContent = lang || "code";

    const copyBtn = document.createElement("button");
    copyBtn.type = "button";
    copyBtn.className = "md-code-copy";
    copyBtn.innerHTML = ICON_COPY + "<span>Copier</span>";
    copyBtn.addEventListener("click", async () => {
      try {
        await navigator.clipboard.writeText(codeText);
        copyBtn.innerHTML = ICON_CHECK + "<span>Copié</span>";
        copyBtn.classList.add("copied");
        setTimeout(() => {
          copyBtn.innerHTML = ICON_COPY + "<span>Copier</span>";
          copyBtn.classList.remove("copied");
        }, 1500);
      } catch {
        // Presse-papier indisponible
      }
    });

    bar.append(langLbl, copyBtn);
    wrap.appendChild(bar);

    const pre = document.createElement("pre");
    pre.className = "md-pre";
    const code = document.createElement("code");
    if (lang) code.className = `language-${lang}`;
    code.textContent = codeText;

    if (root.hljs && typeof root.hljs.highlightElement === "function") {
      try {
        if (lang && root.hljs.getLanguage && root.hljs.getLanguage(lang)) {
          root.hljs.highlightElement(code);
        } else if (!lang) {
          code.classList.add("nohighlight");
        } else {
          root.hljs.highlightElement(code);
        }
      } catch {
        // Fallback texte brut sûr
      }
    }

    pre.appendChild(code);
    wrap.appendChild(pre);
    return wrap;
  }

  function isTableSeparatorLine(line) {
    return /^\s*\|?\s*:?-{2,}:?\s*(?:\|\s*:?-{2,}:?\s*)+\|?\s*$/.test(line)
      || /^\s*\|\s*:?-{2,}:?\s*\|\s*$/.test(line);
  }

  function splitTableCells(line) {
    let s = String(line || "").trim();
    if (s.startsWith("|")) s = s.slice(1);
    if (s.endsWith("|") && !s.endsWith("\\|")) s = s.slice(0, -1);

    const cells = [];
    let cur = "";
    let inCode = false;
    let inMath = false;

    for (let i = 0; i < s.length; i++) {
      const ch = s[i];
      if (ch === "\\" && s[i + 1] === "|") {
        cur += "|";
        i++;
        continue;
      }
      if (ch === "`") inCode = !inCode;
      else if (ch === "$" && !inCode) inMath = !inMath;

      if (ch === "|" && !inCode && !inMath) {
        cells.push(cur.trim());
        cur = "";
      } else {
        cur += ch;
      }
    }
    cells.push(cur.trim());
    return cells;
  }

  function parseTableAlignments(sepLine) {
    return splitTableCells(sepLine).map((cell) => {
      const c = cell.trim();
      const left = c.startsWith(":");
      const right = c.endsWith(":");
      if (left && right) return "center";
      if (right) return "right";
      return "left";
    });
  }

  function isBlockBoundary(line, nextLine) {
    if (line.trim() === "") return true;
    if (/^\s*```/.test(line)) return true;
    if (/^\s*(\$\$|\\\[|\\begin\{(?:equation|align|aligned|matrix|pmatrix|bmatrix|cases|gather)\*?\})/.test(line)) return true;
    if (/^\s*(#{2,6}|#(?=\s))(?!#)\s*\S/.test(line)) return true;
    if (/^\s*([-*_])\1{2,}\s*$/.test(line)) return true;
    if (/^\s*>\s?/.test(line)) return true;
    if (/^\s*[-*•]\s+/.test(line)) return true;
    if (/^\s*\d+[.)]\s+\S/.test(line)) return true;
    if (nextLine && line.includes("|") && isTableSeparatorLine(nextLine)) return true;
    return false;
  }

  function renderMarkdownSegment(container, segment, handlers = {}) {
    const lines = String(segment || "").replace(/\r\n?/g, "\n").split("\n");
    let i = 0;

    while (i < lines.length) {
      const line = lines[i];
      const nextLine = i + 1 < lines.length ? lines[i + 1] : "";

      // 1. Bloc de code ``` (ou diagramme ```mermaid)
      const fence = line.match(/^\s*```(.*)$/);
      if (fence) {
        const lang = (fence[1] || "").trim().toLowerCase();
        const codeLines = [];
        i++;
        while (i < lines.length && !/^\s*```\s*$/.test(lines[i])) {
          codeLines.push(lines[i]);
          i++;
        }
        if (i < lines.length) i++;
        const codeBody = codeLines.join("\n");

        if (lang === "mermaid" && root.SekouVisuals?.createMermaidCard) {
          container.appendChild(root.SekouVisuals.createMermaidCard(codeBody));
        } else if ((lang === "plantuml" || lang === "puml") && root.SekouVisuals?.createPlantUmlCard) {
          container.appendChild(root.SekouVisuals.createPlantUmlCard(codeBody));
        } else {
          container.appendChild(createCodeBlockElement(lang, codeBody));
        }
        continue;
      }

      // 2. Ligne vide
      if (line.trim() === "") {
        i++;
        continue;
      }

      // 3. Formule mathématique centrée sur bloc ($$...$$ ou \[...\])
      const trimmed = line.trim();
      if (trimmed.startsWith("$$")) {
        const endPos = trimmed.indexOf("$$", 2);
        if (endPos === trimmed.length - 2 && trimmed.length > 4) {
          renderKatexElement(container, trimmed.slice(2, -2), true);
          i++;
          continue;
        }
        if (endPos === -1) {
          const mathLines = [];
          const restFirst = trimmed.slice(2).trim();
          if (restFirst) mathLines.push(restFirst);
          i++;
          while (i < lines.length) {
            const curT = lines[i].trim();
            const closePos = curT.indexOf("$$");
            if (closePos !== -1) {
              const beforeClose = curT.slice(0, closePos).trim();
              if (beforeClose) mathLines.push(beforeClose);
              i++;
              break;
            }
            mathLines.push(lines[i]);
            i++;
          }
          renderKatexElement(container, mathLines.join("\n"), true);
          continue;
        }
      }

      if (trimmed.startsWith("\\[")) {
        const endPos = trimmed.indexOf("\\]", 2);
        if (endPos === trimmed.length - 2 && trimmed.length >= 4) {
          renderKatexElement(container, trimmed.slice(2, -2), true);
          i++;
          continue;
        }
        if (endPos === -1) {
          const mathLines = [];
          const restFirst = trimmed.slice(2).trim();
          if (restFirst) mathLines.push(restFirst);
          i++;
          while (i < lines.length) {
            const curT = lines[i].trim();
            const closePos = curT.indexOf("\\]");
            if (closePos !== -1) {
              const beforeClose = curT.slice(0, closePos).trim();
              if (beforeClose) mathLines.push(beforeClose);
              i++;
              break;
            }
            mathLines.push(lines[i]);
            i++;
          }
          renderKatexElement(container, mathLines.join("\n"), true);
          continue;
        }
      }

      const envMatch = trimmed.match(/^\\begin\{(equation|align|aligned|matrix|pmatrix|bmatrix|cases|gather)(\*?)\}/);
      if (envMatch) {
        const endTag = `\\end{${envMatch[1]}${envMatch[2]}}`;
        const mathLines = [trimmed];
        if (!trimmed.includes(endTag)) {
          i++;
          while (i < lines.length) {
            mathLines.push(lines[i]);
            if (lines[i].includes(endTag)) {
              i++;
              break;
            }
            i++;
          }
        } else {
          i++;
        }
        renderKatexElement(container, mathLines.join("\n"), true);
        continue;
      }

      // 4. Séparateur ---
      if (/^\s*([-*_])\1{2,}\s*$/.test(line)) {
        const hr = document.createElement("hr");
        hr.className = "md-hr";
        container.appendChild(hr);
        i++;
        continue;
      }

      // 5. Titres (#, ##, ###...)
      const heading = line.match(/^\s*(#{2,6}|#(?=\s))(?!#)\s*(.+)$/);
      if (heading) {
        const level = Math.min(6, heading[1].length);
        const h = document.createElement("h" + level);
        h.className = `md-h md-h${level}`;
        appendInlineFormatted(h, heading[2].trim());
        container.appendChild(h);
        i++;
        continue;
      }

      // 6. Tableau Markdown
      if (line.includes("|") && nextLine && isTableSeparatorLine(nextLine)) {
        const headers = splitTableCells(line);
        const aligns = parseTableAlignments(nextLine);
        i += 2;
        const bodyRows = [];
        while (i < lines.length && lines[i].trim() !== "" && lines[i].includes("|") && !/^\s*```/.test(lines[i])) {
          bodyRows.push(splitTableCells(lines[i]));
          i++;
        }

        const wrap = document.createElement("div");
        wrap.className = "md-table-wrap";
        const table = document.createElement("table");
        table.className = "md-table";

        const thead = document.createElement("thead");
        const headTr = document.createElement("tr");
        headers.forEach((cell, idx) => {
          const th = document.createElement("th");
          if (aligns[idx]) th.style.textAlign = aligns[idx];
          appendInlineFormatted(th, cell);
          headTr.appendChild(th);
        });
        thead.appendChild(headTr);
        table.appendChild(thead);

        if (bodyRows.length > 0) {
          const tbody = document.createElement("tbody");
          bodyRows.forEach((row) => {
            const tr = document.createElement("tr");
            const colCount = Math.max(headers.length, row.length);
            for (let c = 0; c < colCount; c++) {
              const td = document.createElement("td");
              if (aligns[c]) td.style.textAlign = aligns[c];
              appendInlineFormatted(td, row[c] || "");
              tr.appendChild(td);
            }
            tbody.appendChild(tr);
          });
          table.appendChild(tbody);
        }

        wrap.appendChild(table);
        container.appendChild(wrap);
        continue;
      }

      // 7. Citations >
      if (/^\s*>\s?/.test(line)) {
        const quoteLines = [];
        while (i < lines.length && /^\s*>\s?/.test(lines[i])) {
          quoteLines.push(lines[i].replace(/^\s*>\s?/, ""));
          i++;
        }
        const bq = document.createElement("blockquote");
        bq.className = "md-quote";
        renderMarkdownSegment(bq, quoteLines.join("\n"), handlers);
        container.appendChild(bq);
        continue;
      }

      // 8. Liste à puces (- / * / •)
      if (/^\s*[-*•]\s+/.test(line)) {
        const ul = document.createElement("ul");
        ul.className = "md-list";
        while (i < lines.length && /^\s*[-*•]\s+/.test(lines[i])) {
          const li = document.createElement("li");
          appendInlineFormatted(li, lines[i].replace(/^\s*[-*•]\s+/, ""));
          ul.appendChild(li);
          i++;
        }
        container.appendChild(ul);
        continue;
      }

      // 9. Liste numérotée (1. / 2) )
      const olFirst = line.match(/^\s*(\d+)[.)]\s+(.+)$/);
      if (olFirst) {
        const ol = document.createElement("ol");
        ol.className = "md-list";
        if (Number(olFirst[1]) > 1) ol.start = Number(olFirst[1]);
        while (i < lines.length) {
          const m = lines[i].match(/^\s*\d+[.)]\s+(.+)$/);
          if (!m) break;
          const li = document.createElement("li");
          appendInlineFormatted(li, m[1]);
          ol.appendChild(li);
          i++;
        }
        container.appendChild(ol);
        continue;
      }

      // 10. Paragraphe standard
      const paraLines = [];
      while (i < lines.length && !isBlockBoundary(lines[i], lines[i + 1] || "")) {
        paraLines.push(lines[i]);
        i++;
      }
      if (paraLines.length === 0) {
        paraLines.push(lines[i]);
        i++;
      }
      const p = document.createElement("p");
      p.className = "md-p";
      appendInlineFormatted(p, paraLines.join("\n"));
      container.appendChild(p);
    }
  }

  function parseWidgetJson(rawText) {
    let s = String(rawText || "").trim();
    // Retire d'éventuels blocs Markdown ```json ... ``` à l'intérieur des balises [[SEKOU_*]]
    const fenced = s.match(/^```(?:json)?\s*([\s\S]*?)\s*```$/i);
    if (fenced) s = fenced[1].trim();
    try {
      return JSON.parse(s);
    } catch {
      // Tolère les virgules traînantes ou commentaires simples éventuels du LLM
      const cleaned = s
        .replace(/\/\*[\s\S]*?\*\//g, "")
        .replace(/^\s*\/\/.*$/gm, "")
        .replace(/,\s*([}\]])/g, "$1");
      return JSON.parse(cleaned);
    }
  }

  function renderFormattedText(container, content, fullMarkdown = true, handlers = {}) {
    container.textContent = "";
    if (!fullMarkdown) {
      appendInlineFormatted(container, content);
      return;
    }

    container.classList.add("msg-formatted");
    const raw = String(content || "");
    const widgetRegex = /\[\[SEKOU_CHART\]\]([\s\S]*?)\[\[\/SEKOU_CHART\]\]|\[\[SEKOU_GRAPH\]\]([\s\S]*?)\[\[\/SEKOU_GRAPH\]\]|\[\[SEKOU_DIAGRAM\]\]([\s\S]*?)\[\[\/SEKOU_DIAGRAM\]\]|\[\[SEKOU_QUIZ\]\]([\s\S]*?)\[\[\/SEKOU_QUIZ\]\]|\[\[SEKOU_CIRCUIT\]\]([\s\S]*?)\[\[\/SEKOU_CIRCUIT\]\]|\[\[SEKOU_NETWORK\]\]([\s\S]*?)\[\[\/SEKOU_NETWORK\]\]|\[\[SEKOU_THEORY_GRAPH\]\]([\s\S]*?)\[\[\/SEKOU_THEORY_GRAPH\]\]|\[\[SEKOU_MCT\]\]([\s\S]*?)\[\[\/SEKOU_MCT\]\]|\[\[SEKOU_RENDERED_IMAGE:([^|\]]+)\|([^|\]]*)\|([^\]]+)\]\]/g;
    let lastIndex = 0;
    let match;

    while ((match = widgetRegex.exec(raw)) !== null) {
      if (match.index > lastIndex) {
        const before = raw.slice(lastIndex, match.index).trim();
        if (before) renderMarkdownSegment(container, before, handlers);
      }

      if (match[1] !== undefined && root.SekouVisuals?.createChartCard) {
        try {
          const spec = parseWidgetJson(match[1]);
          container.appendChild(root.SekouVisuals.createChartCard(spec));
        } catch {
          renderMarkdownSegment(container, match[1], handlers);
        }
      } else if (match[2] !== undefined && root.SekouVisuals?.createMathGraphCard) {
        try {
          const spec = parseWidgetJson(match[2]);
          container.appendChild(root.SekouVisuals.createMathGraphCard(spec));
        } catch {
          renderMarkdownSegment(container, match[2], handlers);
        }
      } else if (match[3] !== undefined && root.SekouVisuals?.createMermaidCard) {
        container.appendChild(root.SekouVisuals.createMermaidCard(match[3].trim()));
      } else if (match[4] !== undefined && root.SekouVisuals?.createQuizCard) {
        try {
          const spec = parseWidgetJson(match[4]);
          container.appendChild(root.SekouVisuals.createQuizCard(spec));
        } catch {
          renderMarkdownSegment(container, match[4], handlers);
        }
      } else if (match[5] !== undefined && root.SekouVisuals?.createDigitalCircuitCard) {
        try {
          const spec = parseWidgetJson(match[5]);
          container.appendChild(root.SekouVisuals.createDigitalCircuitCard(spec));
        } catch {
          renderMarkdownSegment(container, match[5], handlers);
        }
      } else if (match[6] !== undefined && root.SekouVisuals?.createPacketTracerCard) {
        try {
          const spec = parseWidgetJson(match[6]);
          container.appendChild(root.SekouVisuals.createPacketTracerCard(spec));
        } catch {
          renderMarkdownSegment(container, match[6], handlers);
        }
      } else if (match[7] !== undefined && root.SekouVisuals?.createTheoryGraphCard) {
        try {
          const spec = parseWidgetJson(match[7]);
          container.appendChild(root.SekouVisuals.createTheoryGraphCard(spec));
        } catch {
          renderMarkdownSegment(container, match[7], handlers);
        }
      } else if (match[8] !== undefined && root.SekouVisuals?.createMctCard) {
        try {
          const spec = parseWidgetJson(match[8]);
          container.appendChild(root.SekouVisuals.createMctCard(spec));
        } catch {
          renderMarkdownSegment(container, match[8], handlers);
        }
      } else if (match[9] !== undefined && root.SekouVisuals?.createImageCard) {
        container.appendChild(root.SekouVisuals.createImageCard({
          mime: match[9],
          prompt: match[10],
          data: match[11],
          name: "image_sekou.png",
        }, handlers.onEditImage));
      }
      lastIndex = widgetRegex.lastIndex;
    }

    if (lastIndex < raw.length) {
      const rest = raw.slice(lastIndex).trim();
      if (rest) renderMarkdownSegment(container, rest, handlers);
    }
  }

  root.SekouMarkdown = {
    appendInlineFormatted,
    renderMarkdownSegment,
    renderFormattedText,
    splitTableCells,
    findClosingDollar,
  };
})(typeof window !== "undefined" ? window : globalThis);
