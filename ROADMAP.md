# ROADMAP — SEKOU AI

**Dépôt :** `https://github.com/ahmad-mbengue/SEKOU_AI`  
**Application déployée :** `https://sekou-ai-0cfj.onrender.com/`  
**Stack :** PHP 8.2, Apache 2.4, PostgreSQL, Vanilla JS / HTML / CSS, Docker, Render.

## Vision produit
SEKOU AI est un assistant IA pédagogique et généraliste dédié à la communauté de l'École Supérieure Polytechnique de Dakar (ESP), alliant polyvalence (code, mathématiques, rédaction, analyse multi-documents) et maîtrise rigoureuse du référentiel documentaire ESP (RAG hybride, isolation académique, traçabilité des citations, contrôle des coûts et gouvernance RBAC).

## Décisions architecturales validées
1. Conservation de la stack PHP 8.2 / Apache / PostgreSQL / Vanilla JS / Docker / Render.
2. **Gemini** est l'unique fournisseur IA actif au lancement ; **Claude** et **OpenAI** sont intégrés dans l'architecture mais strictement désactivés jusqu'à validation ultérieure explicite.
3. **AI Gateway** centralisée + **Model Router** à 3 niveaux (`Rapide`, `Avancé`, `Expert`) avec mode `Auto` par défaut et choix manuel possible (**aucune rétrogradation silencieuse d'un choix manuel**).
4. Séparation stricte : consommation technique (`ai_call_logs`) ≠ coûts fournisseurs (`provider_cost_entries` : `estimated`, `confirmed`, `unverifiable` avec `cost_usd = NULL`, jamais `0`) ≠ quotas utilisateurs.
5. Mode observation (`QUOTA_ENFORCEMENT_MODE=observe`) avant enforcement ; quotas atomiques et équitables (erreurs `429`/`500`/`503` non facturées à l'étudiant ; `timeout_uncertain` explicite).
6. Budgets indépendants par fournisseur : 80 % avertissement, 90 % alerte + limitations configurables par `super_admin`, 100 % blocage des opérations coûteuses avec préservation des services essentiels.
7. Sécurité documentaire centralisée (`DocumentAccessGuard`) côté serveur, `visibility_scope` ∈ `{promotion, department, esp}`, *deny-by-default*, soft-delete, `restore`/`purge` réservés à `super_admin` (activés uniquement après RBAC).
8. RBAC explicite (`student < delegue < admin < super_admin`), bootstrap premier `super_admin` CLI sans e-mail/ID en dur, protection du dernier `super_admin`, révocation immédiate des sessions, champ `disabled_reason`, journal `admin_audit_logs`.
9. Monitoring IA intégré au tableau de bord administrateur existant (sans second dashboard, sans exposition des textes privés ni des clés API).
10. Périmètre académique actuel : département Génie Informatique, classes `DUT1`, `DUT2`, `L1`, `L2`, `L3` uniquement ; parcours `TR` et `GLSI` uniquement pour DUT et Licence ; **zéro enregistrement DIC** (schéma extensible). Aucune donnée académique fictive (semestres Licence et catalogue matières peuplés uniquement après confirmation).
11. Jobs asynchrones PostgreSQL avec re-vérification des permissions aux 4 étapes (soumission, exécution, reprise après crash, accès résultat), leases, DLQ et gestion explicite des timeouts incertains.
12. Orchestrateur multi-agents contrôlé (partageant `AiGateway`/`ModelRouter`, aucun droit autonome sur production/sécurité/RBAC/budgets, aucun entraînement automatique sur les conversations privées).

## Lots de développement
- **Lot 1 :** Baseline honnête, checklist Render, `scripts/check_env.php` lecture seule, `ROADMAP.md`.
- **Lot 2 :** `DocumentAccessGuard`, soft-delete, validation stricte métadonnées, sécurisation RAG, `qa_cache` et réindexation.
- **Lot 3 :** AI Gateway (Gemini actif), `ai_call_logs`, `provider_cost_entries` multi-entrées (réconciliation/ajustement, `NULL` si non vérifiable).
- **Lot 4 :** `ContextBudgetManager`, `maxOutputTokens`, historique borné, libération PDO avant cURL, optimisation mémoire RAG.
- **Lot 5 :** `ModelRouter` (`Auto` / `Rapide` / `Avancé` / `Expert`) sans rétrogradation silencieuse + `ClaudeProvider` & `OpenAIProvider` désactivés.
- **Lot 6 :** RBAC, `scripts/bootstrap_super_admin.php`, `SessionManager` (révocation immédiate, driver `file|pgsql`), `restore`/`purge`, `QuotaManager` atomique, `BudgetGuard`.
- **Lot 7 :** Monitoring IA intégré au tableau de bord existant (`admin` vs `super_admin`).
- **Lot 8 :** Référentiel académique (structure DUT/Licence, zéro DIC, zéro matière fictive), gestion parcours (3 changements/mois), RAG filtré + archives.
- **Lot 9 :** Queue asynchrone PostgreSQL (`JobQueue`, worker CLI, 4 contrôles permissions, DLQ, anti-famine) & analyse multi-documents.
- **Lot 10 :** Orchestrateur Multi-Agents contrôlé (`Orchestrator`), vérificateur de citations et mémoire opérationnelle.
