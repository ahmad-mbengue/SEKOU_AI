const API_URL = window.SEKOU_API_URL ?? "/api"; // adresse dynamique du backend (local ou Render) 

//  Éléments de la page 
const appContainer = document.querySelector(".app");
const sidebar = document.getElementById("sidebar");
const scrim = document.getElementById("scrim");
const menuBtn = document.getElementById("menu-btn");
const toggleSidebarBtn = document.getElementById("toggle-sidebar");
const scroller = document.getElementById("chat-scroll");
const chat = document.getElementById("chat");
const welcomeEl = document.getElementById("welcome");
const welcomeName = document.getElementById("welcome-name");
const chatList = document.getElementById("chat-list");
const avatar = document.getElementById("avatar");
const userNameEl = document.getElementById("user-name");
const profileBtn = document.getElementById("profile-btn");
const profileMenu = document.getElementById("profile-menu");
const popoverAvatar = document.getElementById("popover-avatar");
const popoverName = document.getElementById("popover-name");
const userRoleEl = document.getElementById("user-role");
const popoverBadge = document.getElementById("popover-badge");
const speakBox = document.getElementById("speak");
const logoutBtn = document.getElementById("logout-btn");
const chatContextMenu = document.getElementById("chat-context-menu");
const pinActionLabel = document.getElementById("pin-action-label");
const lockActionLabel = document.getElementById("lock-action-label");
const toastEl = document.getElementById("toast");

// Éléments du formulaire et des pièces jointes (+)
const form = document.getElementById("form");
const text = document.getElementById("text");
const mic = document.getElementById("mic");
const sendBtn = document.getElementById("send");
const stopBtn = document.getElementById("stop-btn");
const handsFreeBtn = document.getElementById("handsfree-btn");
const attachBtn = document.getElementById("attach");
const attachMenu = document.getElementById("attach-menu");
const btnUploadFile = document.getElementById("btn-upload-file");
const fileInput = document.getElementById("file-input");
const attachmentsPreview = document.getElementById("attachments-preview");
const composerBar = document.getElementById("composer-bar");
const modeIndicator = document.getElementById("mode-indicator");
const clearModeBtn = document.getElementById("clear-mode-btn");

// Éléments de la modale Base documentaire ESP (RAG)
const openDocsBtn = document.getElementById("open-docs-btn");
const docsModal = document.getElementById("docs-modal");
const closeDocsBtn = document.getElementById("close-docs-btn");
const docsSearchForm = document.getElementById("docs-search-form");
const docsSearchInput = document.getElementById("docs-search-input");
const docsSearchResults = document.getElementById("docs-search-results");
const docsReadonlyNote = document.getElementById("docs-readonly-note");
const docsCreateForm = document.getElementById("docs-create-form");
const docFileImport = document.getElementById("doc-file-import");
const docFolderImport = document.getElementById("doc-folder-import");
const docsImportStatus = document.getElementById("docs-import-status");
const docsCountEl = document.getElementById("docs-count");
const docsListEl = document.getElementById("docs-list");
const docsStatsEl = document.getElementById("docs-stats");

let user = null;            // utilisateur connecté
let conversationId = null;  // conversation affichée
let busy = false;           // une réponse est en cours d'attente
let handsFree = false;      // mode mains libres activé
let currentUtterance = null; // référence globale pour éviter le ramasse-miettes Chrome/Edge
let activeContextConversation = null; // conversation ciblée par le menu 3 points
let toastTimer = null;
let attachedFiles = [];     // liste des fichiers préparés pour l'envoi
let imageMode = false;      // mode création d'image actif
let activeGeneration = null; // requête /chat.php en cours ({ controller, aborted, thinking, wait, meBubble })

// Notification Toast
function showToast(message) {
  if (!toastEl) return;
  toastEl.textContent = message;
  toastEl.hidden = false;
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { toastEl.hidden = true; }, 3200);
}

// ===== Appels au backend =====
async function api(path, options = {}) {
  const res = await fetch(API_URL + path, { credentials: "include", ...options });
  if (res.status === 401) {
    location.href = "login.html";
    return new Promise(() => {});
  }
  return res;
}

function postJson(path, data, extraOptions = {}) {
  return api(path, {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify(data),
    ...extraOptions,
  });
}

// ===== Gestion de la barre latérale (Photo 1) =====
function isDesktop() {
  return window.innerWidth >= 900;
}

function openSidebar() {
  if (isDesktop()) {
    appContainer.classList.remove("sidebar-collapsed");
    localStorage.setItem("sidebar_collapsed", "false");
  } else {
    sidebar.classList.add("open");
    scrim.hidden = false;
  }
  menuBtn.setAttribute("aria-expanded", "true");
}

function closeSidebar() {
  if (isDesktop()) {
    appContainer.classList.add("sidebar-collapsed");
    localStorage.setItem("sidebar_collapsed", "true");
  } else {
    sidebar.classList.remove("open");
    scrim.hidden = true;
  }
  menuBtn.setAttribute("aria-expanded", "false");
  closeProfileMenu();
  closeContextMenu();
  closeAttachMenu();
}

function toggleSidebar() {
  if (isDesktop()) {
    const isCollapsed = appContainer.classList.toggle("sidebar-collapsed");
    localStorage.setItem("sidebar_collapsed", String(isCollapsed));
  } else {
    sidebar.classList.contains("open") ? closeSidebar() : openSidebar();
  }
}

menuBtn.addEventListener("click", openSidebar);
toggleSidebarBtn.addEventListener("click", toggleSidebar);
scrim.addEventListener("click", closeSidebar);

if (isDesktop() && localStorage.getItem("sidebar_collapsed") === "true") {
  appContainer.classList.add("sidebar-collapsed");
}

// ===== Ergonomie mobile : clavier virtuel (visualViewport) + gestes swipe tiroir =====
if (window.visualViewport) {
  const syncViewportHeight = () => {
    if (window.innerWidth > 899) {
      document.documentElement.style.removeProperty("--vvh");
      return;
    }
    const h = Math.round(window.visualViewport.height);
    if (h > 200) {
      document.documentElement.style.setProperty("--vvh", `${h}px`);
    }
  };
  window.visualViewport.addEventListener("resize", syncViewportHeight);
  window.visualViewport.addEventListener("scroll", syncViewportHeight);
  syncViewportHeight();
}

(() => {
  let edgeSwipe = null;
  document.addEventListener("touchstart", (e) => {
    if (isDesktop() || !e.touches || e.touches.length !== 1) return;
    const t = e.touches[0];
    const sidebarOpen = sidebar.classList.contains("open");
    if (!sidebarOpen && t.clientX <= 26) {
      edgeSwipe = { mode: "open", x: t.clientX, y: t.clientY };
    } else if (sidebarOpen && t.clientX <= 340) {
      edgeSwipe = { mode: "close", x: t.clientX, y: t.clientY };
    } else {
      edgeSwipe = null;
    }
  }, { passive: true });

  document.addEventListener("touchend", (e) => {
    if (!edgeSwipe || !e.changedTouches || !e.changedTouches[0]) return;
    const t = e.changedTouches[0];
    const dx = t.clientX - edgeSwipe.x;
    const dy = Math.abs(t.clientY - edgeSwipe.y);
    if (dy < 50) {
      if (edgeSwipe.mode === "open" && dx > 60) openSidebar();
      if (edgeSwipe.mode === "close" && dx < -55) closeSidebar();
    }
    edgeSwipe = null;
  }, { passive: true });
})();

// ===== Menu Profil / Paramètres (Photo 2) =====
function openProfileMenu() {
  closeContextMenu();
  closeAttachMenu();
  profileMenu.hidden = false;
  profileBtn.setAttribute("aria-expanded", "true");
}

function closeProfileMenu() {
  profileMenu.hidden = true;
  profileBtn.setAttribute("aria-expanded", "false");
}

profileBtn.addEventListener("click", (e) => {
  e.stopPropagation();
  profileMenu.hidden ? openProfileMenu() : closeProfileMenu();
});

document.getElementById("menu-upgrade")?.addEventListener("click", () => {
  closeProfileMenu();
  showToast("Vous disposez déjà de l'offre Sekou ESP illimitée !");
});

// ===== Sélecteur visuel de niveau d'effort IA (Slider coloré à 4 crans) =====
const EFFORT_LEVELS = [
  { key: "auto",     label: "Auto",   sub: "Sekou · Routage intelligent" },
  { key: "fast",     label: "Rapide", sub: "Sekou · Réponse éclair" },
  { key: "advanced", label: "Avancé", sub: "Sekou · Code, Maths & Docs" },
  { key: "expert",   label: "Expert", sub: "Sekou · Raisonnement profond" },
];

function setEffortMode(key) {
  const idx = Math.max(0, EFFORT_LEVELS.findIndex((l) => l.key === key));
  const lvl = EFFORT_LEVELS[idx] || EFFORT_LEVELS[0];

  const aiSel = document.getElementById("ai-mode-select");
  const trigger = document.getElementById("effort-trigger");
  const popover = document.getElementById("effort-popover");
  const ttl = document.getElementById("effort-title");
  const sub = document.getElementById("effort-subtitle");
  const pillVal = document.getElementById("effort-pill-val");
  const track = document.getElementById("effort-track");
  const fill = document.getElementById("effort-fill");
  const thumb = document.getElementById("effort-thumb");

  if (aiSel) aiSel.value = lvl.key;
  if (trigger) trigger.dataset.effort = lvl.key;
  if (popover) popover.dataset.effort = lvl.key;
  if (ttl) ttl.textContent = lvl.label;
  if (sub) sub.textContent = lvl.sub;
  if (pillVal) pillVal.textContent = lvl.label;

  if (track) {
    track.setAttribute("aria-valuenow", String(idx));
    track.setAttribute("aria-valuetext", lvl.label);
  }
  const frac = idx / 3;
  if (thumb) {
    thumb.style.left = `calc(2px + (100% - 36px) * ${frac})`;
  }
  if (fill) {
    fill.style.width = `calc(36px + (100% - 36px) * ${frac})`;
  }
  document.querySelectorAll("#effort-popover .effort-dot").forEach((dot) => {
    const s = Number(dot.dataset.stop);
    dot.classList.toggle("passed", s < idx);
  });
  document.querySelectorAll("#effort-popover .effort-step-btn").forEach((btn) => {
    btn.classList.toggle("active", btn.dataset.effortKey === lvl.key);
  });
}

// ===== Préférences & Personnalisation utilisateur =====
const DEFAULT_PREFS = {
  theme: "auto",
  font_size: "normal",
  response_depth: "balanced",
  pedagogy_style: "pedagogical",
  default_ai_mode: "auto",
  preferred_languages: [],
  custom_instructions: "",
  voice_rate: 1,
  voice_name: "",
  send_shortcut: "enter",
  show_meta_badges: true,
  sidebar_items: { images: true, library: true, plugins: true, tools: true },
};

let userPrefs = (() => {
  try {
    const saved = JSON.parse(localStorage.getItem("sekou_prefs") || "{}");
    return { ...DEFAULT_PREFS, ...(saved && typeof saved === "object" ? saved : {}) };
  } catch {
    return { ...DEFAULT_PREFS };
  }
})();

function applyUserPreferences(prefs, syncAiSelect = false) {
  userPrefs = { ...DEFAULT_PREFS, ...(prefs || {}) };
  try { localStorage.setItem("sekou_prefs", JSON.stringify(userPrefs)); } catch {}

  const root = document.documentElement;
  if (userPrefs.theme === "light" || userPrefs.theme === "dark") {
    root.dataset.theme = userPrefs.theme;
  } else {
    delete root.dataset.theme;
  }
  if (userPrefs.font_size === "compact" || userPrefs.font_size === "large") {
    root.dataset.fontSize = userPrefs.font_size;
  } else {
    delete root.dataset.fontSize;
  }
  if (syncAiSelect) {
    if (typeof setEffortMode === "function") {
      setEffortMode(userPrefs.default_ai_mode || "auto");
    } else {
      const aiSel = document.getElementById("ai-mode-select");
      if (aiSel && ["auto", "fast", "advanced", "expert"].includes(userPrefs.default_ai_mode)) {
        aiSel.value = userPrefs.default_ai_mode;
      }
    }
  }
  const sb = { images: true, library: true, plugins: true, tools: true, ...(userPrefs.sidebar_items || {}) };
  document.querySelectorAll("[data-sidebar-key]").forEach((btn) => {
    const key = btn.dataset.sidebarKey;
    if (key && key in sb) btn.hidden = !sb[key];
  });
}
applyUserPreferences(userPrefs, true);

const customizeModal = document.getElementById("customize-modal");
const closeCustomizeBtn = document.getElementById("close-customize-btn");
const customizeForm = document.getElementById("customize-form");

function populateFrenchVoices() {
  const sel = document.getElementById("pref-voice-name");
  if (!sel || !("speechSynthesis" in window)) return;
  const voices = (speechSynthesis.getVoices() || []).filter((v) => /^fr/i.test(v.lang || ""));
  const current = userPrefs.voice_name || "";
  sel.textContent = "";
  const defOpt = document.createElement("option");
  defOpt.value = "";
  defOpt.textContent = "Voix par défaut du navigateur";
  sel.appendChild(defOpt);
  voices.forEach((v) => {
    const opt = document.createElement("option");
    opt.value = v.name;
    opt.textContent = `${v.name} (${v.lang})`;
    if (v.name === current) opt.selected = true;
    sel.appendChild(opt);
  });
}
if ("speechSynthesis" in window) {
  speechSynthesis.onvoiceschanged = populateFrenchVoices;
}

function hydrateCustomizeForm() {
  populateFrenchVoices();
  const setVal = (id, v) => { const el = document.getElementById(id); if (el) el.value = String(v); };
  setVal("pref-theme", userPrefs.theme);
  setVal("pref-font-size", userPrefs.font_size);
  setVal("pref-depth", userPrefs.response_depth);
  setVal("pref-style", userPrefs.pedagogy_style);
  setVal("pref-ai-mode", userPrefs.default_ai_mode);
  setVal("pref-custom", userPrefs.custom_instructions || "");
  setVal("pref-voice-rate", String(userPrefs.voice_rate || 1));
  setVal("pref-voice-name", userPrefs.voice_name || "");
  setVal("pref-send-shortcut", userPrefs.send_shortcut);
  const showMetaEl = document.getElementById("pref-show-meta");
  if (showMetaEl) showMetaEl.checked = userPrefs.show_meta_badges !== false;

  const cnt = document.getElementById("pref-custom-count");
  if (cnt) cnt.textContent = String((userPrefs.custom_instructions || "").length);

  const selectedLangs = Array.isArray(userPrefs.preferred_languages) ? userPrefs.preferred_languages : [];
  document.querySelectorAll("#pref-langs-chips .pref-chip").forEach((chip) => {
    chip.classList.toggle("selected", selectedLangs.includes(chip.dataset.lang));
  });
}

document.querySelectorAll("#pref-langs-chips .pref-chip").forEach((chip) => {
  chip.addEventListener("click", () => chip.classList.toggle("selected"));
});

document.getElementById("pref-custom")?.addEventListener("input", (e) => {
  const cnt = document.getElementById("pref-custom-count");
  if (cnt) cnt.textContent = String((e.target.value || "").length);
});

function openCustomizeModal() {
  if (!customizeModal) return;
  closeProfileMenu();
  hydrateCustomizeForm();
  customizeModal.hidden = false;
}
function closeCustomizeModal() {
  if (customizeModal) customizeModal.hidden = true;
}

closeCustomizeBtn?.addEventListener("click", closeCustomizeModal);
customizeModal?.addEventListener("click", (e) => {
  if (e.target === customizeModal) closeCustomizeModal();
});

document.getElementById("menu-customize")?.addEventListener("click", openCustomizeModal);

document.getElementById("pref-reset-btn")?.addEventListener("click", async () => {
  applyUserPreferences(DEFAULT_PREFS, true);
  hydrateCustomizeForm();
  try {
    await postJson("/auth.php?action=save_preferences", { preferences: DEFAULT_PREFS });
  } catch {}
  showToast("Préférences réinitialisées.");
});

customizeForm?.addEventListener("submit", async (e) => {
  e.preventDefault();
  const saveBtn = document.getElementById("pref-save-btn");
  const selectedLangs = Array.from(document.querySelectorAll("#pref-langs-chips .pref-chip.selected"))
    .map((c) => c.dataset.lang)
    .filter(Boolean);
  const nextPrefs = {
    theme: document.getElementById("pref-theme")?.value || "auto",
    font_size: document.getElementById("pref-font-size")?.value || "normal",
    response_depth: document.getElementById("pref-depth")?.value || "balanced",
    pedagogy_style: document.getElementById("pref-style")?.value || "pedagogical",
    default_ai_mode: document.getElementById("pref-ai-mode")?.value || "auto",
    preferred_languages: selectedLangs,
    custom_instructions: (document.getElementById("pref-custom")?.value || "").trim().slice(0, 400),
    voice_rate: parseFloat(document.getElementById("pref-voice-rate")?.value || "1") || 1,
    voice_name: document.getElementById("pref-voice-name")?.value || "",
    send_shortcut: document.getElementById("pref-send-shortcut")?.value || "enter",
    show_meta_badges: Boolean(document.getElementById("pref-show-meta")?.checked),
    sidebar_items: { images: true, library: true, tools: true, ...(userPrefs.sidebar_items || {}) },
  };
  applyUserPreferences(nextPrefs, true);
  if (saveBtn) saveBtn.disabled = true;
  try {
    const r = await postJson("/auth.php?action=save_preferences", { preferences: nextPrefs });
    const d = await r.json();
    if (!r.ok) throw new Error(d.error || "Erreur d'enregistrement.");
    if (d.preferences) applyUserPreferences(d.preferences, true);
    if (user) user.preferences = userPrefs;
    showToast("Personnalisation enregistrée !");
    closeCustomizeModal();
  } catch (err) {
    showToast("Erreur : " + err.message);
  } finally {
    if (saveBtn) saveBtn.disabled = false;
  }
});

const profileModal = document.getElementById("profile-modal");
const closeProfileBtn = document.getElementById("close-profile-btn");

function roleDisplayLabel(u) {
  if (u?.role_label) return u.role_label;
  switch (u?.role) {
    case "super_admin": return "Super Admin";
    case "admin": return "Administrateur";
    case "delegue": return "Délégué";
    default: return "Étudiant";
  }
}

function renderProfileModalData(u, activity = null) {
  if (!u) return;
  const shown = u.name ? u.name.charAt(0).toUpperCase() + u.name.slice(1) : "Utilisateur";
  const roleCode = u.role || "student";
  const roleLabel = roleDisplayLabel(u);

  const av = document.getElementById("profile-modal-avatar");
  const title = document.getElementById("profile-modal-title");
  const email = document.getElementById("profile-modal-email");
  const rolePill = document.getElementById("profile-role-pill");
  const statusVal = document.getElementById("profile-status-val");
  const roleVal = document.getElementById("profile-role-val");
  const deptVal = document.getElementById("profile-dept-val");
  const levelVal = document.getElementById("profile-level-val");
  const yearVal = document.getElementById("profile-year-val");
  const trackVal = document.getElementById("profile-track-val");
  const createdVal = document.getElementById("profile-created-val");
  const actPills = document.getElementById("profile-activity-pills");
  const capList = document.getElementById("profile-capabilities-list");
  const monBtn = document.getElementById("profile-open-mon-btn");

  if (av) av.textContent = shown.charAt(0);
  if (title) title.textContent = shown;
  if (email) email.textContent = u.email || "";
  if (rolePill) {
    rolePill.textContent = roleLabel;
    rolePill.className = `role-pill role-${roleCode}`;
  }
  if (statusVal) {
    const activeTxt = u.is_active === false ? "Désactivé" : "Actif";
    const verTxt = u.email_verified ? "E-mail vérifié" : "Non vérifié";
    statusVal.textContent = `${activeTxt} · ${verTxt}`;
  }
  if (roleVal) roleVal.textContent = roleLabel;
  if (deptVal) deptVal.textContent = `ESP Dakar · ${u.department || "Genie Informatique"}`;
  if (levelVal) levelVal.textContent = u.level || "2A";
  if (yearVal) yearVal.textContent = u.academic_year || "Non définie";
  if (trackVal) {
    trackVal.textContent = u.track_code
      ? `${u.track_code}${u.track_name ? " — " + u.track_name : ""}`
      : "Non défini";
  }
  if (createdVal) {
    if (u.created_at) {
      const dt = new Date(String(u.created_at).replace(" ", "T"));
      createdVal.textContent = isNaN(dt.getTime())
        ? String(u.created_at)
        : dt.toLocaleDateString("fr-FR", { day: "2-digit", month: "long", year: "numeric" });
    } else {
      createdVal.textContent = "—";
    }
  }
  if (monBtn) monBtn.hidden = !Boolean(u.can_view_monitoring);

  if (capList) {
    capList.textContent = "";
    const caps = Array.isArray(u.capabilities) && u.capabilities.length
      ? u.capabilities
      : ["Accès à l'assistant Sekou AI"];
    caps.forEach((txt) => {
      const li = document.createElement("li");
      li.textContent = txt;
      capList.appendChild(li);
    });
  }

  if (actPills) {
    actPills.textContent = "";
    const items = activity
      ? [
          `Discussions : ${activity.conversations_count ?? 0}`,
          `Messages : ${activity.messages_count ?? 0}`,
          `Requêtes aujourd'hui : ${activity.today_requests ?? 0}`,
          `Tokens aujourd'hui : ${activity.today_tokens ?? 0}`,
          `Changements parcours (mois) : ${activity.track_changes_used ?? 0}/${activity.track_changes_max ?? 3}`,
          activity.quota_mode === "enforce" && activity.rpm_limit
            ? `Limite : ${activity.rpm_limit} req/min`
            : "Quotas : mode observation",
        ]
      : ["Chargement de l'activité…"];
    items.forEach((txt) => {
      const sp = document.createElement("span");
      sp.className = "docs-stat-pill";
      sp.textContent = txt;
      actPills.appendChild(sp);
    });
  }
}

async function openProfileModal() {
  if (!profileModal) return;
  closeProfileMenu();
  profileModal.hidden = false;
  if (user) renderProfileModalData(user, null);
  try {
    const r = await api("/auth.php?action=profile");
    const d = await r.json();
    if (r.ok && d.user) {
      user = d.user;
      renderProfileModalData(d.user, d.activity || null);
    }
  } catch {
    if (user) renderProfileModalData(user, {});
  }
}

// ===== Navigation barre latérale : Images, Outils ESP, Menu "Plus", Personnaliser la barre =====
const navMoreBtn = document.getElementById("nav-more-btn");
const moreMenu = document.getElementById("more-menu");
const imagesModal = document.getElementById("images-modal");
const toolsModal = document.getElementById("tools-modal");
const sidebarPrefsModal = document.getElementById("sidebar-prefs-modal");

function closeMoreMenu() {
  if (!moreMenu || !navMoreBtn) return;
  moreMenu.hidden = true;
  navMoreBtn.setAttribute("aria-expanded", "false");
  navMoreBtn.classList.remove("active");
}

function openMoreMenu() {
  if (!moreMenu || !navMoreBtn) return;
  closeProfileMenu();
  closeContextMenu();
  closeAttachMenu();
  const rect = navMoreBtn.getBoundingClientRect();
  moreMenu.hidden = false;
  if (isDesktop()) {
    moreMenu.style.left = `${Math.min(rect.right + 8, window.innerWidth - 260)}px`;
    moreMenu.style.top = `${Math.min(rect.top, window.innerHeight - 240)}px`;
  } else {
    moreMenu.style.left = "14px";
    moreMenu.style.top = `${Math.min(rect.bottom + 6, window.innerHeight - 240)}px`;
  }
  navMoreBtn.setAttribute("aria-expanded", "true");
  navMoreBtn.classList.add("active");
}

navMoreBtn?.addEventListener("click", (e) => {
  e.stopPropagation();
  moreMenu?.hidden ? openMoreMenu() : closeMoreMenu();
});

document.addEventListener("click", (e) => {
  if (moreMenu && !moreMenu.hidden && !moreMenu.contains(e.target) && e.target !== navMoreBtn) {
    closeMoreMenu();
  }
});

async function openImagesModal() {
  if (!imagesModal) return;
  closeMoreMenu();
  closeSidebar();
  imagesModal.hidden = false;
  const grid = document.getElementById("images-gallery-grid");
  if (!grid) return;
  grid.innerHTML = '<p class="chat-list-empty">Chargement de tes images…</p>';
  try {
    const r = await api("/conversations.php?action=images");
    const d = await r.json();
    const imgs = d.images || [];
    grid.textContent = "";
    if (!imgs.length) {
      const p = document.createElement("p");
      p.className = "chat-list-empty";
      p.textContent = "Aucune image générée pour l'instant. Clique sur « Créer une image maintenant » pour commencer !";
      grid.appendChild(p);
      return;
    }
    imgs.forEach((im) => {
      const card = document.createElement("div");
      card.className = "gallery-card";
      const imgEl = document.createElement("img");
      imgEl.src = `data:${im.mime};base64,${im.data}`;
      imgEl.alt = im.title;
      imgEl.loading = "lazy";
      const foot = document.createElement("div");
      foot.className = "gallery-card-foot";
      const ttl = document.createElement("div");
      ttl.className = "gallery-card-title";
      ttl.textContent = im.title;
      const acts = document.createElement("div");
      acts.className = "gallery-card-acts";
      const openBtn = document.createElement("button");
      openBtn.type = "button";
      openBtn.className = "btn-mini";
      openBtn.textContent = "Ouvrir le chat";
      openBtn.addEventListener("click", () => {
        imagesModal.hidden = true;
        openConversation(im.conversation_id);
      });
      const dlA = document.createElement("a");
      dlA.className = "btn-mini";
      dlA.href = imgEl.src;
      dlA.download = `sekou_${im.message_id}.${im.mime.includes("png") ? "png" : "jpg"}`;
      dlA.textContent = "Télécharger";
      acts.append(openBtn, dlA);
      foot.append(ttl, acts);
      card.append(imgEl, foot);
      grid.appendChild(card);
    });
  } catch {
    grid.textContent = "Impossible de charger la galerie d'images.";
  }
}

document.getElementById("nav-images-btn")?.addEventListener("click", openImagesModal);
document.getElementById("close-images-btn")?.addEventListener("click", () => { if (imagesModal) imagesModal.hidden = true; });
imagesModal?.addEventListener("click", (e) => { if (e.target === imagesModal) imagesModal.hidden = true; });
document.getElementById("images-create-new-btn")?.addEventListener("click", () => {
  if (imagesModal) imagesModal.hidden = true;
  setImageMode(true);
  text.focus();
});

// ===== Catalogue Plugins Sekou AI =====
const pluginsModal = document.getElementById("plugins-modal");
const pluginsListEl = document.getElementById("plugins-catalog-list");
const pluginsActiveBadge = document.getElementById("plugins-active-badge");

function updatePluginsBadge(plugins) {
  if (!pluginsActiveBadge || !Array.isArray(plugins)) return;
  const activeCount = plugins.filter((p) => p.effective_enabled).length;
  pluginsActiveBadge.textContent = String(activeCount);
  pluginsActiveBadge.hidden = activeCount <= 0;
}

function renderPluginsCatalog(plugins, isSuperAdmin) {
  if (!pluginsListEl) return;
  updatePluginsBadge(plugins);
  pluginsListEl.textContent = "";
  if (!Array.isArray(plugins) || !plugins.length) {
    pluginsListEl.innerHTML = '<p class="chat-list-empty">Aucun plugin disponible.</p>';
    return;
  }

  plugins.forEach((pl) => {
    const card = document.createElement("div");
    card.className = `plugin-card${pl.effective_enabled ? " enabled" : ""}${!pl.globally_enabled ? " globally-off" : ""}`;

    const head = document.createElement("div");
    head.className = "plugin-card-head";

    const info = document.createElement("div");
    info.className = "plugin-card-info";
    const titleRow = document.createElement("div");
    titleRow.className = "plugin-title-row";
    const strong = document.createElement("strong");
    strong.textContent = pl.name;
    const cat = document.createElement("span");
    cat.className = "plugin-cat-pill";
    cat.textContent = pl.category || "Outil";
    titleRow.append(strong, cat);

    const tagline = document.createElement("div");
    tagline.className = "plugin-tagline";
    tagline.textContent = pl.tagline || "";
    info.append(titleRow, tagline);

    const swLabel = document.createElement("label");
    swLabel.className = "switch-mini";
    swLabel.title = pl.globally_enabled ? "Activer / désactiver pour mon compte" : "Désactivé globalement par le Super Admin";
    const cb = document.createElement("input");
    cb.type = "checkbox";
    cb.checked = Boolean(pl.effective_enabled);
    cb.disabled = !pl.globally_enabled;
    const slider = document.createElement("span");
    slider.className = "switch-slider";
    cb.addEventListener("change", async () => {
      cb.disabled = true;
      try {
        const r = await postJson("/plugins.php?action=toggle_user", { plugin_id: pl.id, enabled: cb.checked });
        const d = await r.json();
        if (!r.ok) throw new Error(d.error || "Erreur.");
        renderPluginsCatalog(d.plugins, isSuperAdmin);
        showToast(`${pl.name} ${cb.checked ? "activé" : "désactivé"}.`);
      } catch (err) {
        cb.checked = !cb.checked;
        cb.disabled = false;
        showToast("Erreur : " + err.message);
      }
    });
    swLabel.append(cb, slider);
    head.append(info, swLabel);

    const desc = document.createElement("p");
    desc.className = "plugin-desc";
    desc.textContent = pl.description || "";

    const foot = document.createElement("div");
    foot.className = "plugin-card-foot";

    if (!pl.globally_enabled) {
      const offNote = document.createElement("span");
      offNote.className = "plugin-off-note";
      offNote.textContent = "Désactivé par l'administrateur ESP";
      foot.appendChild(offNote);
    } else if (pl.sample_prompt) {
      const tryBtn = document.createElement("button");
      tryBtn.type = "button";
      tryBtn.className = "btn-mini";
      tryBtn.textContent = "Essayer dans le chat";
      tryBtn.addEventListener("click", () => {
        if (!pl.effective_enabled) {
          showToast("Active d'abord ce plugin pour l'utiliser.");
          return;
        }
        if (pluginsModal) pluginsModal.hidden = true;
        text.value = pl.sample_prompt;
        resizeComposer();
        updateRightButton();
        text.focus();
      });
      foot.appendChild(tryBtn);
    }

    if (isSuperAdmin) {
      const gWrap = document.createElement("label");
      gWrap.className = "plugin-global-row";
      const gCb = document.createElement("input");
      gCb.type = "checkbox";
      gCb.checked = Boolean(pl.globally_enabled);
      gCb.addEventListener("change", async () => {
        gCb.disabled = true;
        try {
          const r = await postJson("/plugins.php?action=toggle_global", { plugin_id: pl.id, enabled: gCb.checked });
          const d = await r.json();
          if (!r.ok) throw new Error(d.error || "Erreur.");
          renderPluginsCatalog(d.plugins, true);
          showToast(`${pl.name} ${gCb.checked ? "autorisé" : "coupé"} pour toute l'ESP.`);
        } catch (err) {
          gCb.checked = !gCb.checked;
          gCb.disabled = false;
          showToast("Erreur : " + err.message);
        }
      });
      const gTxt = document.createElement("span");
      gTxt.textContent = "Autorisé pour toute l'ESP";
      gWrap.append(gCb, gTxt);
      foot.appendChild(gWrap);
    }

    card.append(head, desc, foot);
    pluginsListEl.appendChild(card);
  });
}

async function openPluginsModal() {
  if (!pluginsModal) return;
  closeMoreMenu();
  if (!isDesktop()) closeSidebar();
  pluginsModal.hidden = false;
  if (pluginsListEl) pluginsListEl.innerHTML = '<p class="chat-list-empty">Chargement des plugins…</p>';
  try {
    const r = await api("/plugins.php");
    const d = await r.json();
    if (!r.ok) throw new Error(d.error || "Erreur.");
    renderPluginsCatalog(d.plugins || [], Boolean(d.is_super_admin));
  } catch (err) {
    if (pluginsListEl) pluginsListEl.textContent = "Impossible de charger les plugins : " + err.message;
  }
}

document.getElementById("nav-plugins-btn")?.addEventListener("click", openPluginsModal);
document.getElementById("close-plugins-btn")?.addEventListener("click", () => { if (pluginsModal) pluginsModal.hidden = true; });
pluginsModal?.addEventListener("click", (e) => { if (e.target === pluginsModal) pluginsModal.hidden = true; });

document.getElementById("nav-tools-btn")?.addEventListener("click", () => {
  closeMoreMenu();
  closeSidebar();
  if (toolsModal) toolsModal.hidden = false;
});
document.getElementById("close-tools-btn")?.addEventListener("click", () => { if (toolsModal) toolsModal.hidden = true; });
toolsModal?.addEventListener("click", (e) => { if (e.target === toolsModal) toolsModal.hidden = true; });
document.querySelectorAll("#tools-modal .tool-card").forEach((btn) => {
  btn.addEventListener("click", () => {
    const promptPrefix = btn.dataset.toolPrompt || "";
    if (toolsModal) toolsModal.hidden = true;
    text.value = promptPrefix;
    adjustComposerHeight();
    updateRightButton();
    text.focus();
  });
});

document.getElementById("more-flashcards")?.addEventListener("click", () => {
  closeMoreMenu();
  closeSidebar();
  text.value = "Crée 8 cartes de révision (Question / Réponse + mini QCM) basées sur mes cours ESP concernant : ";
  adjustComposerHeight();
  updateRightButton();
  text.focus();
});
document.getElementById("more-workspace")?.addEventListener("click", () => {
  closeMoreMenu();
  openDocsModal();
  document.querySelector('#docs-modal-tabs .modal-tab[data-tab="workspace"]')?.click();
});
document.getElementById("more-monitoring")?.addEventListener("click", () => {
  closeMoreMenu();
  openDocsModal();
  document.querySelector('#docs-modal-tabs .modal-tab[data-tab="monitoring"]')?.click();
});
document.getElementById("more-customize-sidebar")?.addEventListener("click", () => {
  closeMoreMenu();
  const sb = { images: true, library: true, plugins: true, tools: true, ...(userPrefs.sidebar_items || {}) };
  const cImg = document.getElementById("sb-toggle-images");
  const cLib = document.getElementById("sb-toggle-library");
  const cPlg = document.getElementById("sb-toggle-plugins");
  const cTls = document.getElementById("sb-toggle-tools");
  if (cImg) cImg.checked = Boolean(sb.images);
  if (cLib) cLib.checked = Boolean(sb.library);
  if (cPlg) cPlg.checked = Boolean(sb.plugins);
  if (cTls) cTls.checked = Boolean(sb.tools);
  if (sidebarPrefsModal) sidebarPrefsModal.hidden = false;
});
document.getElementById("close-sidebar-prefs-btn")?.addEventListener("click", () => { if (sidebarPrefsModal) sidebarPrefsModal.hidden = true; });
sidebarPrefsModal?.addEventListener("click", (e) => { if (e.target === sidebarPrefsModal) sidebarPrefsModal.hidden = true; });
document.getElementById("sidebar-prefs-form")?.addEventListener("submit", async (e) => {
  e.preventDefault();
  const nextPrefs = {
    ...userPrefs,
    sidebar_items: {
      images: Boolean(document.getElementById("sb-toggle-images")?.checked),
      library: Boolean(document.getElementById("sb-toggle-library")?.checked),
      plugins: Boolean(document.getElementById("sb-toggle-plugins")?.checked),
      tools: Boolean(document.getElementById("sb-toggle-tools")?.checked),
    },
  };
  applyUserPreferences(nextPrefs, false);
  try {
    await postJson("/auth.php?action=save_preferences", { preferences: nextPrefs });
  } catch {}
  if (sidebarPrefsModal) sidebarPrefsModal.hidden = true;
  showToast("Barre latérale mise à jour !");
});

function closeProfileModal() {
  if (profileModal) profileModal.hidden = true;
}

closeProfileBtn?.addEventListener("click", closeProfileModal);
profileModal?.addEventListener("click", (e) => {
  if (e.target === profileModal) closeProfileModal();
});
document.querySelector(".popover-user-header")?.addEventListener("click", openProfileModal);
document.getElementById("menu-profile")?.addEventListener("click", openProfileModal);

document.getElementById("profile-open-track-btn")?.addEventListener("click", () => {
  closeProfileModal();
  openDocsModal();
  document.querySelector('#docs-modal-tabs .modal-tab[data-tab="workspace"]')?.click();
});
document.getElementById("profile-open-mon-btn")?.addEventListener("click", () => {
  closeProfileModal();
  openDocsModal();
  document.querySelector('#docs-modal-tabs .modal-tab[data-tab="monitoring"]')?.click();
});

document.getElementById("menu-help")?.addEventListener("click", () => {
  closeProfileMenu();
  showToast("Besoin d'aide ? Contactez l'équipe Sekou de l'ESP.");
});

logoutBtn.addEventListener("click", async () => {
  try { await postJson("/auth.php?action=logout", {}); } catch {}
  location.href = "login.html";
});

// ===== Menu '+' & Ajout de photos et fichiers =====
function openAttachMenu() {
  closeProfileMenu();
  closeContextMenu();
  if (typeof closeEffortPopover === "function") closeEffortPopover();
  attachMenu.hidden = false;
  attachBtn.setAttribute("aria-expanded", "true");
}

function closeAttachMenu() {
  attachMenu.hidden = true;
  attachBtn.setAttribute("aria-expanded", "false");
}

attachBtn.addEventListener("click", (e) => {
  e.stopPropagation();
  attachMenu.hidden ? openAttachMenu() : closeAttachMenu();
});

btnUploadFile.addEventListener("click", () => {
  closeAttachMenu();
  fileInput.click();
});

// ===== Sélecteur "Ajouter depuis la bibliothèque ESP" =====
const libraryPickerModal = document.getElementById("library-picker-modal");
const closeLibPickerBtn = document.getElementById("close-lib-picker-btn");
const libPickerSearch = document.getElementById("lib-picker-search");
const libPickerList = document.getElementById("lib-picker-list");
const libPickerCounter = document.getElementById("lib-picker-counter");
const libPickerConfirm = document.getElementById("lib-picker-confirm");
const libPickerCancel = document.getElementById("lib-picker-cancel");
const libPickerOpenFull = document.getElementById("lib-picker-open-full");

let libPickerDocs = [];
const libPickerSelected = new Set();

function utf8ToBase64(str) {
  const bytes = new TextEncoder().encode(String(str || ""));
  let bin = "";
  const chunk = 0x8000;
  for (let i = 0; i < bytes.length; i += chunk) {
    bin += String.fromCharCode(...bytes.subarray(i, i + chunk));
  }
  return btoa(bin);
}

function updateLibPickerCounter() {
  const slotsLeft = Math.max(0, 5 - attachedFiles.length);
  const count = libPickerSelected.size;
  if (libPickerCounter) {
    libPickerCounter.textContent = `${count} sélectionné(s) · ${slotsLeft} emplacement(s) disponible(s)`;
  }
  if (libPickerConfirm) {
    libPickerConfirm.disabled = count === 0;
    libPickerConfirm.textContent = count > 0 ? `Joindre (${count})` : "Joindre la sélection";
  }
}

function renderLibPickerList() {
  if (!libPickerList) return;
  const q = (libPickerSearch?.value || "").trim().toLowerCase();
  const alreadyIds = new Set(attachedFiles.filter((f) => f.libraryDocId).map((f) => Number(f.libraryDocId)));
  const filtered = libPickerDocs.filter((d) => {
    if (!q) return true;
    const hay = `${d.title || ""} ${d.category || ""} ${d.department || ""} ${d.level || ""} ${d.excerpt || ""}`.toLowerCase();
    return hay.includes(q);
  });

  libPickerList.textContent = "";
  if (!filtered.length) {
    const empty = document.createElement("div");
    empty.className = "docs-empty";
    empty.textContent = q
      ? "Aucun document autorisé ne correspond à cette recherche."
      : "Aucun document disponible dans ton périmètre ESP pour le moment.";
    libPickerList.appendChild(empty);
    updateLibPickerCounter();
    return;
  }

  const scopeLabels = { promotion: "Promo", department: "Département", esp: "ESP" };
  filtered.forEach((doc) => {
    const id = Number(doc.id);
    const isAttached = alreadyIds.has(id);
    const isChecked = libPickerSelected.has(id);

    const row = document.createElement("label");
    row.className = `lib-picker-row${isChecked ? " selected" : ""}${isAttached ? " attached" : ""}`;

    const cb = document.createElement("input");
    cb.type = "checkbox";
    cb.checked = isChecked || isAttached;
    cb.disabled = isAttached;
    cb.addEventListener("change", () => {
      const slotsLeft = Math.max(0, 5 - attachedFiles.length);
      if (cb.checked) {
        if (libPickerSelected.size >= slotsLeft) {
          cb.checked = false;
          showToast("Maximum 5 fichiers par message.");
          return;
        }
        libPickerSelected.add(id);
        row.classList.add("selected");
      } else {
        libPickerSelected.delete(id);
        row.classList.remove("selected");
      }
      updateLibPickerCounter();
    });

    const info = document.createElement("div");
    info.className = "lib-picker-info";

    const top = document.createElement("div");
    top.className = "lib-picker-top";
    const titleEl = document.createElement("strong");
    titleEl.textContent = doc.title || `Document #${id}`;
    top.appendChild(titleEl);
    if (isAttached) {
      const tag = document.createElement("span");
      tag.className = "lib-picker-tag attached";
      tag.textContent = "Déjà joint";
      top.appendChild(tag);
    }

    const meta = document.createElement("div");
    meta.className = "lib-picker-meta";
    const parts = [
      doc.category,
      doc.department,
      doc.level,
      scopeLabels[doc.visibility_scope] || doc.visibility_scope,
    ].filter(Boolean);
    meta.textContent = parts.join(" · ");

    info.append(top, meta);
    if (doc.excerpt) {
      const ex = document.createElement("div");
      ex.className = "lib-picker-excerpt";
      ex.textContent = String(doc.excerpt).replace(/\s+/g, " ").trim();
      info.appendChild(ex);
    }

    row.append(cb, info);
    libPickerList.appendChild(row);
  });

  updateLibPickerCounter();
}

async function openLibraryPickerModal() {
  if (!libraryPickerModal) return;
  if (attachedFiles.length >= 5) {
    showToast("Maximum 5 fichiers déjà joints à ce message.");
    return;
  }
  libPickerSelected.clear();
  if (libPickerSearch) libPickerSearch.value = "";
  libraryPickerModal.hidden = false;
  if (libPickerList) {
    libPickerList.innerHTML = '<div class="docs-empty">Chargement des documents autorisés…</div>';
  }
  updateLibPickerCounter();
  try {
    const data = await getJson("/docs.php");
    libPickerDocs = Array.isArray(data.documents) ? data.documents : [];
    renderLibPickerList();
    libPickerSearch?.focus();
  } catch (err) {
    if (libPickerList) {
      libPickerList.textContent = "";
      const errDiv = document.createElement("div");
      errDiv.className = "docs-empty";
      errDiv.textContent = "Impossible de charger la bibliothèque : " + (err?.message || "erreur réseau");
      libPickerList.appendChild(errDiv);
    }
  }
}

function closeLibraryPickerModal() {
  if (libraryPickerModal) libraryPickerModal.hidden = true;
}

libPickerSearch?.addEventListener("input", renderLibPickerList);
closeLibPickerBtn?.addEventListener("click", closeLibraryPickerModal);
libPickerCancel?.addEventListener("click", closeLibraryPickerModal);
libraryPickerModal?.addEventListener("click", (e) => {
  if (e.target === libraryPickerModal) closeLibraryPickerModal();
});
libPickerOpenFull?.addEventListener("click", () => {
  closeLibraryPickerModal();
  openDocsModal();
});

libPickerConfirm?.addEventListener("click", async () => {
  const ids = [...libPickerSelected];
  if (!ids.length) return;
  libPickerConfirm.disabled = true;
  libPickerConfirm.textContent = "Chargement…";

  let added = 0;
  for (const id of ids) {
    if (attachedFiles.length >= 5) break;
    try {
      const data = await getJson(`/docs.php?action=view&id=${encodeURIComponent(id)}`);
      const doc = data?.document;
      if (!doc || typeof doc.raw_content !== "string") continue;
      const safeBase = String(doc.title || `document_${id}`)
        .replace(/[\\/:*?"<>|]+/g, "_")
        .trim()
        .slice(0, 80) || `document_${id}`;
      const filename = /\.(md|txt|csv|json)$/i.test(safeBase) ? safeBase : `${safeBase}.md`;
      const rawText = doc.raw_content;
      const b64 = utf8ToBase64(rawText);
      const byteSize = new TextEncoder().encode(rawText).length;
      attachedFiles.push({
        name: filename,
        size: byteSize,
        type: "text/markdown",
        data: `data:text/markdown;base64,${b64}`,
        previewUrl: null,
        libraryDocId: id,
      });
      added++;
    } catch (err) {
      showToast(`Accès refusé ou document #${id} indisponible.`);
    }
  }

  closeLibraryPickerModal();
  if (added > 0) {
    renderAttachments();
    updateRightButton();
    text.focus();
    showToast(`${added} document(s) de la bibliothèque joint(s).`);
  }
});

document.getElementById("btn-library")?.addEventListener("click", () => {
  closeAttachMenu();
  openLibraryPickerModal();
});

function setImageMode(on) {
  imageMode = Boolean(on);
  if (modeIndicator) modeIndicator.hidden = !imageMode;
  text.placeholder = imageMode ? "Décris l'image à créer…" : "Demande à Sekou…";
}
clearModeBtn?.addEventListener("click", () => setImageMode(false));

document.getElementById("btn-generate-image")?.addEventListener("click", () => {
  closeAttachMenu();
  setImageMode(true);
  text.focus();
});

// Traitement des fichiers sélectionnés, collés (Ctrl+V) ou déposés
async function normalizeImageToPngIfNeeded(file, dataUrl) {
  const t = (file.type || "").toLowerCase();
  if (!t.startsWith("image/") || t === "image/jpeg" || t === "image/jpg" || t === "image/png") {
    return { type: t || "application/octet-stream", data: dataUrl };
  }
  // Convertit WebP / GIF / BMP / SVG en PNG via Canvas pour compatibilité PDF + Vision
  return new Promise((resolve) => {
    const img = new Image();
    img.onload = () => {
      try {
        const canvas = document.createElement("canvas");
        canvas.width = img.naturalWidth || img.width;
        canvas.height = img.naturalHeight || img.height;
        const ctx = canvas.getContext("2d");
        ctx.drawImage(img, 0, 0);
        resolve({ type: "image/png", data: canvas.toDataURL("image/png") });
      } catch {
        resolve({ type: t, data: dataUrl });
      }
    };
    img.onerror = () => resolve({ type: t, data: dataUrl });
    img.src = dataUrl;
  });
}

async function attachSelectedFiles(fileList) {
  const files = Array.from(fileList || []);
  if (!files.length) return 0;

  let added = 0;
  for (const file of files) {
    if (attachedFiles.length >= 5) {
      showToast("Maximum 5 fichiers par message.");
      break;
    }
    if (file.size > 20 * 1024 * 1024) {
      showToast(`Le fichier "${file.name}" dépasse la limite de 20 Mo.`);
      continue;
    }
    const rawName = (file.name && file.name.trim()) ? file.name.trim()
      : (file.type && file.type.startsWith("image/")
        ? `capture-${new Date().toISOString().replace(/[:.]/g, "-").slice(0, 19)}.png`
        : "fichier");
    const rawB64 = await readFileAsBase64(file);
    const normalized = await normalizeImageToPngIfNeeded(file, rawB64);
    attachedFiles.push({
      name: rawName,
      size: file.size,
      type: normalized.type,
      data: normalized.data,
      previewUrl: normalized.type.startsWith("image/") ? URL.createObjectURL(file) : null,
    });
    added++;
  }

  renderAttachments();
  updateRightButton();
  text.focus();
  return added;
}

fileInput.addEventListener("change", async (e) => {
  await attachSelectedFiles(e.target.files);
  fileInput.value = "";
});

// Support du Ctrl+V (collage d'images, captures d'écran ou documents)
async function handlePasteFiles(e) {
  if (busy) return;
  const cd = e.clipboardData;
  if (!cd) return;

  const files = [];
  if (cd.items) {
    for (const item of cd.items) {
      if (item.kind === "file") {
        const f = item.getAsFile();
        if (f) files.push(f);
      }
    }
  }
  if (!files.length && cd.files && cd.files.length) {
    files.push(...cd.files);
  }

  if (files.length > 0) {
    e.preventDefault();
    const count = await attachSelectedFiles(files);
    if (count > 0) {
      showToast(`${count} fichier(s) collé(s) et prêt(s) à envoyer.`);
    }
  }
}

text.addEventListener("paste", handlePasteFiles);
document.addEventListener("paste", (e) => {
  if (e.target === text) return;
  if (docsModal && !docsModal.hidden) return;
  const activeTag = document.activeElement?.tagName;
  if (activeTag === "INPUT" || activeTag === "TEXTAREA") return;
  handlePasteFiles(e);
});

// Support du glisser-déposer (Drag & Drop) sur la barre de saisie
form.addEventListener("dragover", (e) => {
  e.preventDefault();
  form.classList.add("dragover");
});
form.addEventListener("dragleave", (e) => {
  if (!form.contains(e.relatedTarget)) {
    form.classList.remove("dragover");
  }
});
form.addEventListener("drop", async (e) => {
  e.preventDefault();
  form.classList.remove("dragover");
  if (busy) return;
  const files = e.dataTransfer?.files;
  if (files && files.length) {
    const count = await attachSelectedFiles(files);
    if (count > 0) showToast(`${count} fichier(s) ajouté(s).`);
  }
});

function readFileAsBase64(file) {
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(reader.result);
    reader.onerror = reject;
    reader.readAsDataURL(file);
  });
}

function renderAttachments() {
  attachmentsPreview.innerHTML = "";
  if (!attachedFiles.length) {
    attachmentsPreview.hidden = true;
    return;
  }
  attachmentsPreview.hidden = false;

  attachedFiles.forEach((f, idx) => {
    const pill = document.createElement("div");
    pill.className = "attachment-pill";

    if (f.previewUrl) {
      const img = document.createElement("img");
      img.src = f.previewUrl;
      img.className = "attach-thumb";
      img.alt = f.name;
      pill.appendChild(img);
    } else {
      const icon = document.createElement("div");
      icon.className = "attach-doc-icon";
      icon.innerHTML = f.libraryDocId
        ? '<svg viewBox="0 0 24 24"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg>'
        : '<svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>';
      pill.appendChild(icon);
    }

    const nameSpan = document.createElement("span");
    nameSpan.className = "attach-name";
    nameSpan.textContent = f.name;
    nameSpan.title = f.name;
    pill.appendChild(nameSpan);

    const removeBtn = document.createElement("button");
    removeBtn.type = "button";
    removeBtn.className = "attach-remove";
    removeBtn.title = "Retirer ce fichier";
    removeBtn.setAttribute("aria-label", "Retirer " + f.name);
    removeBtn.innerHTML = '<svg viewBox="0 0 24 24"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>';
    removeBtn.addEventListener("click", (e) => {
      e.stopPropagation();
      if (f.previewUrl) URL.revokeObjectURL(f.previewUrl);
      attachedFiles.splice(idx, 1);
      renderAttachments();
      updateRightButton();
    });
    pill.appendChild(removeBtn);

    attachmentsPreview.appendChild(pill);
  });
}

// ===== Menu contextuel 3 points (Photo 3) =====
function openContextMenu(e, conversation, wrapper) {
  closeProfileMenu();
  closeAttachMenu();
  activeContextConversation = conversation;

  const pinned = getPinnedSet().has(conversation.conversation_id);
  const locked = getLockedSet().has(conversation.conversation_id);
  pinActionLabel.textContent = pinned ? "Désépingler le chat" : "Épingler le chat";
  lockActionLabel.textContent = locked ? "Déverrouiller le chat" : "Verrouiller le chat";

  const rect = e.currentTarget.getBoundingClientRect();
  const menuWidth = 220;
  const menuHeight = 240;

  let left = rect.right - menuWidth;
  if (left < 10) left = 10;
  let top = rect.bottom + 4;
  if (top + menuHeight > window.innerHeight) {
    top = rect.top - menuHeight - 4;
  }

  chatContextMenu.style.left = `${left}px`;
  chatContextMenu.style.top = `${top}px`;
  chatContextMenu.hidden = false;

  document.querySelectorAll(".chat-item-wrapper").forEach(w => w.classList.remove("menu-open"));
  wrapper.classList.add("menu-open");
}

function closeContextMenu() {
  chatContextMenu.hidden = true;
  activeContextConversation = null;
  document.querySelectorAll(".chat-item-wrapper").forEach(w => w.classList.remove("menu-open"));
}

function getPinnedSet() {
  if (!user) return new Set();
  return new Set(JSON.parse(localStorage.getItem(`pinned:${user.id}`) || "[]"));
}
function savePinnedSet(set) {
  if (user) localStorage.setItem(`pinned:${user.id}`, JSON.stringify([...set]));
}
function getLockedSet() {
  if (!user) return new Set();
  return new Set(JSON.parse(localStorage.getItem(`locked:${user.id}`) || "[]"));
}
function saveLockedSet(set) {
  if (user) localStorage.setItem(`locked:${user.id}`, JSON.stringify([...set]));
}
function getArchivedSet() {
  if (!user) return new Set();
  return new Set(JSON.parse(localStorage.getItem(`archived:${user.id}`) || "[]"));
}
function saveArchivedSet(set) {
  if (user) localStorage.setItem(`archived:${user.id}`, JSON.stringify([...set]));
}

chatContextMenu.addEventListener("click", async (e) => {
  const row = e.target.closest("[data-action]");
  if (!row || !activeContextConversation) return;
  const action = row.dataset.action;
  const conv = activeContextConversation;
  closeContextMenu();

  switch (action) {
    case "share":
      try {
        const shareUrl = `${location.origin}${location.pathname}#chat=${conv.conversation_id}`;
        await navigator.clipboard.writeText(shareUrl);
        showToast("Lien de partage copié dans le presse-papier !");
      } catch {
        showToast("Impossible de copier le lien.");
      }
      break;

    case "rename":
      const currentTitle = conv.title || "Nouvelle discussion";
      const newTitle = prompt("Nouveau nom de la discussion :", currentTitle);
      if (newTitle && newTitle.trim() && newTitle.trim() !== currentTitle) {
        try {
          await postJson("/conversations.php?action=rename", {
            conversation_id: conv.conversation_id,
            title: newTitle.trim(),
          });
          showToast("Discussion renommée.");
          refreshList();
        } catch (err) {
          showToast("Erreur lors du renommage : " + err.message);
        }
      }
      break;

    case "pin":
      const pinnedSet = getPinnedSet();
      if (pinnedSet.has(conv.conversation_id)) {
        pinnedSet.delete(conv.conversation_id);
        showToast("Discussion désépinglée.");
      } else {
        pinnedSet.add(conv.conversation_id);
        showToast("Discussion épinglée en haut.");
      }
      savePinnedSet(pinnedSet);
      refreshList();
      break;

    case "lock":
      const lockedSet = getLockedSet();
      if (lockedSet.has(conv.conversation_id)) {
        lockedSet.delete(conv.conversation_id);
        showToast("Discussion déverrouillée.");
      } else {
        lockedSet.add(conv.conversation_id);
        showToast("Discussion verrouillée.");
      }
      saveLockedSet(lockedSet);
      refreshList();
      break;

    case "archive":
      const archivedSet = getArchivedSet();
      archivedSet.add(conv.conversation_id);
      saveArchivedSet(archivedSet);
      showToast("Discussion archivée.");
      if (conv.conversation_id === conversationId) newChat();
      refreshList();
      break;

    case "delete":
      if (confirm(`Supprimer définitivement la discussion "${conv.title || "Sans titre"}" ?`)) {
        try {
          await postJson("/conversations.php?action=delete", {
            conversation_id: conv.conversation_id,
          });
          const p = getPinnedSet(); p.delete(conv.conversation_id); savePinnedSet(p);
          const l = getLockedSet(); l.delete(conv.conversation_id); saveLockedSet(l);
          const a = getArchivedSet(); a.delete(conv.conversation_id); saveArchivedSet(a);
          showToast("Discussion supprimée.");
          if (conv.conversation_id === conversationId) {
            newChat();
          } else {
            refreshList();
          }
        } catch (err) {
          showToast("Erreur lors de la suppression : " + err.message);
        }
      }
      break;
  }
});

// ===== Interactions du sélecteur visuel de niveau d'effort IA =====
const effortTrigger = document.getElementById("effort-trigger");
const effortPopover = document.getElementById("effort-popover");
const effortTrack = document.getElementById("effort-track");

function openEffortPopover() {
  if (!effortPopover || !effortTrigger) return;
  closeAttachMenu();
  closeProfileMenu();
  closeContextMenu();
  effortPopover.hidden = false;
  effortTrigger.setAttribute("aria-expanded", "true");
}

function closeEffortPopover() {
  if (!effortPopover || !effortTrigger) return;
  effortPopover.hidden = true;
  effortTrigger.setAttribute("aria-expanded", "false");
}

effortTrigger?.addEventListener("click", (e) => {
  e.stopPropagation();
  effortPopover?.hidden ? openEffortPopover() : closeEffortPopover();
});

function pickEffortFromClientX(clientX) {
  if (!effortTrack) return;
  const rect = effortTrack.getBoundingClientRect();
  const ratio = Math.min(1, Math.max(0, (clientX - rect.left - 18) / Math.max(1, rect.width - 36)));
  const idx = Math.round(ratio * 3);
  setEffortMode(EFFORT_LEVELS[idx].key);
}

let effortDragging = false;
effortTrack?.addEventListener("pointerdown", (e) => {
  effortDragging = true;
  if (typeof effortTrack.setPointerCapture === "function") {
    try { effortTrack.setPointerCapture(e.pointerId); } catch {}
  }
  pickEffortFromClientX(e.clientX);
});
effortTrack?.addEventListener("pointermove", (e) => {
  if (!effortDragging) return;
  pickEffortFromClientX(e.clientX);
});
effortTrack?.addEventListener("pointerup", () => { effortDragging = false; });
effortTrack?.addEventListener("pointercancel", () => { effortDragging = false; });

effortTrack?.addEventListener("keydown", (e) => {
  const cur = Number(effortTrack.getAttribute("aria-valuenow") || "0");
  if (e.key === "ArrowRight" || e.key === "ArrowUp") {
    e.preventDefault();
    setEffortMode(EFFORT_LEVELS[Math.min(3, cur + 1)].key);
  } else if (e.key === "ArrowLeft" || e.key === "ArrowDown") {
    e.preventDefault();
    setEffortMode(EFFORT_LEVELS[Math.max(0, cur - 1)].key);
  }
});

document.querySelectorAll("#effort-popover .effort-step-btn").forEach((btn) => {
  btn.addEventListener("click", () => {
    setEffortMode(btn.dataset.effortKey);
  });
});

// Synchronise l'état visuel initial avec les préférences chargées
setEffortMode(userPrefs.default_ai_mode || "auto");

// Fermeture des popups
document.addEventListener("click", (e) => {
  if (!profileMenu.hidden && !profileMenu.contains(e.target) && !profileBtn.contains(e.target)) {
    closeProfileMenu();
  }
  if (!chatContextMenu.hidden && !chatContextMenu.contains(e.target)) {
    closeContextMenu();
  }
  if (!attachMenu.hidden && !attachMenu.contains(e.target) && !attachBtn.contains(e.target)) {
    closeAttachMenu();
  }
  if (effortPopover && !effortPopover.hidden && !effortPopover.contains(e.target) && !effortTrigger?.contains(e.target)) {
    closeEffortPopover();
  }
});

document.addEventListener("keydown", (e) => {
  if (e.key === "Escape") {
    closeProfileMenu();
    closeContextMenu();
    closeAttachMenu();
    closeEffortPopover();
    if (docsModal && !docsModal.hidden) closeDocsModal();
    if (libraryPickerModal && !libraryPickerModal.hidden) closeLibraryPickerModal();
    if (pluginsModal && !pluginsModal.hidden) pluginsModal.hidden = true;
    if (!isDesktop()) closeSidebar();
  }
});

// Affichage des messages 
function scrollToBottom() {
  scroller.scrollTop = scroller.scrollHeight;
}

function generateUUID() {
  if (typeof crypto !== "undefined" && typeof crypto.randomUUID === "function") {
    return crypto.randomUUID();
  }
  return "xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx".replace(/[xy]/g, (c) => {
    const r = (Math.random() * 16) | 0;
    const v = c === "x" ? r : (r & 0x3) | 0x8;
    return v.toString(16);
  });
}

function handleEditGeneratedImage(imgObj) {
  if (busy) return;
  setImageMode(true);
  if (imgObj && imgObj.data && imgObj.mime) {
    const ext = imgObj.mime === "image/jpeg" ? "jpg" : (imgObj.mime === "image/svg+xml" ? "svg" : "png");
    const dataUri = `data:${imgObj.mime};base64,${imgObj.data}`;
    if (imgObj.mime !== "image/svg+xml") {
      attachedFiles = [{
        name: imgObj.name || `image.${ext}`,
        size: imgObj.data.length,
        type: imgObj.mime,
        data: dataUri,
        previewUrl: dataUri,
      }];
      renderAttachments();
    }
  }
  text.value = imgObj?.prompt ? `Modifie cette image (${imgObj.prompt}) : ` : "Modifie cette image : ";
  adjustComposerHeight();
  updateRightButton();
  text.focus();
}

// Mise en forme Markdown + KaTeX + coloration syntaxique + Mermaid + widgets interactifs
function renderFormattedText(container, content, fullMarkdown = true) {
  if (window.SekouMarkdown) {
    window.SekouMarkdown.renderFormattedText(container, content, fullMarkdown, {
      onEditImage: handleEditGeneratedImage,
    });
    return;
  }
  container.textContent = String(content || "");
}

// icônes SVG pour les actions sous les bulles (Copier, Partager, Modifier)
const ICON_COPY = '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>';
const ICON_CHECK = '<svg viewBox="0 0 24 24" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>';
const ICON_SHARE = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 12v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8"/><polyline points="16 6 12 2 8 6"/><line x1="12" y1="2" x2="12" y2="15"/></svg>';
const ICON_EDIT = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M17 3a2.828 2.828 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5L17 3z"/></svg>';

function setBusy(state) {
  busy = Boolean(state);
  if (sendBtn) sendBtn.disabled = busy;
  if (attachBtn) attachBtn.disabled = busy;
  if (mic && SR) mic.disabled = busy;
  if (busy) closeAttachMenu();
  updateRightButton();
}

function abortActiveGeneration(showStoppedNote = false) {
  if (!activeGeneration) return;
  const gen = activeGeneration;
  activeGeneration = null;
  gen.aborted = true;
  try { gen.controller.abort(); } catch {}
  try { gen.thinking?.stop(); } catch {}
  if ("speechSynthesis" in window) speechSynthesis.cancel();
  if (gen.wait && gen.wait.isConnected) {
    if (showStoppedNote) {
      gen.wait.className = "msg bot";
      gen.wait.textContent = "Génération arrêtée.";
    } else {
      gen.wait.remove();
    }
  }
  setBusy(false);
}

stopBtn?.addEventListener("click", () => {
  abortActiveGeneration(true);
});

function getEditableMessageText(raw) {
  return String(raw || "").replace(/^📎 \[[^\]]+\]\n?/, "").trim();
}

function attachMessageActions(msgEl, role, rawText) {
  const existing = msgEl.querySelector(":scope > .msg-actions");
  if (existing) existing.remove();
  const cleanText = String(rawText || "").trim();
  if (!cleanText) return;

  msgEl.dataset.rawText = cleanText;
  const bar = document.createElement("div");
  bar.className = "msg-actions";

  // 1. Copier
  const copyBtn = document.createElement("button");
  copyBtn.type = "button";
  copyBtn.className = "msg-act-btn";
  copyBtn.title = "Copier";
  copyBtn.setAttribute("aria-label", "Copier le message");
  copyBtn.innerHTML = ICON_COPY;
  copyBtn.addEventListener("click", async () => {
    try {
      await navigator.clipboard.writeText(msgEl.dataset.rawText || cleanText);
      copyBtn.innerHTML = ICON_CHECK;
      copyBtn.classList.add("copied");
      showToast("Message copié dans le presse-papier !");
      setTimeout(() => {
        copyBtn.innerHTML = ICON_COPY;
        copyBtn.classList.remove("copied");
      }, 1500);
    } catch {
      showToast("Impossible de copier le texte.");
    }
  });
  bar.appendChild(copyBtn);

  // 2. Partager
  const shareBtn = document.createElement("button");
  shareBtn.type = "button";
  shareBtn.className = "msg-act-btn";
  shareBtn.title = "Partager";
  shareBtn.setAttribute("aria-label", "Partager le message");
  shareBtn.innerHTML = ICON_SHARE;
  shareBtn.addEventListener("click", async () => {
    const shareText = msgEl.dataset.rawText || cleanText;
    const shareUrl = `${location.origin}${location.pathname}#chat=${conversationId}`;
    if (navigator.share) {
      try {
        await navigator.share({ title: "Sekou · ESP Dakar", text: shareText, url: shareUrl });
        return;
      } catch (err) {
        if (err && err.name === "AbortError") return;
      }
    }
    try {
      await navigator.clipboard.writeText(`${shareText}\n\n— Sekou (${shareUrl})`);
      showToast("Message et lien de discussion copiés pour partage !");
    } catch {
      showToast("Impossible de partager ce message.");
    }
  });
  bar.appendChild(shareBtn);

  // 3. Modifier (pour les messages utilisateur)
  if (role === "me") {
    const editBtn = document.createElement("button");
    editBtn.type = "button";
    editBtn.className = "msg-act-btn";
    editBtn.title = "Modifier";
    editBtn.setAttribute("aria-label", "Modifier le message");
    editBtn.innerHTML = ICON_EDIT;
    editBtn.addEventListener("click", () => startEditMessage(msgEl));
    bar.appendChild(editBtn);
  }

  msgEl.appendChild(bar);
}

function startEditMessage(msgEl) {
  const bubble = msgEl.querySelector(":scope > .msg-bubble");
  const actionsBar = msgEl.querySelector(":scope > .msg-actions");
  if (!bubble || msgEl.querySelector(":scope > .msg-edit-box")) return;

  const originalPrompt = getEditableMessageText(msgEl.dataset.rawText || "");
  bubble.hidden = true;
  if (actionsBar) actionsBar.hidden = true;

  const editBox = document.createElement("div");
  editBox.className = "msg-edit-box";

  const textarea = document.createElement("textarea");
  textarea.className = "msg-edit-textarea";
  textarea.value = originalPrompt;

  const btnRow = document.createElement("div");
  btnRow.className = "msg-edit-actions";

  const cancelBtn = document.createElement("button");
  cancelBtn.type = "button";
  cancelBtn.className = "btn-mini";
  cancelBtn.textContent = "Annuler";

  const saveBtn = document.createElement("button");
  saveBtn.type = "button";
  saveBtn.className = "btn-primary-mini";
  saveBtn.textContent = "Envoyer";

  const cancelEdit = () => {
    editBox.remove();
    bubble.hidden = false;
    if (actionsBar) actionsBar.hidden = false;
  };

  const commitEdit = async () => {
    const newText = textarea.value.trim();
    const savedFiles = Array.isArray(msgEl._attachedFiles) ? msgEl._attachedFiles : [];
    if (!newText && savedFiles.length === 0) {
      showToast("Le message ne peut pas être vide.");
      return;
    }
    if (newText === originalPrompt) {
      cancelEdit();
      return;
    }

    // Si une génération est en cours, on l'interrompt proprement avant de relancer le prompt modifié
    if (busy || activeGeneration) {
      abortActiveGeneration(false);
    }

    saveBtn.disabled = true;
    cancelBtn.disabled = true;
    const msgId = Number(msgEl.dataset.messageId || 0);
    if (msgId > 0) {
      try {
        const r = await postJson("/conversations.php?action=truncate_from", {
          conversation_id: conversationId,
          from_message_id: msgId,
        });
        if (!r.ok) throw new Error((await r.json()).error || "Erreur serveur.");
      } catch (err) {
        showToast("Impossible de modifier ce message : " + err.message);
        saveBtn.disabled = false;
        cancelBtn.disabled = false;
        return;
      }
    }

    while (msgEl.nextElementSibling) {
      msgEl.nextElementSibling.remove();
    }
    msgEl.remove();
    if (savedFiles.length > 0) {
      attachedFiles = savedFiles;
    }
    send(newText);
  };

  cancelBtn.addEventListener("click", cancelEdit);
  saveBtn.addEventListener("click", commitEdit);
  textarea.addEventListener("keydown", (e) => {
    if (e.key === "Enter" && !e.shiftKey && !e.isComposing) {
      e.preventDefault();
      commitEdit();
    } else if (e.key === "Escape") {
      e.preventDefault();
      cancelEdit();
    }
  });

  btnRow.appendChild(cancelBtn);
  btnRow.appendChild(saveBtn);
  editBox.appendChild(textarea);
  editBox.appendChild(btnRow);
  msgEl.insertBefore(editBox, actionsBar || null);
  textarea.focus();
  textarea.setSelectionRange(textarea.value.length, textarea.value.length);
}

function add(role, content, extra = "", files = [], messageId = null) {
  if (welcomeEl.isConnected) welcomeEl.remove();
  const d = document.createElement("div");
  d.className = "msg " + role + (extra ? " " + extra : "");
  if (messageId) d.dataset.messageId = String(messageId);

  const targetContainer = role === "me" ? document.createElement("div") : d;
  if (role === "me") {
    targetContainer.className = "msg-bubble";
    d.appendChild(targetContainer);
  }

  // Prévisualisation des fichiers joints dans la bulle utilisateur
  if (files && files.length > 0) {
    const filesContainer = document.createElement("div");
    filesContainer.className = "msg-files";
    files.forEach(f => {
      if (f.type && f.type.startsWith("image/") && f.previewUrl) {
        const img = document.createElement("img");
        img.src = f.previewUrl;
        img.className = "msg-img-preview";
        img.alt = f.name;
        filesContainer.appendChild(img);
      } else {
        const badge = document.createElement("span");
        badge.className = "msg-file-badge";
        badge.textContent = "📎 " + f.name;
        filesContainer.appendChild(badge);
      }
    });
    targetContainer.appendChild(filesContainer);
  }

  if (content) {
    const textSpan = document.createElement("div");
    textSpan.className = "msg-text";
    renderFormattedText(textSpan, content, role === "bot");
    targetContainer.appendChild(textSpan);
  }

  if (!extra.includes("wait") && content) {
    attachMessageActions(d, role, content);
  }

  chat.appendChild(d);
  scrollToBottom();
  return d;
}

function showWelcome() {
  chat.innerHTML = "";
  chat.appendChild(welcomeEl);
}

// Nettoyage du texte avant lecture vocale (supprime blocs visuels, diagrammes, LaTeX, markdown, liens, emojis)
function cleanTextForSpeech(t) {
  return String(t || "")
    .replace(/\[\[SEKOU_CHART\]\][\s\S]*?\[\[\/SEKOU_CHART\]\]/g, " ")
    .replace(/\[\[SEKOU_GRAPH\]\][\s\S]*?\[\[\/SEKOU_GRAPH\]\]/g, " ")
    .replace(/\[\[SEKOU_QUIZ\]\][\s\S]*?\[\[\/SEKOU_QUIZ\]\]/g, " ")
    .replace(/\[\[SEKOU_CIRCUIT\]\][\s\S]*?\[\[\/SEKOU_CIRCUIT\]\]/g, " ")
    .replace(/\[\[SEKOU_NETWORK\]\][\s\S]*?\[\[\/SEKOU_NETWORK\]\]/g, " ")
    .replace(/\[\[SEKOU_THEORY_GRAPH\]\][\s\S]*?\[\[\/SEKOU_THEORY_GRAPH\]\]/g, " ")
    .replace(/\[\[SEKOU_MCT\]\][\s\S]*?\[\[\/SEKOU_MCT\]\]/g, " ")
    .replace(/\[\[SEKOU_DIAGRAM\]\][\s\S]*?\[\[\/SEKOU_DIAGRAM\]\]/g, " ")
    .replace(/```mermaid[\s\S]*?```/gi, " ")
    .replace(/\[\[SEKOU_RENDERED_IMAGE:[^\]]+\]\]/g, " ")
    .replace(/\[([^\]]+)\]\([^)]+\)/g, "$1")
    .replace(/https?:\/\/\S+/gi, "")
    .replace(/\$\$[\s\S]*?\$\$/g, " ")
    .replace(/\\\[[\s\S]*?\\\]/g, " ")
    .replace(/\\\(|\\\)|\$+/g, " ")
    .replace(/[*#`_~>|•◦▪—–"«»()\[\]{}\/\\]/g, " ")
    .replace(/,(?!\d)|(?<!\d),/g, " ")
    .replace(/[\u{1F300}-\u{1FAFF}\u{2600}-\u{27BF}]/gu, "")
    .replace(/\s+/g, " ")
    .trim();
}

// Synthèse vocale (active uniquement en mode mains libres)
function speak(t, done) {
  if (!handsFree || (speakBox && !speakBox.checked) || !("speechSynthesis" in window)) {
    if (done) done();
    return;
  }
  speechSynthesis.cancel();
  const cleanText = cleanTextForSpeech(t);
  if (!cleanText) {
    if (done) done();
    return;
  }
  const u = new SpeechSynthesisUtterance(cleanText);
  currentUtterance = u;
  u.lang = "fr-FR";
  u.rate = Math.min(1.5, Math.max(0.75, Number(userPrefs?.voice_rate || 1)));
  if (userPrefs?.voice_name) {
    const matchedVoice = (speechSynthesis.getVoices() || []).find((v) => v.name === userPrefs.voice_name);
    if (matchedVoice) u.voice = matchedVoice;
  }
  u.onend = u.onerror = () => {
    currentUtterance = null;
    if (done) done();
  };
  speechSynthesis.speak(u);
}

// Conversation courante
function setConversation(id) {
  conversationId = id;
  if (user) localStorage.setItem("conversationId:" + user.id, id);
}

async function loadHistory() {
  try {
    const r = await api(`/history.php?conversation_id=${conversationId}`);
    if (r.status === 404) {
      setConversation(generateUUID());
      return;
    }
    const data = await r.json();
    (data.messages || []).forEach((m) => add(m.role === "user" ? "me" : "bot", m.content, "", [], m.id || null));
  } catch {
    // chat vide si backend indisponible
  }
}

async function refreshList() {
  try {
    const r = await api("/conversations.php");
    const data = await r.json();
    let list = data.conversations || [];
    chatList.textContent = "";

    const pinnedSet = getPinnedSet();
    const archivedSet = getArchivedSet();

    list = list.filter(c => !archivedSet.has(c.conversation_id));

    const pinnedSection = document.getElementById("pinned-section");
    const pinnedListEl = document.getElementById("pinned-list");
    if (pinnedListEl) pinnedListEl.textContent = "";

    const pinnedConvs = list.filter((c) => pinnedSet.has(c.conversation_id));
    const regularConvs = list.filter((c) => !pinnedSet.has(c.conversation_id));

    if (pinnedSection) pinnedSection.hidden = pinnedConvs.length === 0;

    const buildChatRow = (c, isPinned) => {
      const isCurrent = c.conversation_id === conversationId;
      const wrapper = document.createElement("div");
      wrapper.className = "chat-item-wrapper" + (isCurrent ? " current" : "");
      wrapper.dataset.id = c.conversation_id;

      const b = document.createElement("button");
      b.type = "button";
      b.className = "chat-item-btn";
      b.textContent = c.title || "Sans titre";
      b.title = c.title || "";
      b.addEventListener("click", () => openConversation(c.conversation_id));

      const actions = document.createElement("div");
      actions.className = "chat-item-actions";

      if (isPinned) {
        const pinDot = document.createElement("span");
        pinDot.className = "pinned-dot";
        pinDot.title = "Chat épinglé";
        actions.appendChild(pinDot);
      }

      const moreBtn = document.createElement("button");
      moreBtn.type = "button";
      moreBtn.className = "chat-action-btn chat-more-btn";
      moreBtn.title = "Options";
      moreBtn.setAttribute("aria-label", "Options pour " + (c.title || "discussion"));
      moreBtn.innerHTML = '<svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="1.5"/><circle cx="6" cy="12" r="1.5"/><circle cx="18" cy="12" r="1.5"/></svg>';
      moreBtn.addEventListener("click", (e) => {
        e.stopPropagation();
        openContextMenu(e, c, wrapper);
      });
      actions.appendChild(moreBtn);

      wrapper.appendChild(b);
      wrapper.appendChild(actions);
      return wrapper;
    };

    if (!list.length) {
      const p = document.createElement("p");
      p.className = "chat-list-empty";
      p.textContent = "Aucune discussion pour l'instant.";
      chatList.appendChild(p);
      return;
    }

    pinnedConvs.forEach((c) => pinnedListEl?.appendChild(buildChatRow(c, true)));
    regularConvs.forEach((c) => chatList.appendChild(buildChatRow(c, false)));
  } catch {
    chatList.textContent = "Liste indisponible (backend éteint ?).";
  }
}

async function openConversation(id) {
  if (busy || activeGeneration) abortActiveGeneration(false);
  const lockedSet = getLockedSet();
  if (lockedSet.has(id)) {
    showToast("Cette discussion est verrouillée.");
  }
  if ("speechSynthesis" in window) speechSynthesis.cancel();
  setConversation(id);
  showWelcome();
  if (!isDesktop()) closeSidebar();
  await loadHistory();
  refreshList();
}

function newChat() {
  if (!user) return;
  if (busy || activeGeneration) abortActiveGeneration(false);
  if ("speechSynthesis" in window) speechSynthesis.cancel();
  setConversation(generateUUID());
  setBusy(false);
  showWelcome();
  if (!isDesktop()) closeSidebar();
  refreshList();
  text.focus();
}
document.getElementById("new-chat").addEventListener("click", newChat);
document.getElementById("new-chat-top").addEventListener("click", newChat);

// Démarrage
async function init() {
  if (location.protocol === "file:") {
    add("bot", "Page ouverte directement depuis l'explorateur (file://). Utilise Live Server (http://localhost:5500) pour contacter le backend.");
    return;
  }
  try {
    const r = await api("/auth.php?action=me");
    user = (await r.json()).user;
  } catch {
    add("bot", "Impossible de joindre le serveur. Le backend est-il lancé ?");
    return;
  }
  const shown = user.name.charAt(0).toUpperCase() + user.name.slice(1);
  welcomeName.textContent = shown;
  userNameEl.textContent = shown;
  avatar.textContent = shown.charAt(0);
  popoverName.textContent = shown;
  popoverAvatar.textContent = shown.charAt(0);
  if (user.preferences) {
    applyUserPreferences(user.preferences, true);
  }
  const moreMonBtn = document.getElementById("more-monitoring");
  if (moreMonBtn) moreMonBtn.hidden = !Boolean(user.can_view_monitoring);
  const roleLabel = roleDisplayLabel(user);
  const deptLabel = `${user.department || "Génie Informatique"} · ${user.level || "2A"}`;
  if (userRoleEl) userRoleEl.textContent = `${roleLabel} · ${deptLabel}`;
  if (popoverBadge) popoverBadge.textContent = `${roleLabel} · ${deptLabel}`;

  const hashMatch = location.hash.match(/^#chat=([a-zA-Z0-9-]{8,36})$/);
  const initialId = hashMatch ? hashMatch[1] : (localStorage.getItem("conversationId:" + user.id) || generateUUID());
  setConversation(initialId);
  await loadHistory();
  refreshList();
}
init();

function isImageCreationPrompt(message, forceImageMode) {
  if (forceImageMode) return true;
  const m = String(message || "").trim();
  if (!m || /\bpdf\b/i.test(m)) return false;
  return /\b(g[eé]n[eè]re|cr[eé]e|cr[eé]er|dessine|fais(?:-moi)?|modifie)\b[\s\S]{0,40}\b(image|photo|illustration|dessin|logo|affiche|paysage|portrait)\b/i.test(m)
    || /^(une\s+)?(image|photo|illustration)\b/i.test(m);
}

// Animation d'attente dynamique (grille pointillée % pour images, ou style Claude/Gemini pour texte/graphes)
function startThinkingAnimation(files = [], message = "", forceImageMode = false) {
  if (isImageCreationPrompt(message, forceImageMode)) {
    const bubble = add("bot", "", "wait");
    const wrap = document.createElement("div");
    wrap.className = "img-creating-wrap";
    const lbl = document.createElement("div");
    lbl.className = "img-creating-label";
    lbl.textContent = "Création de l’image";
    const box = document.createElement("div");
    box.className = "img-creating-box";
    const pct = document.createElement("div");
    pct.className = "img-creating-pct";
    pct.textContent = "4 %";
    box.appendChild(pct);
    wrap.append(lbl, box);
    bubble.appendChild(wrap);
    scrollToBottom();

    let val = 4;
    const timer = setInterval(() => {
      if (!bubble.isConnected) {
        clearInterval(timer);
        return;
      }
      if (val < 94) {
        val = Math.min(94, val + (val < 40 ? 7 : val < 75 ? 4 : 2));
        pct.textContent = `${val} %`;
      }
    }, 320);

    return {
      bubble,
      stop() {
        clearInterval(timer);
      },
    };
  }

  const hasFiles = files.length > 0;
  const allImages = hasFiles && files.every((f) => f.type && f.type.startsWith("image/"));

  let steps;
  if (allImages) {
    steps = [
      "J'observe l'image…",
      "J'analyse les détails visuels…",
      "Je cogite…",
      "Je rédige l'explication…",
      "Je peaufine la réponse…",
    ];
  } else if (hasFiles) {
    steps = [
      "Je scanne le document…",
      "J'extrais les informations clés…",
      "Je cogite…",
      "Je structure l'explication…",
      "Je rédige la réponse…",
    ];
  } else {
    steps = [
      "Je réfléchis…",
      "Je cogite…",
      "J'organise les idées…",
      "Je rédige une réponse optimale…",
    ];
  }

  const bubble = add("bot", "", "wait");
  const wrap = document.createElement("span");
  wrap.className = "thinking-wrap";
  wrap.innerHTML =
    '<svg class="thinking-spark" viewBox="0 0 24 24" aria-hidden="true">' +
    '<path fill="currentColor" stroke="none" d="M12 2l2.2 7.8L22 12l-7.8 2.2L12 22l-2.2-7.8L2 12l7.8-2.2z"/>' +
    '</svg>';

  const label = document.createElement("span");
  label.className = "thinking-label";
  label.textContent = steps[0];

  const dots = document.createElement("span");
  dots.className = "thinking-dots";
  dots.setAttribute("aria-hidden", "true");
  dots.innerHTML = "<span></span><span></span><span></span>";

  wrap.appendChild(label);
  wrap.appendChild(dots);
  bubble.appendChild(wrap);
  scrollToBottom();

  let stepIdx = 0;
  const timer = setInterval(() => {
    if (!bubble.isConnected) {
      clearInterval(timer);
      return;
    }
    stepIdx = stepIdx < steps.length - 1 ? stepIdx + 1 : Math.max(0, steps.length - 2);
    label.style.animation = "none";
    void label.offsetWidth;
    label.style.animation = "";
    label.textContent = steps[stepIdx];
  }, 2100);

  return {
    bubble,
    stop() {
      clearInterval(timer);
    },
  };
}

// Envoi d'un message avec pièces jointes (verrouillé tant qu'une réponse est en cours)
async function send(message = "") {
  if (busy) return;
  const currentFiles = [...attachedFiles];
  const wasImageMode = imageMode;
  if (!message.trim() && currentFiles.length === 0) return;
  if (!conversationId) return;
  if ("speechSynthesis" in window) speechSynthesis.cancel();
  if (listening && rec) {
    try { rec.stop(); } catch {}
  }

  // Réinitialiser la zone des fichiers attachés
  attachedFiles = [];
  setImageMode(false);
  renderAttachments();
  text.value = "";
  adjustComposerHeight();

  const id = conversationId;
  const userVisibleText = message.trim() ? message : (currentFiles.length ? "Analyse du document" : "");
  const meBubble = add("me", message, "", currentFiles);
  meBubble._attachedFiles = currentFiles;
  if (userVisibleText) {
    attachMessageActions(meBubble, "me", userVisibleText);
  }

  const thinking = startThinkingAnimation(currentFiles, message, wasImageMode);
  const wait = thinking.bubble;
  const controller = new AbortController();
  const reqState = { controller, aborted: false, thinking, wait, meBubble };
  activeGeneration = reqState;
  setBusy(true);

  const aiModeEl = document.getElementById("ai-mode-select");
  const selectedAiMode = aiModeEl ? aiModeEl.value : "auto";

  try {
    const r = await postJson("/chat.php", {
      conversation_id: id,
      message,
      mode: wasImageMode ? "image" : "chat",
      ai_mode: selectedAiMode,
      files: currentFiles.map(f => ({ name: f.name, type: f.type, data: f.data }))
    }, { signal: controller.signal });
    const data = await r.json();
    if (!r.ok) {
      const err = new Error(data.error || "Erreur serveur.");
      err.alternatives = data.alternatives || [];
      throw err;
    }
    thinking.stop();
    if (reqState.aborted || id !== conversationId) return;

    activeGeneration = null;
    setBusy(false);
    if (data.user_message_id) meBubble.dataset.messageId = String(data.user_message_id);
    if (!meBubble.querySelector(":scope > .msg-actions") && userVisibleText) {
      attachMessageActions(meBubble, "me", userVisibleText);
    }

    wait.className = "msg bot";
    if (data.assistant_message_id) wait.dataset.messageId = String(data.assistant_message_id);
    wait.textContent = "";
    const replySpan = document.createElement("div");
    replySpan.className = "msg-text";
    renderFormattedText(replySpan, data.reply, true);
    wait.appendChild(replySpan);

    if (Array.isArray(data.generated_images) && data.generated_images.length > 0 && window.SekouVisuals) {
      data.generated_images.forEach((imgObj) => {
        wait.appendChild(window.SekouVisuals.createImageCard(imgObj, handleEditGeneratedImage));
      });
    }

    if (Array.isArray(data.generated_files) && data.generated_files.length > 0) {
      renderGeneratedFiles(wait, data.generated_files);
    }

    const hasPlugins = Array.isArray(data.plugins_used) && data.plugins_used.length > 0;
    const hasSources = Array.isArray(data.sources) && data.sources.length > 0;
    if (userPrefs.show_meta_badges !== false && (hasSources || hasPlugins || data.meta?.cached || data.meta?.routing_notice)) {
      const srcBox = document.createElement("div");
      srcBox.className = "msg-sources";
      if (hasPlugins) {
        data.plugins_used.forEach((pl) => {
          const pill = document.createElement("span");
          pill.className = "msg-source-pill plugin-badge-pill";
          pill.textContent = `🔌 ${pl.name}${pl.summary ? " · " + pl.summary : ""}`;
          srcBox.appendChild(pill);
        });
      }
      if (hasSources) {
        const lbl = document.createElement("span");
        lbl.textContent = "Sources ESP :";
        srcBox.appendChild(lbl);
        data.sources.forEach((title) => {
          const pill = document.createElement("span");
          pill.className = "msg-source-pill";
          pill.textContent = title;
          srcBox.appendChild(pill);
        });
      }
      if (data.meta?.cached) {
        const cachePill = document.createElement("span");
        cachePill.className = "msg-source-pill";
        cachePill.textContent = "⚡ Réponse rapide (cache)";
        srcBox.appendChild(cachePill);
      }
      if (data.meta?.routing_notice) {
        const noticePill = document.createElement("span");
        noticePill.className = "msg-source-pill";
        noticePill.textContent = data.meta.routing_notice;
        srcBox.appendChild(noticePill);
      }
      wait.appendChild(srcBox);
    }

    attachMessageActions(wait, "bot", data.reply);
    scrollToBottom();
    refreshList();
    speak(data.reply, () => { if (handsFree) startListening(); });
  } catch (e) {
    thinking.stop();
    if (reqState.aborted || e?.name === "AbortError" || id !== conversationId) return;
    activeGeneration = null;
    setBusy(false);
    wait.className = "msg bot";
    wait.textContent = "Erreur : " + e.message + " ";
    const retry = document.createElement("button");
    retry.type = "button";
    retry.className = "retry-btn";
    retry.textContent = "Réessayer";
    retry.addEventListener("click", () => {
      if (busy) return;
      meBubble.remove();
      wait.remove();
      attachedFiles = currentFiles;
      renderAttachments();
      send(message);
    });
    wait.appendChild(retry);
    if (Array.isArray(e?.alternatives) && e.alternatives.length > 0) {
      const altModes = [...e.alternatives, { mode: "auto", label: "Auto" }];
      altModes.forEach((alt) => {
        const altBtn = document.createElement("button");
        altBtn.type = "button";
        altBtn.className = "retry-btn";
        altBtn.style.marginLeft = "6px";
        altBtn.textContent = `Passer en ${alt.label}`;
        altBtn.addEventListener("click", () => {
          if (busy) return;
          if (aiModeEl) aiModeEl.value = alt.mode;
          meBubble.remove();
          wait.remove();
          attachedFiles = currentFiles;
          renderAttachments();
          send(message);
        });
        wait.appendChild(altBtn);
      });
    }
    if (handsFree) startListening();
  }
}

function renderGeneratedFiles(container, genFiles) {
  const wrap = document.createElement("div");
  wrap.className = "generated-files";

  genFiles.forEach((gf) => {
    const byteChars = atob(gf.data || "");
    const byteNums = new Uint8Array(byteChars.length);
    for (let i = 0; i < byteChars.length; i++) {
      byteNums[i] = byteChars.charCodeAt(i);
    }
    const blob = new Blob([byteNums], { type: gf.mime || "application/octet-stream" });
    const url = URL.createObjectURL(blob);

    const ext = (gf.name.split(".").pop() || "FILE").toUpperCase();
    const sizeKb = Math.max(1, Math.round((gf.size || byteNums.length) / 1024));

    const card = document.createElement("div");
    card.className = "generated-file-card";

    const info = document.createElement("div");
    info.className = "generated-file-info";

    const badge = document.createElement("div");
    badge.className = "generated-file-icon";
    badge.textContent = ext.slice(0, 4);

    const meta = document.createElement("div");
    meta.className = "generated-file-meta";
    const nameEl = document.createElement("div");
    nameEl.className = "generated-file-name";
    nameEl.textContent = gf.name;
    const sizeEl = document.createElement("div");
    sizeEl.className = "generated-file-size";
    sizeEl.textContent = `${ext} · ${sizeKb} Ko`;
    meta.appendChild(nameEl);
    meta.appendChild(sizeEl);

    info.appendChild(badge);
    info.appendChild(meta);

    const dl = document.createElement("a");
    dl.className = "generated-file-dl";
    dl.href = url;
    dl.download = gf.name;
    dl.textContent = "Télécharger";

    card.appendChild(info);
    card.appendChild(dl);
    wrap.appendChild(card);
  });

  container.appendChild(wrap);
}

function adjustComposerHeight() {
  if (!text || !composerBar) return;
  const val = text.value || "";
  if (val === "") {
    composerBar.classList.remove("multiline");
    text.style.height = "auto";
    return;
  }
  text.style.height = "auto";
  const hasNewline = val.includes("\n");
  const isAlreadyMulti = composerBar.classList.contains("multiline");
  if (hasNewline || text.scrollHeight > 46 || (isAlreadyMulti && val.length > 35)) {
    composerBar.classList.add("multiline");
    text.style.height = "auto";
  } else {
    composerBar.classList.remove("multiline");
  }
  text.style.height = Math.min(180, text.scrollHeight) + "px";
}

function updateRightButton() {
  const hasText = text.value.trim() !== "";
  const hasFiles = attachedFiles.length > 0;
  const canSend = hasText || hasFiles;
  if (stopBtn) stopBtn.hidden = !busy;
  sendBtn.hidden = busy || !canSend;
  handsFreeBtn.hidden = busy || canSend;
  sendBtn.disabled = busy || !canSend;
}
text.addEventListener("input", () => {
  adjustComposerHeight();
  updateRightButton();
});
adjustComposerHeight();
updateRightButton();

form.addEventListener("submit", (e) => {
  e.preventDefault();
  if (busy) return;
  const m = text.value;
  if (!m.trim() && attachedFiles.length === 0) return;
  text.value = "";
  adjustComposerHeight();
  updateRightButton();
  send(m);
});

text.addEventListener("keydown", (e) => {
  if (e.key !== "Enter" || e.isComposing) return;
  const ctrlMode = userPrefs?.send_shortcut === "ctrl_enter";
  const shouldSend = ctrlMode ? (e.ctrlKey || e.metaKey) : (!e.shiftKey && !e.ctrlKey && !e.metaKey);
  if (shouldSend) {
    e.preventDefault();
    if (!busy) form.requestSubmit();
  }
});

// Reconnaissance vocale  
const SR = window.SpeechRecognition || window.webkitSpeechRecognition;
let rec = null;
let listening = false;

function startListening() {
  if (!rec || listening || busy) return;
  try { rec.start(); } catch {}
}

function setHandsFree(on, message) {
  handsFree = on;
  handsFreeBtn.setAttribute("aria-pressed", String(on));
  if (!on && "speechSynthesis" in window) {
    speechSynthesis.cancel();
  }
  if (message) add("bot", message);
}

if (!SR) {
  mic.disabled = true;
  mic.title = "Reconnaissance vocale non supportée par ce navigateur";
  handsFreeBtn.disabled = true;
  handsFreeBtn.title = "Reconnaissance vocale non supportée par ce navigateur";
} else {
  rec = new SR();
  rec.lang = "fr-FR";
  rec.interimResults = false;

  rec.onstart = () => { listening = true; mic.classList.add("on"); };
  rec.onend = () => {
    listening = false;
    mic.classList.remove("on");
    if (handsFree && !busy && !speechSynthesis.speaking) setTimeout(startListening, 400);
  };
  rec.onresult = (e) => send(e.results[0][0].transcript);
  rec.onerror = (e) => {
    if (e.error === "no-speech" || e.error === "aborted") return;
    if (handsFree) setHandsFree(false, "Mains libres arrêté : micro indisponible (" + e.error + ").");
    else add("bot", "Micro indisponible : " + e.error);
  };

  mic.addEventListener("click", () => {
    if ("speechSynthesis" in window) speechSynthesis.cancel();
    if (listening) rec.stop();
    else startListening();
  });

  handsFreeBtn.addEventListener("click", () => {
    setHandsFree(!handsFree);
    if (handsFree) startListening();
    else if (listening) rec.stop();
  });
}

// ===== Base documentaire ESP Dakar / Génie Info (RAG) =====
const DOC_CATEGORY_LABELS = {
  cours: "Cours / Support",
  reglement: "Règlement ESP",
  emploi_du_temps: "Emploi du temps",
  examens: "Examens / TD / TP",
  vie_esp: "Vie à l'ESP",
  autre: "Autre",
};

function openDocsModal() {
  if (!docsModal) return;
  closeProfileMenu();
  closeContextMenu();
  closeAttachMenu();
  if (!isDesktop()) closeSidebar();
  docsModal.hidden = false;
  loadDocs();
}

function closeDocsModal() {
  if (!docsModal) return;
  docsModal.hidden = true;
}

openDocsBtn?.addEventListener("click", openDocsModal);
closeDocsBtn?.addEventListener("click", closeDocsModal);
docsModal?.addEventListener("click", (e) => {
  if (e.target === docsModal) closeDocsModal();
});

async function loadDocs() {
  if (!docsListEl) return;
  docsListEl.innerHTML = '<p class="chat-list-empty">Chargement des documents…</p>';
  try {
    const r = await api("/docs.php");
    const data = await r.json();
    const docs = data.documents || [];
    const canManage = Boolean(data.can_manage_docs);

    if (docsCreateForm) docsCreateForm.hidden = !canManage;
    if (docsReadonlyNote) docsReadonlyNote.hidden = canManage;
    if (docsCountEl) docsCountEl.textContent = String(docs.length);

    const tabMonBtn = document.getElementById("tab-monitoring-btn");
    if (tabMonBtn) tabMonBtn.hidden = !Boolean(data.can_view_monitoring);

    // Adapte les options de portée du formulaire au rôle réel (contrôlé aussi côté serveur)
    const scopeEl = document.getElementById("doc-scope");
    if (scopeEl && data.role) {
      const isSuper = Boolean(data.is_super_admin);
      const isAdmin = data.role === "admin" || isSuper;
      const uDept = user?.department || "Genie Informatique";
      const uLvl = user?.level || "";
      Array.from(scopeEl.options).forEach((opt) => {
        const parts = (opt.value || "").split("|");
        const sc = parts[0];
        if (sc === "esp") {
          opt.hidden = !isSuper;
        } else if (sc === "department") {
          opt.hidden = !isAdmin;
        } else if (isAdmin) {
          opt.hidden = false;
        } else {
          // Délégué : uniquement sa propre promotion
          opt.hidden = !(parts[1] === uDept && parts[2] === uLvl);
        }
      });
      if (isSuper && scopeEl.dataset.userPicked !== "1") {
        scopeEl.value = "esp|ESP|Tous";
      } else if (scopeEl.selectedOptions[0]?.hidden) {
        const firstVisible = Array.from(scopeEl.options).find((o) => !o.hidden);
        if (firstVisible) scopeEl.value = firstVisible.value;
      }
      if (!scopeEl.dataset.boundChange) {
        scopeEl.dataset.boundChange = "1";
        scopeEl.addEventListener("change", () => { scopeEl.dataset.userPicked = "1"; });
      }
    }

    if (docsStatsEl) {
      if (canManage && data.stats) {
        docsStatsEl.hidden = false;
        docsStatsEl.textContent = "";
        [
          `Requêtes (30j) : ${data.stats.total_requests}`,
          `Cache : ${data.stats.cache_hits}`,
          `Modèle léger : ${data.stats.lite_requests}`,
          `Modèle complet : ${data.stats.flash_requests}`,
          `Latence moy. : ${data.stats.avg_latency_ms} ms`,
        ].forEach((txt) => {
          const sp = document.createElement("span");
          sp.className = "docs-stat-pill";
          sp.textContent = txt;
          docsStatsEl.appendChild(sp);
        });
      } else {
        docsStatsEl.hidden = true;
      }
    }

    docsListEl.textContent = "";
    if (!docs.length) {
      const empty = document.createElement("p");
      empty.className = "chat-list-empty";
      empty.textContent = "Aucun document ESP indexé pour l'instant. Ajoute un cours, règlement ou syllabus pour activer le RAG.";
      docsListEl.appendChild(empty);
      return;
    }

    docs.forEach((doc) => {
      const card = document.createElement("div");
      card.className = "doc-card";

      const head = document.createElement("div");
      head.className = "doc-card-head";

      const title = document.createElement("div");
      title.className = "doc-card-title";
      title.textContent = doc.title;
      head.appendChild(title);

      const actionsWrap = document.createElement("div");
      actionsWrap.className = "doc-card-actions";

      const viewBtn = document.createElement("button");
      viewBtn.type = "button";
      viewBtn.className = "doc-view-btn";
      viewBtn.textContent = "Voir";
      actionsWrap.appendChild(viewBtn);

      const dlBtn = document.createElement("button");
      dlBtn.type = "button";
      dlBtn.className = "doc-view-btn";
      dlBtn.textContent = "Télécharger";
      dlBtn.addEventListener("click", () => {
        window.open(`${API_URL}/docs.php?action=download&id=${doc.id}`, "_blank", "noopener");
      });
      actionsWrap.appendChild(dlBtn);

      if (data.is_super_admin && doc.visibility_scope !== "esp") {
        const pubBtn = document.createElement("button");
        pubBtn.type = "button";
        pubBtn.className = "doc-view-btn";
        pubBtn.textContent = "Rendre public (ESP)";
        pubBtn.title = "Rendre ce document accessible à tous les utilisateurs de l'ESP";
        pubBtn.addEventListener("click", async () => {
          pubBtn.disabled = true;
          try {
            const ur = await postJson("/docs.php?action=update", {
              id: doc.id,
              visibility_scope: "esp",
              department: "ESP",
              level: "Tous",
              track_id: null,
            });
            const udata = await ur.json();
            if (!ur.ok) throw new Error(udata.error || "Erreur.");
            showToast(`"${doc.title}" est maintenant accessible à toute l'ESP !`);
            loadDocs();
          } catch (err) {
            showToast("Erreur : " + err.message);
            pubBtn.disabled = false;
          }
        });
        actionsWrap.appendChild(pubBtn);
      }

      if (doc.can_delete) {
        const delBtn = document.createElement("button");
        delBtn.type = "button";
        delBtn.className = "doc-del-btn";
        delBtn.textContent = "Supprimer";
        delBtn.addEventListener("click", async () => {
          if (!confirm(`Supprimer "${doc.title}" de la base RAG ?`)) return;
          try {
            const dr = await postJson("/docs.php?action=delete", { id: doc.id });
            if (!dr.ok) throw new Error((await dr.json()).error || "Erreur.");
            showToast("Document retiré de la base RAG (suppression logique).");
            loadDocs();
          } catch (err) {
            showToast("Erreur : " + err.message);
          }
        });
        actionsWrap.appendChild(delBtn);
      }
      head.appendChild(actionsWrap);

      const meta = document.createElement("div");
      meta.className = "doc-card-meta";
      const embCount = Number(doc.embedded_count ?? 0);
      const chunkCount = Number(doc.chunk_count ?? 0);
      [
        DOC_CATEGORY_LABELS[doc.category] || doc.category,
        `${doc.department} · ${doc.level}` + (doc.visibility_scope ? ` (${doc.visibility_scope})` : ""),
        `${chunkCount} extrait(s)` + (chunkCount > 0 ? ` (${embCount} vectorisé(s))` : ""),
        doc.source_info ? `Source : ${doc.source_info}` : null,
      ].filter(Boolean).forEach((label) => {
        const b = document.createElement("span");
        b.className = "doc-badge";
        b.textContent = label;
        meta.appendChild(b);
      });

      const excerpt = document.createElement("p");
      excerpt.className = "doc-card-excerpt";
      excerpt.textContent = doc.excerpt + (doc.excerpt && doc.excerpt.length >= 180 ? "…" : "");

      const fullBox = document.createElement("div");
      fullBox.className = "doc-full-content";
      fullBox.hidden = true;

      viewBtn.addEventListener("click", async () => {
        if (!fullBox.hidden) {
          fullBox.hidden = true;
          viewBtn.textContent = "Voir";
          return;
        }
        if (fullBox.dataset.loaded !== "1") {
          viewBtn.disabled = true;
          try {
            const vr = await api(`/docs.php?action=view&id=${doc.id}`);
            const vdata = await vr.json();
            if (!vr.ok) throw new Error(vdata.error || "Erreur.");
            fullBox.textContent = vdata.document?.raw_content || "";
            fullBox.dataset.loaded = "1";
          } catch (err) {
            showToast("Impossible de charger le document : " + err.message);
            viewBtn.disabled = false;
            return;
          }
          viewBtn.disabled = false;
        }
        fullBox.hidden = false;
        viewBtn.textContent = "Masquer";
      });

      card.appendChild(head);
      card.appendChild(meta);
      card.appendChild(excerpt);
      card.appendChild(fullBox);
      docsListEl.appendChild(card);
    });
  } catch {
    docsListEl.textContent = "Impossible de charger la base documentaire.";
  }
}

docsSearchForm?.addEventListener("submit", async (e) => {
  e.preventDefault();
  const q = (docsSearchInput?.value || "").trim();
  if (!q || !docsSearchResults) {
    if (docsSearchResults) docsSearchResults.hidden = true;
    return;
  }
  docsSearchResults.hidden = false;
  docsSearchResults.textContent = "Recherche en cours…";
  try {
    const r = await api(`/docs.php?action=search&q=${encodeURIComponent(q)}`);
    const data = await r.json();
    const matches = data.matches || [];
    docsSearchResults.textContent = "";
    if (!matches.length) {
      const p = document.createElement("p");
      p.className = "chat-list-empty";
      p.textContent = "Aucun passage correspondant trouvé dans la base ESP.";
      docsSearchResults.appendChild(p);
      return;
    }
    matches.forEach((m) => {
      const card = document.createElement("div");
      card.className = "doc-card";
      const title = document.createElement("div");
      title.className = "doc-card-title";
      title.textContent = m.citation || `${m.title} (extrait #${Number(m.chunk_index) + 1})`;
      const meta = document.createElement("div");
      meta.className = "doc-card-meta";
      const badges = [];
      if (Number(m.vector_score || 0) > 0 && Number(m.lexical_score || 0) > 0) badges.push("Hybride (Mots-clés + Sémantique)");
      else if (Number(m.vector_score || 0) > 0) badges.push(`Sémantique (${Math.round(Number(m.vector_score) * 100)}%)`);
      else badges.push("Mots-clés");
      badges.push(`Extrait #${Number(m.chunk_index) + 1}`);
      badges.forEach((txt) => {
        const b = document.createElement("span");
        b.className = "doc-badge";
        b.textContent = txt;
        meta.appendChild(b);
      });
      const textP = document.createElement("p");
      textP.className = "doc-card-excerpt";
      textP.textContent = m.content;
      card.appendChild(title);
      card.appendChild(meta);
      card.appendChild(textP);
      docsSearchResults.appendChild(card);
    });
  } catch {
    docsSearchResults.textContent = "Erreur lors du test de recherche.";
  }
});

function isSupportedKnowledgeFile(file) {
  const name = (file.name || "").toLowerCase();
  if (!name || name.startsWith(".")) return false;
  return /\.(pdf|txt|md|csv|json|png|jpe?g|webp)$/i.test(name);
}

async function importKnowledgeFiles(fileList) {
  const files = Array.from(fileList || []).filter(isSupportedKnowledgeFile);
  if (!files.length) {
    showToast("Aucun fichier compatible trouvé (.pdf, .txt, .md, .csv, .json, images).");
    return;
  }

  const catEl = document.getElementById("doc-category");
  const scopeEl = document.getElementById("doc-scope");
  const srcEl = document.getElementById("doc-source");
  const titleEl = document.getElementById("doc-title");
  const submitBtn = document.getElementById("doc-submit-btn");

  const scopeParts = (scopeEl?.value || (user?.is_super_admin ? "esp|ESP|Tous" : `promotion|${user?.department || "Genie Informatique"}|${user?.level || "DUT2"}`)).split("|");
  const visibility_scope = scopeParts.length === 3 ? scopeParts[0] : "esp";
  const department = scopeParts.length === 3 ? scopeParts[1] : scopeParts[0];
  const level = scopeParts.length === 3 ? scopeParts[2] : (scopeParts[1] || "Tous");
  const category = catEl?.value || "cours";
  const sourceBase = (srcEl?.value || "").trim();

  if (submitBtn) submitBtn.disabled = true;
  if (docsImportStatus) docsImportStatus.hidden = false;

  let okCount = 0;
  let errCount = 0;
  const total = files.length;

  for (let i = 0; i < total; i++) {
    const file = files[i];
    const cleanTitle = (total === 1 && titleEl?.value.trim())
      ? titleEl.value.trim()
      : file.name.replace(/\.[^.]+$/, "");

    if (file.size > 18 * 1024 * 1024) {
      errCount++;
      showToast(`"${file.name}" ignoré (dépasse 18 Mo).`);
      continue;
    }

    const isText = /\.(txt|md|csv|json)$/i.test(file.name);
    if (docsImportStatus) {
      docsImportStatus.textContent = isText
        ? `Indexation ${i + 1}/${total} : ${file.name}…`
        : `Extraction & indexation ${i + 1}/${total} : ${file.name} (lecture PDF/image par Sekou)…`;
    }

    try {
      let r;
      if (isText) {
        const textContent = (await file.text()).slice(0, 250000);
        r = await postJson("/docs.php?action=create", {
          title: cleanTitle,
          category,
          department,
          level,
          visibility_scope,
          source_info: sourceBase || file.webkitRelativePath || file.name,
          content: textContent,
        });
      } else {
        const b64 = await readFileAsBase64(file);
        r = await postJson("/docs.php?action=import_file", {
          title: cleanTitle,
          category,
          department,
          level,
          visibility_scope,
          source_info: sourceBase || file.webkitRelativePath || file.name,
          file: {
            name: file.name,
            type: file.type || (file.name.toLowerCase().endsWith(".pdf") ? "application/pdf" : "application/octet-stream"),
            data: b64,
          },
        });
      }
      const resData = await r.json();
      if (!r.ok) throw new Error(resData.error || "Erreur.");
      okCount++;
    } catch (err) {
      errCount++;
      showToast(`${file.name} : ${err.message}`);
    }
  }

  if (submitBtn) submitBtn.disabled = false;
  if (docsImportStatus) {
    docsImportStatus.textContent = `Import terminé : ${okCount} document(s) indexé(s)` + (errCount ? `, ${errCount} erreur(s).` : " !");
  }
  if (okCount > 0) {
    if (total === 1 && titleEl) titleEl.value = "";
    loadDocs();
  }
}

docFileImport?.addEventListener("change", async (e) => {
  await importKnowledgeFiles(e.target.files);
  docFileImport.value = "";
});

docFolderImport?.addEventListener("change", async (e) => {
  await importKnowledgeFiles(e.target.files);
  docFolderImport.value = "";
});

docsCreateForm?.addEventListener("submit", async (e) => {
  e.preventDefault();
  const titleEl = document.getElementById("doc-title");
  const catEl = document.getElementById("doc-category");
  const scopeEl = document.getElementById("doc-scope");
  const srcEl = document.getElementById("doc-source");
  const contentEl = document.getElementById("doc-content");
  const submitBtn = document.getElementById("doc-submit-btn");

  const scopeParts = (scopeEl?.value || (user?.is_super_admin ? "esp|ESP|Tous" : `promotion|${user?.department || "Genie Informatique"}|${user?.level || "DUT2"}`)).split("|");
  const visibility_scope = scopeParts.length === 3 ? scopeParts[0] : "esp";
  const department = scopeParts.length === 3 ? scopeParts[1] : scopeParts[0];
  const level = scopeParts.length === 3 ? scopeParts[2] : (scopeParts[1] || "Tous");
  if (submitBtn) submitBtn.disabled = true;
  try {
    const r = await postJson("/docs.php?action=create", {
      title: titleEl?.value || "",
      category: catEl?.value || "cours",
      department,
      level,
      visibility_scope,
      source_info: srcEl?.value || "",
      content: contentEl?.value || "",
    });
    const data = await r.json();
    if (!r.ok) throw new Error(data.error || "Erreur lors de l'indexation.");
    showToast(`Document indexé (${data.chunk_count} extrait(s)) !`);
    docsCreateForm.reset();
    loadDocs();
  } catch (err) {
    showToast("Erreur : " + err.message);
  } finally {
    if (submitBtn) submitBtn.disabled = false;
  }
});

// ===== Onglets intégrés au dashboard existant (Lots 7, 8, 9) =====
const modalTabs = document.querySelectorAll("#docs-modal-tabs .modal-tab");
const tabPanels = {
  library: document.getElementById("tab-panel-library"),
  monitoring: document.getElementById("tab-panel-monitoring"),
  workspace: document.getElementById("tab-panel-workspace"),
};

modalTabs.forEach((btn) => {
  btn.addEventListener("click", () => {
    const target = btn.dataset.tab;
    modalTabs.forEach((b) => b.classList.toggle("active", b === btn));
    Object.entries(tabPanels).forEach(([k, el]) => {
      if (el) el.hidden = k !== target;
    });
    if (target === "monitoring") loadMonitoring();
    if (target === "workspace") {
      loadAcademicTracks();
      loadAsyncJobs();
    }
  });
});

async function loadMonitoring() {
  const box = document.getElementById("mon-content");
  const period = document.getElementById("mon-period")?.value || "month";
  if (!box) return;
  box.textContent = "Chargement du monitoring IA…";
  try {
    const r = await api(`/monitoring.php?period=${encodeURIComponent(period)}`);
    const d = await r.json();
    if (!r.ok) throw new Error(d.error || "Accès refusé.");
    box.textContent = "";
    const g = d.general || {};
    const pills = [
      `Appels : ${g.total_calls ?? 0}`,
      `Succès : ${g.success_calls ?? 0}`,
      `Erreurs fournisseur : ${g.provider_errors ?? 0}`,
      `Timeouts incertains : ${g.uncertain_timeouts ?? 0}`,
      `Fallbacks : ${g.fallback_calls ?? 0}`,
      `Tokens IN : ${g.total_input_tokens ?? 0}`,
      `Tokens OUT : ${g.total_output_tokens ?? 0}`,
      `Latence moy / p95 : ${g.avg_latency_ms ?? 0} / ${g.p95_latency_ms ?? 0} ms`,
    ];
    const statsDiv = document.createElement("div");
    statsDiv.className = "docs-stats";
    pills.forEach((t) => {
      const sp = document.createElement("span");
      sp.className = "docs-stat-pill";
      sp.textContent = t;
      statsDiv.appendChild(sp);
    });
    box.appendChild(statsDiv);

    if (d.can_view_financial && d.financial) {
      const finTitle = document.createElement("h4");
      finTitle.textContent = `Finances & Budgets (Super Admin · Quotas : ${d.financial.quota_mode})`;
      box.appendChild(finTitle);
      (d.financial.cost_summary || []).forEach((c) => {
        const p = document.createElement("p");
        p.className = "docs-hint";
        p.textContent = `${c.provider_code} — Estimé : ${c.estimated_usd} USD (${c.estimated_calls}) | Confirmé : ${c.confirmed_usd} USD (${c.confirmed_calls}) | Non vérifiable : ${c.unverifiable_calls} appel(s)`;
        box.appendChild(p);
      });
      (d.financial.budgets || []).forEach((b) => {
        if (!b.has_budget) return;
        const p = document.createElement("p");
        p.className = "docs-hint";
        p.textContent = `Budget ${b.provider_code} : ${b.total_tracked_usd} / ${b.monthly_limit_usd} USD (${b.utilization_pct} % · statut ${b.threshold_level})`;
        box.appendChild(p);
      });
      if (Array.isArray(d.financial.missing_pricing_models) && d.financial.missing_pricing_models.length > 0) {
        const warn = document.createElement("p");
        warn.className = "docs-readonly-note";
        warn.textContent = "Attention : tarif absent dans ai_model_pricing pour : "
          + d.financial.missing_pricing_models.map((m) => `${m.provider_code}/${m.model_key}`).join(", ")
          + " (coûts marqués non vérifiables tant que non configurés).";
        box.appendChild(warn);
      }
    }
  } catch (err) {
    box.textContent = "Monitoring indisponible : " + err.message;
  }
}

document.getElementById("mon-refresh-btn")?.addEventListener("click", loadMonitoring);
document.getElementById("mon-period")?.addEventListener("change", loadMonitoring);

async function loadAcademicTracks() {
  const sel = document.getElementById("student-track-select");
  const info = document.getElementById("track-quota-info");
  if (!sel || !info) return;
  try {
    const r = await api("/academic.php?action=referential");
    const d = await r.json();
    if (!r.ok) throw new Error(d.error || "Erreur.");
    sel.textContent = "";
    (d.tracks || []).forEach((tr) => {
      const opt = document.createElement("option");
      opt.value = String(tr.id);
      opt.textContent = `${tr.code} — ${tr.name}`;
      if (Number(d.user_track_id) === Number(tr.id)) opt.selected = true;
      sel.appendChild(opt);
    });
    info.textContent = `Modifications de parcours ce mois : ${d.track_changes_used ?? 0} / ${d.track_changes_max ?? 3} (le choix initial ne compte pas).`;
  } catch (err) {
    info.textContent = "Impossible de charger les parcours : " + err.message;
  }
}

document.getElementById("save-track-btn")?.addEventListener("click", async () => {
  const sel = document.getElementById("student-track-select");
  if (!sel || !sel.value) return;
  try {
    const r = await postJson("/academic.php?action=set_track", { track_id: Number(sel.value) });
    const d = await r.json();
    if (!r.ok) throw new Error(d.error || "Erreur.");
    showToast(d.message || "Parcours mis à jour !");
    loadAcademicTracks();
  } catch (err) {
    showToast("Erreur : " + err.message);
  }
});

async function loadAsyncJobs() {
  const list = document.getElementById("async-jobs-list");
  if (!list) return;
  try {
    const r = await api("/jobs.php?action=list");
    const d = await r.json();
    if (!r.ok) throw new Error(d.error || "Erreur.");
    const jobs = d.jobs || [];
    list.textContent = "";
    if (!jobs.length) {
      const p = document.createElement("p");
      p.className = "chat-list-empty";
      p.textContent = "Aucune tâche d'analyse asynchrone en cours.";
      list.appendChild(p);
      return;
    }
    jobs.forEach((j) => {
      const card = document.createElement("div");
      card.className = "doc-card";
      card.textContent = `#${j.id} · ${j.job_type} — ${j.status} (${j.progress_pct} %) · ${j.current_step || ""}`;
      list.appendChild(card);
    });
  } catch (err) {
    list.textContent = "Tâches indisponibles : " + err.message;
  }
}
