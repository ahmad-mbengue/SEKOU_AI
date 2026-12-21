# Checklist de Vérification Contrôlée — Production Render (`assistant_ia_eida`)

> **Important :** Un script exécuté localement (`scripts/check_env.php`) ne peut inspecter que l'environnement dans lequel il tourne. Les vérifications ci-dessous exigent un accès opérateur contrôlé au **Dashboard Render** et à la base **PostgreSQL Render (`assistant_ia_eida`)**.

## 1. Dashboard Render (Service Web `sekou-ai`)
- [ ] Vérifier le **commit SHA** actuellement déployé et l'état du dernier déploiement.
- [ ] Vérifier la présence (sans jamais exposer les valeurs) des variables d'environnement :
  - `GEMINI_API_KEY`, `GEMINI_MODEL`, `GEMINI_FALLBACK_MODEL`, `GEMINI_EMBEDDING_MODEL`, `GEMINI_EMBEDDING_DIMS`
  - `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS` (ou `DATABASE_URL`)
  - `ALLOWED_ORIGIN`, `COOKIE_SECURE`, `COOKIE_SAMESITE`
  - `ADMIN_EMAILS`, `MAIL_DRIVER`, `BREVO_API_KEY`, `BREVO_FROM_EMAIL`
  - Nouvelles variables optionnelles (valeurs sûres par défaut) :
    - `QUOTA_ENFORCEMENT_MODE=observe`
    - `SESSION_DRIVER=file` (ne passer à `pgsql` qu'après vérification des connexions max ci-dessous)
    - `ASYNC_JOBS_ENABLED=true`
    - `ORCHESTRATOR_ENABLED=true`
- [ ] Relever le plan du service Web (RAM, CPU, timeout HTTP reverse proxy, disque éphémère).
- [ ] Évaluer si un **Background Worker** Render séparé est disponible/souhaité pour `scripts/job_worker.php` (Lot 9).

## 2. Base PostgreSQL Render (`assistant_ia_eida`) — Requêtes STRICTEMENT en lecture seule
Exécuter dans une session `READ ONLY` avant toute migration en production :

```sql
BEGIN TRANSACTION READ ONLY;

-- 1. Version PostgreSQL & limites de connexions
SELECT version();
SHOW max_connections;

-- 2. Disponibilité de pgvector (arbitrage Lot 8)
SELECT name, default_version, installed_version
FROM pg_available_extensions
WHERE name IN ('vector', 'pg_trgm', 'unaccent');

-- 3. Valeurs réelles des utilisateurs (vérifier absence de valeurs atypiques)
SELECT role, department, level, COUNT(*) AS n
FROM users
GROUP BY 1, 2, 3
ORDER BY 1, 2, 3;

-- 4. Valeurs réelles des documents (vérifier absence de ('ESP', level <> 'Tous') ou casse divergente)
SELECT department, level, is_active, COUNT(*) AS n
FROM knowledge_documents
GROUP BY 1, 2, 3
ORDER BY 1, 2, 3;

-- 5. État du cache FAQ
SELECT department, level, COUNT(*) AS n
FROM qa_cache
GROUP BY 1, 2
ORDER BY 1, 2;

ROLLBACK;
```

## 3. Création sécurisée du tout premier `super_admin` (après déploiement du Lot 6)
**Sans accès au Shell Render (plan gratuit — recommandé) :**
1. Vérifiez que votre compte est déjà inscrit et **vérifié** sur l'application.
2. Dans Render → Service `sekou-ai` → **Environment**, ajoutez temporairement la variable :
   - `BOOTSTRAP_SUPER_ADMIN_EMAIL` = votre adresse e-mail vérifiée.
3. Cliquez sur **Save, rebuild, and deploy** : au démarrage, `Backend/init_db.php` promeut votre compte uniquement s'il y a `0` `super_admin` actif en base, journalise l'opération dans `admin_audit_logs` et se verrouille définitivement.
4. Une fois connecté en `super_admin`, **supprimez** la variable `BOOTSTRAP_SUPER_ADMIN_EMAIL` de Render.

*(Alternative avec Shell Render ou External Database URL : `php /var/www/scripts/bootstrap_super_admin.php --email="votre-email-verifie@domaine"`.)*
