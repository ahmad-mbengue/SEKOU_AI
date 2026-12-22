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
        this._className = [...this.classList._set].join(" ");
      },
      remove: (...cls) => {
        cls.forEach((c) => this.classList._set.delete(c));
        this._className = [...this.classList._set].join(" ");
      },
      toggle: (c, force) => {
        const on = force !== undefined ? Boolean(force) : !this.classList._set.has(c);
        if (on) this.classList._set.add(c);
        else this.classList._set.delete(c);
        this._className = [...this.classList._set].join(" ");
        return on;
      },
      contains: (c) => this.classList._set.has(c),
    };
  }
  set className(val) {
    this._className = String(val || "");
    if (this.classList?._set) {
      this.classList._set = new Set(this._className.split(/\s+/).filter(Boolean));
    }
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

// 5. Rendu natif UML 2.5 avec vrais bonshommes Stick Man (usecaseDiagram GAB)
mermaidCalls.length = 0;
const ucContainer = new FakeElement("div");
const ucMd = [
  "```mermaid",
  "usecaseDiagram",
  '  actor "Client" as C',
  '  actor "Technicien" as T',
  '  actor "Système Bancaire" as SB <<System>>',
  '  package "Logiciel du GAB" {',
  '    usecase "Retirer de l\'argent" as UC1',
  '    usecase "Consulter le solde" as UC2',
  '    usecase "S\'authentifier (Code PIN)" as UC3',
  '    usecase "Maintenance / Recharge" as UC4',
  "  }",
  "  C --> UC1",
  "  C --> UC2",
  "  T --> UC4",
  "  UC1 ..> UC3 : <<include>>",
  "  UC1 --> SB",
  "```",
].join("\n");
sandbox.SekouMarkdown.renderFormattedText(ucContainer, ucMd, true);
await new Promise((r) => setTimeout(r, 20));
const ucStage = ucContainer.findAll((el) => el.className === "mermaid-stage")[0];
const ucSvg = ucStage?.innerHTML || "";
assertTrue(
  ucSvg.includes("<svg") &&
    ucSvg.includes('class="uml-stickman"') &&
    ucSvg.includes("<ellipse") &&
    ucSvg.includes("Logiciel du GAB") &&
    ucSvg.includes("«include»") &&
    ucSvg.includes("«System»"),
  "usecaseDiagram (GAB) rendu en SVG UML 2.5 natif avec vrais bonshommes Stick Man et ellipses"
);
assertTrue(
  ucContainer.textContent.includes("Diagramme de cas d'utilisation UML"),
  "Titre UML détecté correctement pour un diagramme de cas d'utilisation"
);

// 6. Bloc ```plantuml (use case) rendu en SVG Stick Man natif + ancien flowchart '(Stick Man)' migré automatiquement
const pumlContainer = new FakeElement("div");
const pumlMd = [
  "```plantuml",
  "@startuml",
  'actor "Étudiant ESP" as E',
  'rectangle "Plateforme Sekou" {',
  '  usecase "Poser une question" as U1',
  "}",
  "E -- U1",
  "@enduml",
  "```",
].join("\n");
sandbox.SekouMarkdown.renderFormattedText(pumlContainer, pumlMd, true);
await new Promise((r) => setTimeout(r, 20));
const pumlSvg = pumlContainer.findAll((el) => el.className === "mermaid-stage")[0]?.innerHTML || "";
assertTrue(
  pumlSvg.includes('class="uml-stickman"') && pumlSvg.includes("Poser une question"),
  "Bloc ```plantuml (use case) rendu nativement avec Stick Man UML 2.5"
);

// Ancien flowchart contenant "( Stick Man )\nClient" automatiquement promu en vrai Stick Man SVG
const legacyUcContainer = new FakeElement("div");
const legacyUcMd = [
  "```mermaid",
  "flowchart LR",
  '  C["( Stick Man )\\nClient"]',
  '  subgraph "Système GAB"',
  '    UC1(["Retirer des espèces"])',
  '    UC2(["S\'authentifier"])',
  "  end",
  '  SB["«actor»\\nSystème de la Banque"]',
  "  C --> UC1",
  '  UC1 -.->|"«include»"| UC2',
  "  UC1 --> SB",
  "```",
].join("\n");
sandbox.SekouMarkdown.renderFormattedText(legacyUcContainer, legacyUcMd, true);
const legacySvg = legacyUcContainer.findAll((el) => el.className === "mermaid-stage")[0]?.innerHTML || "";
assertTrue(
  legacySvg.includes('class="uml-stickman"') &&
    !legacySvg.includes("\\n") &&
    !legacySvg.includes("( Stick Man )"),
  "Ancien flowchart '( Stick Man )\\nClient' converti automatiquement en vrai bonhomme Stick Man sans \\n"
);

// 7. Export Draw.io (.drawio / mxGraph XML avec shape=umlActor)
const ucModel = sandbox.SekouVisuals.parseUseCaseModel(ucMd.replace(/```mermaid|```/g, ""));
const drawioXml = sandbox.SekouVisuals.buildUseCaseDrawioXml(ucModel, "GAB UML");
assertTrue(
  drawioXml.includes("<mxfile") &&
    drawioXml.includes("shape=umlActor") &&
    drawioXml.includes("Retirer de l&apos;argent") &&
    drawioXml.includes('edge="1"'),
  "Export Draw.io (.drawio) UML génère un XML mxGraph valide avec vrais acteurs shape=umlActor"
);

// 8. classDiagram : guillemets sur libellés de relation retirés (évite &quot;...&quot;)
const cleanedClass = sandbox.SekouVisuals.sanitizeMermaidCode(
  'classDiagram\n  ab1 -- ex1 : "est lié à"\n  em1 ..> ex1 : "concerne"'
);
assertTrue(
  cleanedClass.includes("ab1 -- ex1 : est lié à") &&
    !cleanedClass.includes('"est lié à"') &&
    cleanedClass.includes("em1 ..> ex1 : concerne"),
  "classDiagram : guillemets parasites autour des libellés de relation nettoyés (fini &quot;)"
);

// 9. Démarrage réel de Frontend/app.js contre tous les IDs de Frontend/index.html (anti-TDZ / anti-crash au boot)
{
  const htmlSrc = fs.readFileSync(path.join(rootDir, "Frontend/index.html"), "utf8");
  const ids = new Set();
  for (const m of htmlSrc.matchAll(/\bid="([^"]+)"/g)) ids.add(m[1]);
  const elMap = new Map();
  const makeStubEl = (id) => {
    const el = new FakeElement("div");
    el.id = id;
    el.value = "";
    el.checked = false;
    el.files = [];
    el.scrollHeight = 40;
    el.scrollTop = 0;
    el.focus = () => {};
    el.click = () => {};
    el.reset = () => {};
    el.contains = () => false;
    el.closest = () => null;
    el.getBoundingClientRect = () => ({ left: 0, top: 0, right: 200, bottom: 40, width: 200, height: 40 });
    el.classList.remove = (...cls) => cls.forEach((c) => el.classList._set.delete(c));
    el.classList.toggle = (c, force) => {
      const on = force !== undefined ? Boolean(force) : !el.classList._set.has(c);
      if (on) el.classList._set.add(c);
      else el.classList._set.delete(c);
      return on;
    };
    el.querySelector = () => makeStubEl("q");
    el.querySelectorAll = () => [];
    return el;
  };
  ids.forEach((id) => elMap.set(id, makeStubEl(id)));

  const appRoot = makeStubEl("app-root");
  const appSandbox = {
    window: null,
    innerWidth: 1280,
    innerHeight: 800,
    location: { protocol: "https:", origin: "https://sekou-ai-0cfj.onrender.com", pathname: "/index.html", hash: "", href: "https://sekou-ai-0cfj.onrender.com/index.html" },
    localStorage: { _m: new Map(), getItem(k) { return this._m.get(k) ?? null; }, setItem(k, v) { this._m.set(k, String(v)); }, removeItem(k) { this._m.delete(k); } },
    document: {
      documentElement: makeStubEl("html"),
      body: makeStubEl("body"),
      getElementById: (id) => elMap.get(id) || null,
      querySelector: (sel) => (sel === ".app" ? appRoot : makeStubEl(sel)),
      querySelectorAll: () => [],
      createElement: (tag) => makeStubEl(tag),
      createTextNode: (t) => new FakeTextNode(t),
      addEventListener: () => {},
      removeEventListener: () => {},
    },
    navigator: { clipboard: { writeText: async () => {} } },
    fetch: async () => ({ ok: false, status: 401, json: async () => ({}) }),
    matchMedia: () => ({ matches: false, addEventListener: () => {} }),
    requestAnimationFrame: () => {},
    URL: { createObjectURL: () => "blob:mock", revokeObjectURL: () => {} },
    Blob: class {},
    TextEncoder,
    btoa: (s) => Buffer.from(s, "binary").toString("base64"),
    console,
    setTimeout: () => 0,
    clearTimeout: () => {},
    setInterval: () => 0,
    clearInterval: () => {},
    SekouMarkdown: sandbox.SekouMarkdown,
    SekouVisuals: sandbox.SekouVisuals,
  };
  appSandbox.window = appSandbox;
  appSandbox.globalThis = appSandbox;

  let bootErr = null;
  try {
    vm.runInNewContext(fs.readFileSync(path.join(rootDir, "Frontend/app.js"), "utf8"), appSandbox);
  } catch (e) {
    bootErr = e;
  }
  assertTrue(bootErr === null, `Démarrage complet de Frontend/app.js sans erreur${bootErr ? " (" + bootErr.message + ")" : ""}`);
}

// 10. Widget Quiz & Flashcards interactif ([[SEKOU_QUIZ]]...[[/SEKOU_QUIZ]])
{
  const quizContainer = new FakeElement("div");
  const quizMd =
    'Voici un QCM :\n\n[[SEKOU_QUIZ]]\n{"title":"Pointeurs C","mode":"quiz","questions":[{"question":"Que renvoie malloc en cas d\'échec ?","options":["NULL","0xFF","-1","void"],"answer":0,"explanation":"malloc renvoie NULL si la mémoire est insuffisante."}]}\n[[/SEKOU_QUIZ]]';
  sandbox.SekouMarkdown.renderFormattedText(quizContainer, quizMd, true);
  const quizCards = quizContainer.findAll((el) => el.className.includes("quiz-card"));
  const quizOpts = quizContainer.findAll((el) => el.tagName === "BUTTON" && el.className.includes("quiz-opt"));
  assertTrue(
    quizCards.length === 1 && quizOpts.length === 4 && quizContainer.textContent.includes("Pointeurs C"),
    "Widget Quiz interactif [[SEKOU_QUIZ]] rendu avec titre et 4 options cliquables"
  );
}

// 11. Moteur de schémas d'électronique numérique [[SEKOU_CIRCUIT]] (Compteur Johnson D_FF + toutes bascules & portes)
{
  const circContainer = new FakeElement("div");
  const johnsonSpec = {
    title: "Compteur Johnson 4 bits (Bascules D)",
    components: [
      { id: "U6", type: "CLOCK", label: "15 Hz", x: 1, y: 3 },
      { id: "U5", type: "NOT", x: 1, y: 2 },
      { id: "U1", type: "D_FF", x: 2, y: 2 },
      { id: "U2", type: "D_FF", x: 3, y: 2 },
      { id: "U3", type: "D_FF", x: 4, y: 2 },
      { id: "U4", type: "D_FF", x: 5, y: 2 },
      { id: "X1", type: "PROBE", label: "2.5 V", active: true, x: 2, y: 1 },
      { id: "X2", type: "PROBE", label: "2.5 V", x: 3, y: 1 },
      { id: "U7", type: "DCD_HEX", value: "1", x: 6, y: 1 },
    ],
    wires: [
      { from: "U6.OUT", to: "U1.CLK" },
      { from: "U6.OUT", to: "U2.CLK" },
      { from: "U6.OUT", to: "U3.CLK" },
      { from: "U6.OUT", to: "U4.CLK" },
      { from: "U5.Y", to: "U1.D" },
      { from: "U1.Q", to: "U2.D" },
      { from: "U2.Q", to: "U3.D" },
      { from: "U3.Q", to: "U4.D" },
      { from: "U4.Q", to: "U5.A" },
      { from: "U1.Q", to: "X1.IN" },
      { from: "U2.Q", to: "X2.IN" },
      { from: "U4.Q", to: "U7.D3" },
      { from: "U1.Q", to: "U7.D0" },
    ],
  };
  sandbox.SekouMarkdown.renderFormattedText(
    circContainer,
    `Schéma :\n\n[[SEKOU_CIRCUIT]]\n${JSON.stringify(johnsonSpec)}\n[[/SEKOU_CIRCUIT]]`,
    true
  );
  const cStage = circContainer.findAll((el) => el.className.includes("circuit-stage"))[0];
  const cSvg = cStage?.innerHTML || "";
  assertTrue(
    cSvg.includes("<svg") &&
      cSvg.includes("D_FF") &&
      cSvg.includes("NOT") &&
      cSvg.includes("15 Hz") &&
      cSvg.includes("DCD_HEX") &&
      cSvg.includes("#dc2626"),
    "Schéma [[SEKOU_CIRCUIT]] (Compteur Johnson D_FF + NOT + CLOCK + PROBE + DCD_HEX) rendu en SVG Multisim"
  );

  // Vérifie tous les composants de la photo 2 : JK_FF, T_FF, SR_FF, AND, NAND, OR, NOR, XOR, XNOR
  const allGatesSvg = sandbox.SekouVisuals.renderDigitalCircuitSvg({
    title: "Bibliothèque complète",
    components: [
      { id: "U8", type: "AND", x: 1, y: 1 },
      { id: "U9", type: "OR", x: 2, y: 1 },
      { id: "U10", type: "NOR", x: 3, y: 1 },
      { id: "U11", type: "NAND", x: 4, y: 1 },
      { id: "U15", type: "XOR", x: 5, y: 1 },
      { id: "U16", type: "XNOR", x: 6, y: 1 },
      { id: "U12", type: "JK_FF", x: 2, y: 2 },
      { id: "U13", type: "T_FF", x: 4, y: 2 },
      { id: "U14", type: "SR_FF", x: 6, y: 2 },
    ],
    wires: [
      { from: "U8.Y", to: "U12.J" },
      { from: "U12.Q", to: "U13.T" },
      { from: "U13.~Q", to: "U14.S" },
    ],
  });
  assertTrue(
    ["AND2", "OR2", "NOR2", "NAND2", "XOR2", "XNOR2", "JK_FF", "T_FF", "SR_FF"].every((tok) => allGatesSvg.includes(tok)),
    "Tous les composants (JK_FF, T_FF, SR_FF, AND, NAND, OR, NOR, XOR, XNOR) rendus proprement"
  );

  // Vérifie la résilience face aux formats JSON alternatifs (nodes/edges, coordonnées en pixels, fan-out, fences ```json)
  const altContainer = new FakeElement("div");
  const altSpec = {
    name: "Compteur Modulo 10 (Format Alternatif)",
    nodes: [
      { id: "CLK1", kind: "CLOCK", x: 50, y: 300, label: "1 Hz" },
      { id: "FF0", kind: "JK", x: 200, y: 180 },
      { id: "FF1", kind: "JK", x: 360, y: 180 },
      { id: "G1", kind: "NAND", x: 520, y: 300 },
    ],
    edges: [
      { source: "CLK1.OUT", target: ["FF0.CLK", "FF1.CLK"] },
      { from: "FF0", from_pin: "Q", to: "G1", to_pin: "A" },
      { from: "FF1", from_pin: "Q", to: "G1", to_pin: "B" },
      { from: "G1.Y", to: ["FF0.RESET", "FF1.RESET"] },
    ],
  };
  sandbox.SekouMarkdown.renderFormattedText(
    altContainer,
    "[[SEKOU_CIRCUIT]]\n```json\n" + JSON.stringify(altSpec) + "\n```\n[[/SEKOU_CIRCUIT]]",
    true
  );
  const altStage = altContainer.findAll((el) => el.className.includes("circuit-stage"))[0];
  const altSvg = altStage?.innerHTML || "";
  assertTrue(
    altSvg.includes("<svg") && altSvg.includes("JK_FF") && altSvg.includes("NAND2") && altSvg.includes("#dc2626"),
    "Schéma [[SEKOU_CIRCUIT]] tolère nodes/edges, pixels x/y, fan-out tableau et fences ```json"
  );

  // Reproduit exactement le cas de la capture (type: "JK_FLIP_FLOP", GATE1.IN génériques, bus CLR/RESET vers 4 bascules)
  const mod10RealSvg = sandbox.SekouVisuals.renderDigitalCircuitSvg({
    title: "Compteur Modulo 10 JK",
    components: [
      { id: "CLK", type: "CLOCK", label: "1 Hz", x: 1, y: 2 },
      { id: "JK0", type: "JK_FLIP_FLOP", x: 2, y: 1 },
      { id: "JK1", type: "JK_FLIP_FLOP", x: 3, y: 1 },
      { id: "JK2", type: "JK_FLIP_FLOP", x: 4, y: 1 },
      { id: "JK3", type: "JK_FLIP_FLOP", x: 5, y: 1 },
      { id: "GATE1", type: "AND_GATE", x: 4, y: 3 },
    ],
    wires: [
      { from: "CLK.OUT", to: "JK0.CLK" },
      { from: "JK0.Q", to: "JK1.CLK" },
      { from: "JK1.Q", to: "JK2.CLK" },
      { from: "JK2.Q", to: "JK3.CLK" },
      { from: "JK1.Q", to: "GATE1.IN" },
      { from: "JK3.Q", to: "GATE1.IN" },
      { from: "GATE1.OUT", to: "JK0.CLR" },
      { from: "GATE1.OUT", to: "JK1.CLR" },
      { from: "GATE1.OUT", to: "JK2.CLR" },
      { from: "GATE1.OUT", to: "JK3.CLR" },
    ],
  });
  const redWireCount = (mod10RealSvg.match(/stroke="#dc2626"/g) || []).length;
  assertTrue(
    mod10RealSvg.includes("JK_FF") &&
      mod10RealSvg.includes("AND2") &&
      redWireCount >= 10,
    `Cas réel Modulo-10 JK_FLIP_FLOP + AND_GATE + CLR/IN : 4 vraies bascules JK_FF + ${redWireCount} segments de fils rouges tracés`
  );

  // Vérifie qu'un JSON vide n'affiche JAMAIS un cadre blanc vide silencieux
  const emptyCard = sandbox.SekouVisuals.createDigitalCircuitCard({ title: "Vide" });
  const emptyFb = emptyCard.findAll((el) => el.className === "mermaid-fallback");
  assertTrue(
    emptyFb.length === 1 && emptyFb[0].textContent.includes("Aucun composant exploitable"),
    "Schéma [[SEKOU_CIRCUIT]] vide affiche un message explicite au lieu d'un cadre blanc vide"
  );

  // 12. Widget Cisco Packet Tracer [[SEKOU_NETWORK]] : icônes Cisco, câbles Droit/Croisé/Série/Fibre, zones VLAN, panneau CLI IOS
  const ptContainer = new FakeElement("div");
  const ptSpec = {
    title: "Topologie Router-on-a-Stick ESP",
    devices: [
      { id: "ISP", type: "CLOUD", label: "Internet WAN", x: 1, y: 1 },
      { id: "R1", type: "ROUTER", model: "2911", ip: "192.168.10.1", x: 2, y: 1 },
      { id: "ASA1", type: "FIREWALL", model: "ASA 5506", x: 3, y: 1 },
      { id: "SW1", type: "SWITCH", model: "2960", x: 2, y: 2 },
      { id: "MLS1", type: "L3_SWITCH", model: "3560", x: 4, y: 2 },
      { id: "PC0", type: "PC", ip: "192.168.10.10/24", x: 1, y: 3 },
      { id: "SRV1", type: "SERVER", label: "DHCP/DNS", ip: "192.168.20.2/24", x: 3, y: 3 },
      { id: "AP1", type: "AP", label: "Wi-Fi Salle TP", x: 4, y: 3 },
    ],
    links: [
      { from: "ISP", from_port: "S0/0", to: "R1", to_port: "S0/0/0", cable: "serial", dce: "from", status: "up" },
      { from: "R1", from_port: "G0/0", to: "SW1", to_port: "G0/1", cable: "straight", label: "Trunk 802.1Q", status: "up" },
      { from: "R1", from_port: "G0/1", to: "ASA1", to_port: "G1/1", cable: "crossover", status: "up" },
      { from: "SW1", from_port: "G0/2", to: "MLS1", to_port: "G0/1", cable: "fiber", status: "stp" },
      { from: "SW1", from_port: "Fa0/1", to: "PC0", to_port: "Fa0", cable: "straight", status: "up" },
      { from: "SW1", from_port: "Fa0/24", to: "SRV1", to_port: "Fa0", cable: "straight", status: "up" },
      { from: "MLS1", from_port: "Fa0/5", to: "AP1", to_port: "Port0", cable: "straight", status: "up" },
    ],
    zones: [
      { label: "VLAN 10 · Étudiants", color: "#dbeafe", devices: ["PC0"] },
      { label: "VLAN 20 · Serveurs", color: "#fef3c7", devices: ["SRV1"] },
    ],
    configs: {
      R1: "enable\nconfigure terminal\nhostname R1\ninterface G0/0.10\n encapsulation dot1Q 10\n ip address 192.168.10.1 255.255.255.0",
      SW1: "enable\nconfigure terminal\nhostname SW1\nvlan 10\n name Etudiants",
    },
  };
  sandbox.SekouMarkdown.renderFormattedText(
    ptContainer,
    `Topologie :\n\n[[SEKOU_NETWORK]]\n${JSON.stringify(ptSpec)}\n[[/SEKOU_NETWORK]]`,
    true
  );
  const ptStage = ptContainer.findAll((el) => el.className.includes("pt-stage"))[0];
  const ptSvg = ptStage?.innerHTML || "";
  const ptCliPanel = ptContainer.findAll((el) => el.className === "pt-cli-panel")[0];
  const ptCliTabs = ptContainer.findAll((el) => el.className.split(/\s+/).includes("pt-cli-tab"));
  assertTrue(
    ptSvg.includes("<svg") &&
      ptSvg.includes("pt-router") &&
      ptSvg.includes("pt-switch") &&
      ptSvg.includes("pt-firewall") &&
      ptSvg.includes("pt-cloud") &&
      ptSvg.includes("pt-server") &&
      ptSvg.includes("pt-ap") &&
      ptSvg.includes("Trunk 802.1Q") &&
      ptSvg.includes("#dc2626") &&
      ptSvg.includes("#f97316") &&
      ptSvg.includes("VLAN 10") &&
      ptCliPanel &&
      ptCliTabs.length === 2,
    "Topologie Cisco Packet Tracer [[SEKOU_NETWORK]] rendue (icônes Cisco, câbles Série/Fibre/Croisé/Droit, zones VLAN, panneau CLI IOS 2 onglets)"
  );

  // Format alternatif Packet Tracer (nodes/connections sans x/y -> auto-layout hiérarchique)
  const ptAutoSvg = sandbox.SekouVisuals.renderPacketTracerSvg({
    name: "Auto-layout OSPF",
    nodes: [
      { id: "R1", model: "1941" },
      { id: "R2", model: "2911" },
      { id: "SW1", model: "2960" },
      { id: "PC1", ip: "10.0.1.10/24" },
    ],
    connections: [
      { source: "R1.S0/0/0", target: "R2.S0/0/0" },
      { source: "R1.G0/0", target: "SW1.G0/1" },
      { source: "SW1.Fa0/1", target: "PC1.Fa0" },
    ],
  });
  assertTrue(
    ptAutoSvg.includes("pt-router") && ptAutoSvg.includes("pt-switch") && ptAutoSvg.includes("pt-pc") && ptAutoSvg.includes("#dc2626"),
    "Cisco Packet Tracer : format alternatif nodes/connections sans x/y auto-placé + détection câble Série S0/0/0"
  );

  // 13. Logigramme combinatoire (INPUT A/B/C -> NOT -> AND -> OR -> PROBE horizontale S)
  const combSvg = sandbox.SekouVisuals.renderDigitalCircuitSvg({
    title: "Logigramme combinatoire S = (~A.B) + C",
    components: [
      { id: "A", type: "INPUT", label: "A", x: 1, y: 1 },
      { id: "B", type: "INPUT", label: "B", x: 1, y: 2 },
      { id: "C", type: "INPUT", label: "C", x: 1, y: 3 },
      { id: "N1", type: "NOT", x: 2, y: 1 },
      { id: "G1", type: "AND", x: 3, y: 1 },
      { id: "G2", type: "OR", x: 4, y: 2 },
      { id: "S", type: "PROBE", label: "S", active: true, x: 5, y: 2 },
    ],
    wires: [
      { from: "A.OUT", to: "N1.A" },
      { from: "N1.Y", to: "G1.A" },
      { from: "B.OUT", to: "G1.B" },
      { from: "G1.Y", to: "G2.A" },
      { from: "C.OUT", to: "G2.B" },
      { from: "G2.Y", to: "S.IN" },
    ],
  });
  const combWires = (combSvg.match(/stroke="#dc2626"/g) || []).length;
  assertTrue(
    combSvg.includes("NOT") && combSvg.includes("AND2") && combSvg.includes("OR2") && combWires >= 6,
    `Logigramme combinatoire (INPUT + NOT + AND + OR + PROBE horizontale) rendu avec ${combWires} liaisons rouges`
  );

  // 14. Réparation Mermaid pour formes hybrides invalides de la capture : P1{("(1, 0) - Position Perdante")}
  const fixedNimMermaid = sandbox.SekouVisuals.sanitizeMermaidCode(
    'flowchart TD\n  S(["Début: (3, 3)"])\n  N1[("(3, 2)")]\n  P1{("(1, 0) - Position Perdante")}\n  S -->|Prendre 1| N1'
  );
  assertTrue(
    fixedNimMermaid.includes('P1{"(1, 0) - Position Perdante"}') && !fixedNimMermaid.includes('{("'),
    'Sanitisation Mermaid : délimiteur hybride invalide P1{("...")} réparé en losange valide P1{"..."}'
  );

  // 15. Moteur natif Théorie des Graphes [[SEKOU_THEORY_GRAPH]] : Jeu de Nim (DAG) + Dijkstra bidirectionnel + boucle
  const gtContainer = new FakeElement("div");
  const nimSpec = {
    title: "Graphe du jeu de Nim (3, 3)",
    directed: true,
    layout: "dag",
    nodes: [
      { id: "S", label: "(3, 3)", role: "start", sublabel: "Début" },
      { id: "N1", label: "(3, 2)", role: "winning" },
      { id: "N4", label: "(2, 2)", role: "losing", sublabel: "Noyau" },
      { id: "P1", label: "(1, 0)", role: "winning" },
      { id: "P0", label: "(0, 0)", role: "losing", double: true, sublabel: "Perdant" },
    ],
    edges: [
      { from: "S", to: "N1", label: "Prendre 1" },
      { from: "N1", to: "N4", label: "Prendre 1", highlight: true },
      { from: "N4", to: "P1", label: "Prendre 2" },
      { from: "P1", to: "P0", label: "Prendre 1", highlight: true },
    ],
    legend: [
      { label: "Position gagnante", color: "#16a34a" },
      { label: "Position perdante", color: "#dc2626" },
    ],
  };
  sandbox.SekouMarkdown.renderFormattedText(
    gtContainer,
    `Graphe :\n\n[[SEKOU_THEORY_GRAPH]]\n${JSON.stringify(nimSpec)}\n[[/SEKOU_THEORY_GRAPH]]`,
    true
  );
  const gtStage = gtContainer.findAll((el) => el.className.includes("gt-stage"))[0];
  const gtSvg = gtStage?.innerHTML || "";
  assertTrue(
    gtSvg.includes("<svg") &&
      gtSvg.includes("(3, 3)") &&
      gtSvg.includes("(0, 0)") &&
      gtSvg.includes("Prendre 1") &&
      gtSvg.includes("Position gagnante") &&
      gtSvg.includes("<marker"),
    "Graphe natif [[SEKOU_THEORY_GRAPH]] (Jeu de Nim DAG + légende + flèches + badges) rendu en SVG propre"
  );

  // Graphe circulaire avec arcs bidirectionnels courbés + boucle réflexive (automate / Markov / Dijkstra)
  const circGtSvg = sandbox.SekouVisuals.renderTheoryGraphSvg({
    title: "Chaîne de Markov / Dijkstra",
    directed: true,
    layout: "circular",
    nodes: [
      { id: "A", label: "A", role: "start", sublabel: "d=0" },
      { id: "B", label: "B", sublabel: "d=4" },
      { id: "C", label: "C", role: "end", double: true, sublabel: "d=7" },
    ],
    edges: [
      { from: "A", to: "B", weight: "4", highlight: true },
      { from: "B", to: "A", weight: "2" },
      { from: "B", to: "C", weight: "3", highlight: true },
      { from: "C", to: "C", weight: "0.5" },
    ],
  });
  assertTrue(
    circGtSvg.includes("<path d=\"M ") && circGtSvg.includes("0.5") && circGtSvg.includes("d=7"),
    "Graphe natif [[SEKOU_THEORY_GRAPH]] (Circulaire : arcs bidirectionnels courbés + boucle réflexive + poids) OK"
  );

  // 16. Moteur natif MERISE MCT [[SEKOU_MCT]] : cas d'étude complet Pré-inscriptions (cours Pr. Samba DIAW — ESP)
  const mctContainer = new FakeElement("div");
  const mctSpec = {
    title: "MCT — Gestion des Pré-inscriptions (ESP)",
    events: [
      { id: "ext1", code: "ext 1", label: "Dépôt de Dossier", type: "external" },
      { id: "ext2", code: "ext 2", label: "Complément du dossier", type: "external" },
      { id: "ext3", code: "ext 3", label: "Date du jour", type: "external" },
      { id: "int1", code: "int 1", label: "Pré-inscription validée", type: "internal" },
      { id: "int2", code: "int 2", label: "Dossier mis en attente", type: "internal" },
      { id: "int3", code: "int 3", label: "Dossier rejeté", type: "internal" },
      { id: "int4", code: "int 4", label: "Dossier supprimé", type: "internal" },
    ],
    operations: [
      {
        id: "OP1",
        name: "Traitement du Dossier",
        inputs: ["ext1"],
        sync: "ext 1",
        actions: ["Vérification complétude des pièces", "Avis"],
        rules: [
          { label: "Complet", outputs: ["int1"] },
          { label: "NON Complet", outputs: ["int2"] },
        ],
      },
      {
        id: "OP2",
        name: "Re-Traitement du Dossier",
        inputs: ["ext2", "int2"],
        sync: "ext 2 et int 2",
        sync_condition: "ext2.NumDossier = int2.NumDossier",
        actions: ["Vérification des pièces", "Avis"],
        rules: [
          { label: "Complet", outputs: ["int1"] },
          { label: "NON Complet", outputs: ["int2"] },
        ],
      },
      {
        id: "OP3",
        name: "Rejet Dossier",
        inputs: ["ext3", "int2"],
        sync: "ext 3 et int 2",
        sync_condition: "ext3 = int2.JJ/MM/AAAA + 15 à 00 heures",
        actions: ["Vérifier le délai", "Rejet motivé"],
        rules: [{ label: "Toujours", outputs: ["int3"] }],
      },
      {
        id: "OP4",
        name: "Suppression Dossier",
        inputs: ["ext2", "int3"],
        sync: "ext 2 et int 3",
        sync_condition: "ext2.NumDossier = int3.NumDossier",
        actions: ["Supprimer le dossier"],
        rules: [{ label: "Toujours", outputs: ["int4"] }],
      },
    ],
  };
  sandbox.SekouMarkdown.renderFormattedText(
    mctContainer,
    `MCT :\n\n[[SEKOU_MCT]]\n${JSON.stringify(mctSpec)}\n[[/SEKOU_MCT]]`,
    true
  );
  const mctStage = mctContainer.findAll((el) => el.className.includes("mct-stage"))[0];
  const mctSvg = mctStage?.innerHTML || "";
  const mctTabs = mctContainer.findAll((el) => el.className.split(/\s+/).includes("mct-op-tab"));
  assertTrue(
    mctSvg.includes("<svg") &&
      mctSvg.includes("mct-external") &&
      mctSvg.includes("mct-internal") &&
      mctSvg.includes("mct-sync") &&
      mctSvg.includes("mct-operation") &&
      mctSvg.includes('stroke-dasharray="8 5"') &&
      mctSvg.includes("ext2.NumDossier = int2.NumDossier") &&
      mctSvg.includes("OP1: Traitement du Dossier") &&
      mctSvg.includes("NON Complet") &&
      mctSvg.includes("Toujours") &&
      mctTabs.length === 5,
    "MCT MERISE [[SEKOU_MCT]] (Pré-inscriptions OP1..OP4, ovales ext/int, synchro ▼, conditions rouges, règles et 5 onglets) OK"
  );
}

console.log(`\nRésultat Frontend : ${passed} réussi(s), ${failed} échoué(s).`);
process.exit(failed > 0 ? 1 : 0);
