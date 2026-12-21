# Rapport de Baseline Initiale — SEKOU AI (Lot 1)

**Date de capture :** 20 décembre 2026  
**Branche :** `main`  
**Commit de référence (`HEAD` & `origin/main`) :** `39504edd3b0fe2df356397f0568acef328e0daf8`  
**Base locale inspectée :** `assistant_ia` (PostgreSQL 18.6)  
**Base production Render :** `assistant_ia_eida` (**non inspectée automatiquement** — voir `docs/render_checklist.md`)

---

## 1. Résultats bruts de la suite existante (avant toute modification)

| Vérification | Commande | Résultat | Détail |
|---|---|---|---|
| Syntaxe PHP | `php -l Backend/*.php scripts/*.php` | **PASS** | 19/19 fichiers sans erreur de syntaxe |
| Syntaxe JS/MJS | `node --check Frontend/*.js scripts/*.mjs` | **PASS** | 6/6 fichiers sans erreur de syntaxe |
| Tests Backend | `php scripts/test_sekou.php` | **PASS** | 55 réussi(s), 0 échoué(s) |
| Tests Frontend | `node scripts/test_frontend.mjs` | **PASS** | 12 réussi(s), 0 échoué(s) (DOM & libs mockés) |

## 2. Anomalies préexistantes documentées (baseline honnête)
Les tests de sécurité ciblés (12 scénarios en lecture seule sur le commit `39504ed`) ont révélé **1 PASS / 11 FAIL** préexistants :
1. IDOR direct sur `GET /api/docs.php?action=view&id=` et absence de filtrage sur `GET /api/docs.php?action=list`.
2. Suppression physique (`DELETE` + `ON DELETE CASCADE`) sans contrôle de périmètre ni soft-delete.
3. Réécriture silencieuse des métadonnées invalides (`normalize_doc_meta()`).
4. `rag_reindex_all()` global ouvert aux `delegue` / `admin` et sans `try/catch/rollBack`.
5. `is_doc_manager()` excluant le rôle `super_admin` et exposant les stats globales aux `delegue`.
6. Collision possible dans `sekou_rag_version()` (`COUNT(*):MAX(updated_at)`), pas de purge `qa_cache`, pas de *deny-by-default* sur profils vides.
7. Bug confirmé dans `Backend/ai_core.php` L542 (`$pollPrompt = $prompt;` écrasant `$merged`).
8. Absence de suivi `usageMetadata`, de `maxOutputTokens`, de libération PDO avant cURL et de révocabilité des sessions.

## 3. Audit du rôle `delegue` (constat baseline)
Dans le commit `39504ed`, `delegue` partage exactement les mêmes droits que `admin` via `is_doc_manager()` (`Backend/bootstrap.php` L93) sans restriction de promotion ni de département. La cible validée borne strictement `delegue` aux documents `visibility_scope = 'promotion'` de sa propre `(department, level)` (lecture, import, modification de métadonnées, soft-delete, réindexation ciblée), sans accès aux stats globales ni aux autres promotions.

## 4. Limites de la baseline locale
Les éléments suivants ne sont **pas vérifiables** depuis un script local et nécessitent `docs/render_checklist.md` :
- Commit exact déployé côté backend sur Render.
- Schéma réel et données de `assistant_ia_eida`.
- Disponibilité de l'extension `pgvector` sur PostgreSQL Render.
- `max_connections`, RAM, disque, timeout proxy et variables d'environnement actives en production.
