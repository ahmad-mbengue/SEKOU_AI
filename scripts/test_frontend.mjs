// Suite de tests Frontend Sekou (Markdown, KaTeX, Tableaux, Code, Mermaid & gestion d'erreurs)
import fs from "node:fs";
import vm from "node:vm";
import path from "node:path";
import { fileURLToPath } from "node:url";

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const rootDir = path.resolve(__dirname, "..");

// DOM minimal sécurisé pour exécuter Frontend/visuals.js et Frontend/markdown.js dans Node.js
class FakeElement {
  constructor(tagName) {
    this.tagName = String(tagName).toUpperCase();
    this.children = [];
    this.className = "";
    this.attributes = {};
    this.style = {};
    this.dataset = {};
    this.hidden = false;
    this._text = "";
    this._html = "";
    this.classList = {
      _set: new Set(),
      add: (...cls) => {
        cls.forEach((c) => this.classList._set.add(c));
        this.className = [...this.classList._set].join(" ");
      },
      contains: (c) => this.classList._set.has(c),
    };
  }
  set className(val) {
    this._className = val;
  }
  get className() {
    return this._className || "";
  }
  set textContent(v) {
    this._text = String(v ?? "");
    this.children = [];
  }
  get textContent() {
    if (this.children.length === 0) return this._text;
    return this._text + this.children.map((c) => c.textContent).join("");
  }
  set innerHTML(v) {
    this._html = String(v ?? "");
  }
  get innerHTML() {
    return this._html;
  }
  appendChild(child) {
    this.children.push(child);
    return child;
  }
  append(...nodes) {
    nodes.forEach((n) => this.appendChild(n));
  }
  setAttribute(k, v) {
    this.attributes[k] = String(v);
  }
  addEventListener() {}
  querySelector(sel) {
    const tag = sel.toUpperCase();
    for (const c of this.children) {
      if (c.tagName === tag) return c;
      const deep = c.querySelector?.(sel);
      if (deep) return deep;
    }
    return null;
  }
  findAll(predicate, acc = []) {
    if (predicate(this)) acc.push(this);
    for (const c of this.children) {
      if (c instanceof FakeElement) c.findAll(predicate, acc);
    }
    return acc;
  }
}

class FakeTextNode {
  constructor(t) {
    this.nodeType = 3;
    this.textContent = String(t ?? "");
  }
}

const katexCalls = [];
const mermaidCalls = [];
let forceMermaidError = false;

const sandbox = {
  window: null,
  document: {
    createElement: (tag) => new FakeElement(tag),
    createTextNode: (txt) => new FakeTextNode(txt),
    getElementById: () => null,
    addEventListener: () => {},
    body: new FakeElement("body"),
  },
  navigator: { clipboard: { writeText: async () => {} } },
  katex: {
    render(tex, el, opts) {
      katexCalls.push({ tex, displayMode: Boolean(opts?.displayMode), trust: opts?.trust });
      el.textContent = `[KATEX:${opts?.displayMode ? "D" : "I"}:${tex}]`;
    },
  },
  hljs: {
    getLanguage: () => true,
    highlightElement(codeEl) {
      codeEl.classList.add("hljs-highlighted");
    },
  },
  mermaid: {
    initialize() {},
    async parse(code) {
      if (forceMermaidError || /BROKEN_SYNTAX/.test(code)) {
        throw new Error("Syntax error");
      }
      return true;
    },
    async render(id, code) {
      mermaidCalls.push({ id, code });
      if (forceMermaidError || /BROKEN_SYNTAX/.test(code)) {
        throw new Error("Render failed");
      }
      return { svg: `<svg viewBox="0 0 200 100"><text>${code.split("\n")[0]}</text></svg>` };
    },
  },
  matchMedia: () => ({ matches: false }),
  requestAnimationFrame: () => {},
  ResizeObserver: undefined,
  URL: { createObjectURL: () => "blob:mock", revokeObjectURL: () => {} },
  Blob: class {},
  console,
  setTimeout,
  clearTimeout,
};
sandbox.window = sandbox;
sandbox.globalThis = sandbox;

vm.runInNewContext(fs.readFileSync(path.join(rootDir, "Frontend/visuals.js"), "utf8"), sandbox);
vm.runInNewContext(fs.readFileSync(path.join(rootDir, "Frontend/markdown.js"), "utf8"), sandbox);

let passed = 0;
let failed = 0;
function assertTrue(cond, label) {
  if (cond) {
    passed++;
    console.log(`[OK]   ${label}`);
  } else {
    failed++;
    console.error(`[FAIL] ${label}`);
  }
}

console.log("\n=== Tests Frontend Sekou (KaTeX, Markdown, Code, Mermaid) ===\n");

// 1. Maths KaTeX (fractions, intégrales, matrices, racines, texte mixte)
katexCalls.length = 0;
const mathContainer = new FakeElement("div");
const mathMd = [
  "La formule de Pythagore est $x^2 + y^2 = z^2$ et la fraction $\\frac{a}{b}$ avec racine $\\sqrt{n}$.",
  "",
  "$$\\int_0^1 x^2\\,dx = \\frac{1}{3}$$",
  "",
  "\\begin{pmatrix} 1 & 2 \\\\ 3 & 4 \\end{pmatrix}",
  "",
  "Prix : $10 et $20 ne sont pas des maths.",
].join("\n");
sandbox.SekouMarkdown.renderFormattedText(mathContainer, mathMd, true);

assertTrue(
  katexCalls.some((c) => c.tex === "x^2 + y^2 = z^2" && !c.displayMode && c.trust === false),
  "KaTeX inline ($x^2 + y^2 = z^2$) rendu avec trust=false"
);
assertTrue(
  katexCalls.some((c) => c.tex.includes("\\int_0^1") && c.displayMode),
  "KaTeX display ($$\\int_0^1 ...$$) rendu en mode bloc"
);
assertTrue(
  katexCalls.some((c) => c.tex.includes("\\begin{pmatrix}") && c.displayMode),
  "KaTeX matrice (\\begin{pmatrix}...\\end{pmatrix}) rendue en mode bloc"
);
assertTrue(
  !katexCalls.some((c) => c.tex.includes("10 et")),
  "Montants '$10 et $20' non interprétés à tort comme des formules KaTeX"
);

// Deux expressions $$...$$ sur une même ligne
katexCalls.length = 0;
const dblDisp = new FakeElement("div");
sandbox.SekouMarkdown.renderFormattedText(dblDisp, "$$a^2$$ et $$b^2$$", true);
assertTrue(
  katexCalls.length === 2 && katexCalls[0].tex === "a^2" && katexCalls[1].tex === "b^2",
  "Deux blocs $$...$$ sur une même ligne rendus séparément"
);

// 2. Protection absolue des blocs de code contre KaTeX
katexCalls.length = 0;
const codeContainer = new FakeElement("div");
const codeMd = [
  "En bash `$HOME` et `$x^2$` restent du code.",
  "",
  "```bash",
  "echo $HOME",
  "echo '$$\\int_0^1 x dx$$'",
  "```",
].join("\n");
sandbox.SekouMarkdown.renderFormattedText(codeContainer, codeMd, true);
assertTrue(
  katexCalls.length === 0,
  "Aucune formule interprétée dans le code en ligne ou les blocs ```"
);
const copyBtns = codeContainer.findAll((el) => el.className.includes("md-code-copy"));
const highlighted = codeContainer.findAll((el) => el.classList.contains("hljs-highlighted"));
assertTrue(copyBtns.length === 1 && highlighted.length === 1, "Bloc de code avec bouton Copier et coloration syntaxique");

// 3. Tableaux Markdown avec formules KaTeX et gras à l'intérieur
katexCalls.length = 0;
const tableContainer = new FakeElement("div");
const tableMd = [
  "| Algorithme | Complexité | Remarque |",
  "| :--- | :---: | ---: |",
  "| Tri rapide | $O(n \\log n)$ | **Très rapide** |",
  "| Tri bulle | $O(n^2)$ | Simple |",
].join("\n");
sandbox.SekouMarkdown.renderFormattedText(tableContainer, tableMd, true);
const tables = tableContainer.findAll((el) => el.tagName === "TABLE");
const tds = tableContainer.findAll((el) => el.tagName === "TD");
assertTrue(tables.length === 1 && tds.length === 6, "Tableau Markdown rendu avec en-têtes et lignes");
assertTrue(katexCalls.some((c) => c.tex.includes("O(n \\log n)")), "Formule KaTeX rendue à l'intérieur d'une cellule de tableau");

// 4. Mermaid.js : réparation syntaxe, types UML et repli sur erreur sans casser la réponse
mermaidCalls.length = 0;
const diagContainer = new FakeElement("div");
const diagMd = [
  "Voici le diagramme UML :",
  "",
  "```mermaid",
  "classDiagram",
  "  class Etudiant {",
  "    +string nom",
  "  }",
  "  Etudiant --> Cours",
  "```",
  "",
  "```mermaid",
  "flowchart TD",
  "  A[Client (Web)] --> B[API PHP]",
  "```",
  "",
  "Explication conservée après le diagramme.",
].join("\n");
sandbox.SekouMarkdown.renderFormattedText(diagContainer, diagMd, true);
await new Promise((r) => setTimeout(r, 20));
const mermaidCards = diagContainer.findAll((el) => el.className.includes("mermaid-card"));
assertTrue(mermaidCards.length === 2, "Deux cartes Mermaid créées pour classDiagram et flowchart");
assertTrue(
  mermaidCalls.some((m) => m.code.includes('A["Client (Web)"]')),
  "Sanitisation Mermaid : parenthèses non quotées réparées automatiquement"
);

// Test d'erreur syntaxe Mermaid : la carte affiche un repli propre sans crash ni perte du texte
const errContainer = new FakeElement("div");
sandbox.SekouMarkdown.renderFormattedText(
  errContainer,
  "Intro conservée.\n\n```mermaid\ngraph TD\n  BROKEN_SYNTAX\n```\n\nSuite conservée.",
  true
);
await new Promise((r) => setTimeout(r, 20));
const fallbacks = errContainer.findAll((el) => el.className === "mermaid-fallback");
assertTrue(
  fallbacks.length === 1 && errContainer.textContent.includes("Suite conservée."),
  "Erreur syntaxe Mermaid : repli propre + texte pédagogique préservé"
);

console.log(`\nRésultat Frontend : ${passed} réussi(s), ${failed} échoué(s).`);
process.exit(failed > 0 ? 1 : 0);
