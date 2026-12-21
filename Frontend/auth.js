const API_URL = window.SEKOU_API_URL ?? "/api";

const errorBox = document.getElementById("error");
const infoBox = document.getElementById("info");
const title = document.getElementById("title");
const subtitle = document.getElementById("subtitle");

let pendingEmail = ""; // adresse en cours de vérification ou de réinitialisation

const TITLES = {
choice: ["Bienvenue", "Que veux-tu faire ?"],
register: ["Créer un compte", "Renseigne ton profil ESP pour recevoir ton code de vérification par e-mail."],
verify: ["Vérifie ton email", ""],
login: ["Connexion", "Connecte-toi avec ton e-mail vérifié."],
forgot: ["Mot de passe oublié", "On t'envoie un code par email pour prouver que le compte est à toi."],
reset: ["Nouveau mot de passe", ""],
};

let registerOptionsCache = null;

function showError(msg) {
  errorBox.textContent = msg || "";
}
function showInfo(msg, isSuccess = false) {
  infoBox.textContent = msg || "";
  infoBox.classList.toggle("success", Boolean(msg && isSuccess));
}

function populateTracksForDepartment(deptName) {
  const trackSel = document.getElementById("register-track");
  if (!trackSel) return;
  const tracks = (registerOptionsCache?.tracks || []).filter(
    (t) => !deptName || t.department_name === deptName
  );
  trackSel.textContent = "";
  const def = document.createElement("option");
  def.value = "";
  def.textContent = "À choisir plus tard";
  trackSel.appendChild(def);
  tracks.forEach((t) => {
    const opt = document.createElement("option");
    opt.value = String(t.id);
    opt.textContent = `${t.code} — ${t.name}`;
    trackSel.appendChild(opt);
  });
}

async function loadRegisterOptions() {
  if (location.protocol === "file:") return;
  try {
    const res = await fetch(`${API_URL}/auth.php?action=register_options`, { credentials: "include" });
    if (!res.ok) return;
    const data = await res.json();
    registerOptionsCache = data;

    const deptSel = document.getElementById("register-department");
    if (deptSel && Array.isArray(data.departments) && data.departments.length) {
      deptSel.textContent = "";
      data.departments.forEach((d) => {
        const opt = document.createElement("option");
        opt.value = d.name;
        opt.textContent = d.name === "Genie Informatique" ? "Génie Informatique" : d.name;
        deptSel.appendChild(opt);
      });
    }

    const lvlSel = document.getElementById("register-level");
    if (lvlSel && Array.isArray(data.levels) && data.levels.length) {
      lvlSel.textContent = "";
      const ph = document.createElement("option");
      ph.value = "";
      ph.disabled = true;
      ph.selected = true;
      ph.textContent = "Choisir…";
      lvlSel.appendChild(ph);
      data.levels.forEach((l) => {
        const opt = document.createElement("option");
        opt.value = l.code;
        opt.textContent = `${l.code} — ${l.label}`;
        lvlSel.appendChild(opt);
      });
    }

    const yrSel = document.getElementById("register-year");
    if (yrSel && Array.isArray(data.academic_years) && data.academic_years.length) {
      yrSel.textContent = "";
      data.academic_years.forEach((y) => {
        const opt = document.createElement("option");
        opt.value = y;
        opt.textContent = y;
        if (y === data.default_year) opt.selected = true;
        yrSel.appendChild(opt);
      });
    }

    populateTracksForDepartment(deptSel?.value || "Genie Informatique");
  } catch {
    // Garde les options par défaut présentes dans le HTML
  }
}

document.getElementById("register-department")?.addEventListener("change", (e) => {
  populateTracksForDepartment(e.target.value);
});

// Affiche un écran et cache les autres
function show(name) {
document.querySelectorAll(".view").forEach((v) => { v.hidden = v.id !== "view-" + name; });
title.textContent = TITLES[name][0];
subtitle.textContent = TITLES[name][1];
if (name === "verify") subtitle.textContent = `Un code à 6 chiffres a été envoyé à ${pendingEmail}.`;
if (name === "reset") subtitle.textContent = `Si un compte existe pour ${pendingEmail}, un code vient d'être envoyé.`;
showError("");
showInfo("");
}

// Appel POST vers auth.php (le cookie de session est géré par le navigateur)
async function post(action, data) {
if (location.protocol === "file:") {
    throw new Error("Ouvre cette page via un serveur web local (ex: Live Server http://localhost:5500), pas directement en double-cliquant sur le fichier HTML.");
}
let res;
try {
    res = await fetch(`${API_URL}/auth.php?action=${action}`, {
    method: "POST",
    credentials: "include",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify(data),
    });
} catch {
    throw new Error("Serveur injoignable. Le backend est-il lancé ?");
}
const json = await res.json().catch(() => ({}));
if (!res.ok) {
    const err = new Error(json.error || "Erreur.");
    err.data = json;
    throw err;
}
return json;
}

// Exécute une action en désactivant le bouton et en affichant l'erreur éventuelle
async function run(button, fn) {
button.disabled = true;
showError("");
try {
    await fn();
} catch (e) {
    showError(e.message);
} finally {
    button.disabled = false;
}
}

// Bouton "Renvoyer le code" : bloqué 60 secondes après chaque envoi
function cooldown(button, seconds = 60) {
clearInterval(button._timer);
let left = seconds;
const label = "Renvoyer le code";
button.disabled = true;
button.textContent = `${label} (${left}s)`;
button._timer = setInterval(() => {
    left -= 1;
    if (left <= 0) {
    clearInterval(button._timer);
    button.disabled = false;
    button.textContent = label;
    } else {
    button.textContent = `${label} (${left}s)`;
    }
}, 1000);
}

const val = (id) => document.getElementById(id).value;

//Navigation
document.querySelectorAll("[data-go]").forEach((b) => {
b.addEventListener("click", () => {
    const target = b.dataset.go;
    if (target === "forgot") document.getElementById("forgot-email").value = val("login-email");
    show(target);
});
});

// Case "Afficher les mots de passe"
document.querySelectorAll(".toggle-pw").forEach((box) => {
box.addEventListener("change", () => {
    box.closest("form").querySelectorAll('input[autocomplete$="password"]').forEach((i) => {
    i.type = box.checked ? "text" : "password";
    });
});
});

//Inscription
const registerForm = document.getElementById("register-form");
registerForm.addEventListener("submit", (e) => {
e.preventDefault();
run(registerForm.querySelector("button[type=submit]"), async () => {
    const firstName = val("register-first-name").trim();
    const lastName = val("register-last-name").trim();
    const department = val("register-department").trim();
    const level = val("register-level").trim();
    const academicYear = val("register-year").trim();
    const trackVal = val("register-track").trim();
    if (firstName.length < 2 || lastName.length < 2) {
      throw new Error("Renseigne ton nom et ton prénom (2 caractères minimum).");
    }
    if (!department || !level || !academicYear) {
      throw new Error("Sélectionne ton département, ta classe et ton année universitaire.");
    }
    if (val("register-password") !== val("register-confirm")) {
      throw new Error("Les deux mots de passe ne sont pas identiques.");
    }
    await post("register", {
      first_name: firstName,
      last_name: lastName,
      department,
      level,
      academic_year: academicYear,
      track_id: trackVal ? Number(trackVal) : null,
      email: val("register-email"),
      password: val("register-password"),
      confirm: val("register-confirm"),
    });
    pendingEmail = val("register-email").trim().toLowerCase();
    document.getElementById("verify-code").value = "";
    show("verify");
    cooldown(document.getElementById("resend-verify"));
});
});

//Vérification de l'email -> puis accès à la connexion
const verifyForm = document.getElementById("verify-form");
verifyForm.addEventListener("submit", (e) => {
e.preventDefault();
run(verifyForm.querySelector("button[type=submit]"), async () => {
    const res = await post("verify", { email: pendingEmail, code: val("verify-code") });
    const verifiedEmail = (res && res.email) || pendingEmail;
    document.getElementById("login-email").value = verifiedEmail;
    document.getElementById("login-password").value = "";
    show("login");
    showInfo(res?.message || "Compte vérifié avec succès ! Tu peux maintenant te connecter.", true);
    document.getElementById("login-password").focus();
});
});

const resendVerify = document.getElementById("resend-verify");
resendVerify.addEventListener("click", async () => {
showError("");
try {
    await post("resend", { email: pendingEmail });
    showInfo("Un nouveau code vient d'être envoyé.");
    cooldown(resendVerify);
} catch (e) {
    showError(e.message);
}
});

//Connexion
const loginForm = document.getElementById("login-form");
loginForm.addEventListener("submit", (e) => {
e.preventDefault();
run(loginForm.querySelector("button[type=submit]"), async () => {
    try {
    await post("login", { email: val("login-email"), password: val("login-password") });
    location.href = "index.html";
    } catch (err) {
      if (err.data && err.data.needs_verification) { // compte jamais confirmé : on passe à la saisie du code
        pendingEmail = err.data.email;
        show("verify");
        showInfo(err.message);
        cooldown(resendVerify);
        return;
    }
    throw err;
    }
});
});

//Mot de passe oublié
const forgotForm = document.getElementById("forgot-form");
forgotForm.addEventListener("submit", (e) => {
e.preventDefault();
run(forgotForm.querySelector("button[type=submit]"), async () => {
    await post("forgot", { email: val("forgot-email") });
    pendingEmail = val("forgot-email").trim().toLowerCase();
    show("reset");
    cooldown(resendReset);
});
});

const resendReset = document.getElementById("resend-reset");
resendReset.addEventListener("click", async () => {
showError("");
try {
    await post("forgot", { email: pendingEmail });
    showInfo("Si un compte existe, un nouveau code vient d'être envoyé.");
    cooldown(resendReset);
} catch (e) {
    showError(e.message);
}
});

const resetForm = document.getElementById("reset-form");
resetForm.addEventListener("submit", (e) => {
e.preventDefault();
run(resetForm.querySelector("button[type=submit]"), async () => {
    if (val("reset-password") !== val("reset-confirm")) {
    throw new Error("Les deux mots de passe ne sont pas identiques.");
    }
    await post("reset", {
    email: pendingEmail,
    code: val("reset-code"),
    password: val("reset-password"),
    confirm: val("reset-confirm"),
    });
    document.getElementById("login-email").value = pendingEmail;
    show("login");
    showInfo("Mot de passe modifié. Tu peux te connecter.");
});
});

// ===== Démarrage =====
show("choice");
loadRegisterOptions();

if (location.protocol === "file:") {
    showError("Page ouverte en mode fichier (file://). Lance Live Server (http://localhost:5500) pour éviter le blocage CORS.");
} else {
    // Si déjà connecté alors on va directement au chat
    fetch(`${API_URL}/auth.php?action=me`, { credentials: "include" })
    .then((r) => { if (r.ok) location.href = "index.html"; })
    .catch(() => {});
}