CREATE TABLE IF NOT EXISTS users (
    id            BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    name          VARCHAR(100) NOT NULL,
    first_name    VARCHAR(80) NOT NULL DEFAULT '',
    last_name     VARCHAR(80) NOT NULL DEFAULT '',
    email         VARCHAR(255) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role          VARCHAR(20) NOT NULL DEFAULT 'student',
    department    VARCHAR(80) NOT NULL DEFAULT 'Genie Informatique',
    level         VARCHAR(20) NOT NULL DEFAULT '2A',
    academic_year VARCHAR(16) NOT NULL DEFAULT '',
    email_verified_at TIMESTAMPTZ,
    created_at    TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- Base qui existait déjà : on ajoute les colonnes manquantes en douceur
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                WHERE table_name = 'users' AND column_name = 'email_verified_at') THEN
        ALTER TABLE users ADD COLUMN email_verified_at TIMESTAMPTZ;
        UPDATE users SET email_verified_at = created_at;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                WHERE table_name = 'users' AND column_name = 'role') THEN
        ALTER TABLE users ADD COLUMN role VARCHAR(20) NOT NULL DEFAULT 'student';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                WHERE table_name = 'users' AND column_name = 'department') THEN
        ALTER TABLE users ADD COLUMN department VARCHAR(80) NOT NULL DEFAULT 'Genie Informatique';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                WHERE table_schema = current_schema() AND table_name = 'users' AND column_name = 'level') THEN
        ALTER TABLE users ADD COLUMN level VARCHAR(20) NOT NULL DEFAULT '2A';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                WHERE table_schema = current_schema() AND table_name = 'users' AND column_name = 'is_active') THEN
        ALTER TABLE users ADD COLUMN is_active BOOLEAN NOT NULL DEFAULT TRUE;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                WHERE table_schema = current_schema() AND table_name = 'users' AND column_name = 'disabled_at') THEN
        ALTER TABLE users ADD COLUMN disabled_at TIMESTAMPTZ NULL;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                WHERE table_schema = current_schema() AND table_name = 'users' AND column_name = 'disabled_reason') THEN
        ALTER TABLE users ADD COLUMN disabled_reason TEXT NULL;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                WHERE table_schema = current_schema() AND table_name = 'users' AND column_name = 'session_version') THEN
        ALTER TABLE users ADD COLUMN session_version INT NOT NULL DEFAULT 1;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                WHERE table_schema = current_schema() AND table_name = 'users' AND column_name = 'track_id') THEN
        ALTER TABLE users ADD COLUMN track_id BIGINT NULL;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                WHERE table_schema = current_schema() AND table_name = 'users' AND column_name = 'preferences_json') THEN
        ALTER TABLE users ADD COLUMN preferences_json JSONB NOT NULL DEFAULT '{}'::jsonb;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                WHERE table_schema = current_schema() AND table_name = 'users' AND column_name = 'first_name') THEN
        ALTER TABLE users ADD COLUMN first_name VARCHAR(80) NOT NULL DEFAULT '';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                WHERE table_schema = current_schema() AND table_name = 'users' AND column_name = 'last_name') THEN
        ALTER TABLE users ADD COLUMN last_name VARCHAR(80) NOT NULL DEFAULT '';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                WHERE table_schema = current_schema() AND table_name = 'users' AND column_name = 'academic_year') THEN
        ALTER TABLE users ADD COLUMN academic_year VARCHAR(16) NOT NULL DEFAULT '';
    END IF;
END $$;

-- Codes à 6 chiffres envoyés par email (vérification d'adresse et mot de passe oublié)
CREATE TABLE IF NOT EXISTS email_codes (
    id         BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    user_id    BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    purpose    VARCHAR(10) NOT NULL CHECK (purpose IN ('verify', 'reset')),
    code_hash  VARCHAR(255) NOT NULL,
    attempts   INT NOT NULL DEFAULT 0,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at TIMESTAMPTZ NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_email_codes ON email_codes (user_id, purpose);

-- Compteur de tentatives (connexion, envois de codes...) pour bloquer les abus
CREATE TABLE IF NOT EXISTS rate_limits (
    id         BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    bucket     VARCHAR(300) NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_rate_limits ON rate_limits (bucket, created_at);

CREATE TABLE IF NOT EXISTS conversations (
    id                  VARCHAR(36) PRIMARY KEY,
    user_id             BIGINT REFERENCES users(id) ON DELETE CASCADE,
    title               VARCHAR(100) NOT NULL DEFAULT '',
    summary             TEXT NOT NULL DEFAULT '',
    summary_up_to_msg_id BIGINT NOT NULL DEFAULT 0,
    active_topic        VARCHAR(255) NOT NULL DEFAULT '',
    pending_question    TEXT NOT NULL DEFAULT '',
    pending_options     JSONB NOT NULL DEFAULT '[]'::jsonb,
    key_facts           JSONB NOT NULL DEFAULT '[]'::jsonb,
    created_at          TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_conversations_user ON conversations (user_id, updated_at DESC);

-- Migration douce : colonnes de mémoire conversationnelle si la table existait déjà
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                WHERE table_schema = current_schema() AND table_name = 'conversations' AND column_name = 'summary') THEN
        ALTER TABLE conversations ADD COLUMN summary TEXT NOT NULL DEFAULT '';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                WHERE table_schema = current_schema() AND table_name = 'conversations' AND column_name = 'summary_up_to_msg_id') THEN
        ALTER TABLE conversations ADD COLUMN summary_up_to_msg_id BIGINT NOT NULL DEFAULT 0;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                WHERE table_schema = current_schema() AND table_name = 'conversations' AND column_name = 'active_topic') THEN
        ALTER TABLE conversations ADD COLUMN active_topic VARCHAR(255) NOT NULL DEFAULT '';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                WHERE table_schema = current_schema() AND table_name = 'conversations' AND column_name = 'pending_question') THEN
        ALTER TABLE conversations ADD COLUMN pending_question TEXT NOT NULL DEFAULT '';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                WHERE table_schema = current_schema() AND table_name = 'conversations' AND column_name = 'pending_options') THEN
        ALTER TABLE conversations ADD COLUMN pending_options JSONB NOT NULL DEFAULT '[]'::jsonb;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                WHERE table_schema = current_schema() AND table_name = 'conversations' AND column_name = 'key_facts') THEN
        ALTER TABLE conversations ADD COLUMN key_facts JSONB NOT NULL DEFAULT '[]'::jsonb;
    END IF;
END $$;

CREATE TABLE IF NOT EXISTS messages (
    id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    conversation_id VARCHAR(36) NOT NULL,
    role            VARCHAR(10) NOT NULL CHECK (role IN ('user', 'assistant')),
    content         TEXT NOT NULL,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_messages_conversation
        FOREIGN KEY (conversation_id) REFERENCES conversations(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_conversation ON messages (conversation_id, id);

-- Anciennes conversations : on crée leur fiche, sans propriétaire pour l'instant
-- (tu les rattacheras à ton compte avec scripts/claim_conversations.php)
INSERT INTO conversations (id, user_id, title, created_at, updated_at)
SELECT m.conversation_id,
    CAST(NULL AS BIGINT),
    LEFT(COALESCE((SELECT f.content FROM messages f
                    WHERE f.conversation_id = m.conversation_id AND f.role = 'user'
                    ORDER BY f.id LIMIT 1), ''), 60),
    MIN(m.created_at),
    MAX(m.created_at)
FROM messages m
GROUP BY m.conversation_id
ON CONFLICT (id) DO NOTHING;

-- Lien messages -> conversations pour une base qui existait déjà
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_messages_conversation') THEN
        ALTER TABLE messages
            ADD CONSTRAINT fk_messages_conversation
            FOREIGN KEY (conversation_id) REFERENCES conversations(id) ON DELETE CASCADE;
    END IF;
END $$;

-- Base documentaire ESP Dakar (RAG)
CREATE TABLE IF NOT EXISTS knowledge_documents (
    id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    title       VARCHAR(180) NOT NULL,
    category    VARCHAR(60) NOT NULL DEFAULT 'cours',
    department  VARCHAR(80) NOT NULL DEFAULT 'Genie Informatique',
    level       VARCHAR(20) NOT NULL DEFAULT '2A',
    source_info VARCHAR(255) NOT NULL DEFAULT '',
    raw_content TEXT NOT NULL,
    created_by  BIGINT REFERENCES users(id) ON DELETE SET NULL,
    is_active   BOOLEAN NOT NULL DEFAULT TRUE,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_knowledge_docs_scope
    ON knowledge_documents (department, level, is_active, updated_at DESC);

CREATE TABLE IF NOT EXISTS knowledge_chunks (
    id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    document_id     BIGINT NOT NULL REFERENCES knowledge_documents(id) ON DELETE CASCADE,
    chunk_index     INT NOT NULL,
    section_title   VARCHAR(255) NOT NULL DEFAULT '',
    page_label      VARCHAR(40) NOT NULL DEFAULT '',
    content         TEXT NOT NULL,
    embedding       JSONB,
    embedding_model VARCHAR(80) NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS idx_knowledge_chunks_doc
    ON knowledge_chunks (document_id, chunk_index);
CREATE INDEX IF NOT EXISTS idx_knowledge_chunks_tsv
    ON knowledge_chunks USING GIN (to_tsvector('french', content));

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                WHERE table_name = 'knowledge_chunks' AND column_name = 'section_title') THEN
        ALTER TABLE knowledge_chunks ADD COLUMN section_title VARCHAR(255) NOT NULL DEFAULT '';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                WHERE table_name = 'knowledge_chunks' AND column_name = 'page_label') THEN
        ALTER TABLE knowledge_chunks ADD COLUMN page_label VARCHAR(40) NOT NULL DEFAULT '';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                WHERE table_name = 'knowledge_chunks' AND column_name = 'embedding') THEN
        ALTER TABLE knowledge_chunks ADD COLUMN embedding JSONB;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                WHERE table_name = 'knowledge_chunks' AND column_name = 'embedding_model') THEN
        ALTER TABLE knowledge_chunks ADD COLUMN embedding_model VARCHAR(80) NOT NULL DEFAULT '';
    END IF;
END $$;

-- Cache des réponses FAQ (évite de repayer les mêmes questions simples)
CREATE TABLE IF NOT EXISTS qa_cache (
    cache_key     CHAR(64) PRIMARY KEY,
    department    VARCHAR(80) NOT NULL,
    level         VARCHAR(20) NOT NULL,
    question_norm TEXT NOT NULL,
    reply         TEXT NOT NULL,
    sources       JSONB NOT NULL DEFAULT '[]'::jsonb,
    model_used    VARCHAR(80) NOT NULL DEFAULT '',
    hit_count     INT NOT NULL DEFAULT 0,
    created_at    TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at    TIMESTAMPTZ NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_qa_cache_expires ON qa_cache (expires_at);

-- Cache persistant des embeddings de requêtes (évite l'appel réseau Gemini sur les requêtes répétées)
CREATE TABLE IF NOT EXISTS query_embeddings_cache (
    cache_key       CHAR(64) PRIMARY KEY,
    embedding_model VARCHAR(80) NOT NULL,
    question_norm   TEXT NOT NULL,
    embedding       JSONB NOT NULL,
    hit_count       INT NOT NULL DEFAULT 0,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at      TIMESTAMPTZ NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_query_emb_cache_expires ON query_embeddings_cache (expires_at);

-- Journal d'observabilité (modèle utilisé, cache, latence, sources RAG, statut)
CREATE TABLE IF NOT EXISTS chat_logs (
    id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    user_id         BIGINT REFERENCES users(id) ON DELETE SET NULL,
    conversation_id VARCHAR(36) NOT NULL,
    route_tier      VARCHAR(20) NOT NULL,
    model_used      VARCHAR(80) NOT NULL,
    cache_hit       BOOLEAN NOT NULL DEFAULT FALSE,
    rag_count       INT NOT NULL DEFAULT 0,
    rag_sources     JSONB NOT NULL DEFAULT '[]'::jsonb,
    has_files       BOOLEAN NOT NULL DEFAULT FALSE,
    latency_ms      INT NOT NULL DEFAULT 0,
    status_code     INT NOT NULL DEFAULT 200,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_chat_logs_created ON chat_logs (created_at DESC);


-- =====================================================================
-- LOTS 2 À 10 : EXTENSIONS ADDITIVES IDEMPOTENTES (ZÉRO PERTE DE DONNÉES)
-- =====================================================================

-- 1. LOT 2 & LOT 8 : Sécurité documentaire, Soft-Delete & métadonnées académiques
DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = current_schema()
          AND table_name = 'knowledge_documents' AND column_name = 'visibility_scope'
    ) THEN
        ALTER TABLE knowledge_documents
            ADD COLUMN visibility_scope VARCHAR(20) NOT NULL DEFAULT 'promotion';
        UPDATE knowledge_documents
        SET visibility_scope = CASE
            WHEN department = 'ESP' AND level = 'Tous' THEN 'esp'
            WHEN department <> 'ESP' AND level = 'Tous' THEN 'department'
            ELSE 'promotion'
        END;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = current_schema()
          AND table_name = 'knowledge_documents' AND column_name = 'deleted_at'
    ) THEN
        ALTER TABLE knowledge_documents ADD COLUMN deleted_at TIMESTAMPTZ NULL;
        UPDATE knowledge_documents
        SET deleted_at = COALESCE(updated_at, CURRENT_TIMESTAMP)
        WHERE is_active = FALSE AND deleted_at IS NULL;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = current_schema()
          AND table_name = 'knowledge_documents' AND column_name = 'deleted_by'
    ) THEN
        ALTER TABLE knowledge_documents
            ADD COLUMN deleted_by BIGINT NULL REFERENCES users(id) ON DELETE SET NULL;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = current_schema()
          AND table_name = 'knowledge_documents' AND column_name = 'track_id'
    ) THEN
        ALTER TABLE knowledge_documents ADD COLUMN track_id BIGINT NULL;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = current_schema()
          AND table_name = 'knowledge_documents' AND column_name = 'academic_year_id'
    ) THEN
        ALTER TABLE knowledge_documents ADD COLUMN academic_year_id BIGINT NULL;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = current_schema()
          AND table_name = 'knowledge_documents' AND column_name = 'semester_id'
    ) THEN
        ALTER TABLE knowledge_documents ADD COLUMN semester_id BIGINT NULL;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = current_schema()
          AND table_name = 'knowledge_documents' AND column_name = 'subject_id'
    ) THEN
        ALTER TABLE knowledge_documents ADD COLUMN subject_id BIGINT NULL;
    END IF;
END $$;

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'chk_knowledge_docs_visibility_scope') THEN
        ALTER TABLE knowledge_documents
            ADD CONSTRAINT chk_knowledge_docs_visibility_scope
            CHECK (visibility_scope IN ('promotion', 'department', 'esp'));
    END IF;
    -- Contrainte unidirectionnelle compatible rollback
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'chk_knowledge_docs_soft_delete') THEN
        ALTER TABLE knowledge_documents
            ADD CONSTRAINT chk_knowledge_docs_soft_delete
            CHECK (deleted_at IS NULL OR is_active = FALSE);
    END IF;
END $$;

CREATE INDEX IF NOT EXISTS idx_knowledge_docs_active_scope
    ON knowledge_documents (visibility_scope, department, level, updated_at DESC)
    WHERE is_active = TRUE AND deleted_at IS NULL;
CREATE INDEX IF NOT EXISTS idx_knowledge_docs_deleted
    ON knowledge_documents (deleted_at DESC)
    WHERE deleted_at IS NOT NULL;
CREATE INDEX IF NOT EXISTS idx_qa_cache_scope
    ON qa_cache (department, level);
CREATE INDEX IF NOT EXISTS idx_messages_conv_created
    ON messages (conversation_id, created_at DESC);

-- 2. LOT 3 & LOT 5 : AI Gateway, Modèles, Tarifs, Télémétrie & Coûts versionnés
CREATE TABLE IF NOT EXISTS ai_providers (
    code         VARCHAR(32) PRIMARY KEY,
    display_name VARCHAR(80) NOT NULL,
    is_enabled   BOOLEAN NOT NULL DEFAULT FALSE,
    config_meta  JSONB NOT NULL DEFAULT '{}'::jsonb,
    updated_at   TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

INSERT INTO ai_providers (code, display_name, is_enabled)
VALUES
    ('gemini', 'Google Gemini', TRUE),
    ('claude', 'Anthropic Claude', FALSE),
    ('openai', 'OpenAI', FALSE)
ON CONFLICT (code) DO NOTHING;

CREATE TABLE IF NOT EXISTS ai_models (
    id                  BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    provider_code       VARCHAR(32) NOT NULL REFERENCES ai_providers(code) ON DELETE CASCADE,
    model_key           VARCHAR(80) NOT NULL,
    tier                VARCHAR(20) NOT NULL CHECK (tier IN ('fast', 'advanced', 'expert', 'embedding')),
    capabilities_json   JSONB NOT NULL DEFAULT '{}'::jsonb,
    is_enabled          BOOLEAN NOT NULL DEFAULT TRUE,
    is_fallback_allowed BOOLEAN NOT NULL DEFAULT TRUE,
    max_output_tokens   INT NOT NULL DEFAULT 3200,
    priority            INT NOT NULL DEFAULT 10,
    updated_at          TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (provider_code, model_key, tier)
);

INSERT INTO ai_models (provider_code, model_key, tier, is_enabled, is_fallback_allowed, max_output_tokens, priority)
VALUES
    ('gemini', 'gemini-3.1-flash-lite',  'fast',      TRUE, TRUE, 1400, 10),
    ('gemini', 'gemini-3-flash-preview', 'advanced',  TRUE, TRUE, 3200, 10),
    ('gemini', 'gemini-3-flash-preview', 'expert',    TRUE, TRUE, 4800, 10),
    ('gemini', 'gemini-embedding-001',   'embedding', TRUE, FALSE, 0,   10)
ON CONFLICT (provider_code, model_key, tier) DO NOTHING;

CREATE TABLE IF NOT EXISTS ai_model_pricing (
    id                   BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    model_id             BIGINT NOT NULL REFERENCES ai_models(id) ON DELETE CASCADE,
    input_per_1m_usd     NUMERIC(10, 6) NOT NULL CHECK (input_per_1m_usd >= 0),
    output_per_1m_usd    NUMERIC(10, 6) NOT NULL CHECK (output_per_1m_usd >= 0),
    reasoning_per_1m_usd NUMERIC(10, 6) NULL CHECK (reasoning_per_1m_usd IS NULL OR reasoning_per_1m_usd >= 0),
    effective_from       TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    effective_to         TIMESTAMPTZ NULL,
    source_note          VARCHAR(255) NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS idx_ai_model_pricing_active ON ai_model_pricing (model_id, effective_from DESC);

-- Journal technique strict (AUCUN texte privé de conversation)
CREATE TABLE IF NOT EXISTS ai_call_logs (
    id                     BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    request_correlation_id VARCHAR(64) NOT NULL,
    user_id                BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    conversation_id        VARCHAR(36) NULL,
    operation_type         VARCHAR(32) NOT NULL,
    agent_name             VARCHAR(40) NULL,
    requested_mode         VARCHAR(16) NULL,
    resolved_tier          VARCHAR(16) NULL,
    routing_reason         VARCHAR(80) NULL,
    provider_code          VARCHAR(32) NOT NULL,
    model_key              VARCHAR(80) NOT NULL,
    attempt_number         INT NOT NULL DEFAULT 1,
    is_fallback            BOOLEAN NOT NULL DEFAULT FALSE,
    status                 VARCHAR(24) NOT NULL CHECK (status IN ('success', 'provider_error', 'client_error', 'timeout_uncertain')),
    http_status            INT NOT NULL DEFAULT 0,
    error_code             VARCHAR(40) NULL,
    input_tokens           INT NULL,
    output_tokens          INT NULL,
    reasoning_tokens       INT NULL,
    usage_source           VARCHAR(24) NOT NULL DEFAULT 'unavailable' CHECK (usage_source IN ('provider_metadata', 'unavailable')),
    latency_ms             INT NOT NULL DEFAULT 0,
    created_at             TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_ai_call_logs_created ON ai_call_logs (created_at DESC);
CREATE INDEX IF NOT EXISTS idx_ai_call_logs_user ON ai_call_logs (user_id, created_at DESC);
CREATE INDEX IF NOT EXISTS idx_ai_call_logs_corr ON ai_call_logs (request_correlation_id);

-- Entrées de coûts fournisseurs versionnées (SANS UNIQUE(call_log_id), supporte réconciliations/ajustements)
CREATE TABLE IF NOT EXISTS provider_cost_entries (
    id                  BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    call_log_id         BIGINT NOT NULL REFERENCES ai_call_logs(id) ON DELETE CASCADE,
    provider_code       VARCHAR(32) NOT NULL,
    model_key           VARCHAR(80) NOT NULL,
    entry_type          VARCHAR(32) NOT NULL CHECK (entry_type IN ('initial_estimate', 'provider_reconciliation', 'adjustment')),
    cost_status         VARCHAR(20) NOT NULL CHECK (cost_status IN ('estimated', 'confirmed', 'unverifiable')),
    cost_usd            NUMERIC(12, 8) NULL,
    pricing_id          BIGINT NULL REFERENCES ai_model_pricing(id) ON DELETE SET NULL,
    supersedes_entry_id BIGINT NULL REFERENCES provider_cost_entries(id) ON DELETE SET NULL,
    is_current          BOOLEAN NOT NULL DEFAULT TRUE,
    note                TEXT NULL,
    recorded_by         BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    created_at          TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_cost_unverifiable_null CHECK (
        (cost_status = 'unverifiable' AND cost_usd IS NULL)
        OR (cost_status IN ('estimated', 'confirmed') AND cost_usd IS NOT NULL AND cost_usd >= 0)
    )
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_provider_cost_current_per_call
    ON provider_cost_entries (call_log_id) WHERE is_current = TRUE;
CREATE INDEX IF NOT EXISTS idx_provider_cost_provider_date
    ON provider_cost_entries (provider_code, created_at DESC) WHERE is_current = TRUE;

-- 3. LOT 6 : Audit RBAC, Sessions PostgreSQL, Quotas atomiques & Budgets indépendants
CREATE TABLE IF NOT EXISTS admin_audit_logs (
    id            BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    actor_user_id BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    action        VARCHAR(80) NOT NULL,
    target_type   VARCHAR(40) NOT NULL,
    target_id     VARCHAR(80) NOT NULL,
    before_state  JSONB NOT NULL DEFAULT '{}'::jsonb,
    after_state   JSONB NOT NULL DEFAULT '{}'::jsonb,
    reason        TEXT NOT NULL DEFAULT '',
    created_at    TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_admin_audit_created ON admin_audit_logs (created_at DESC);

CREATE TABLE IF NOT EXISTS user_sessions (
    session_id       VARCHAR(128) PRIMARY KEY,
    user_id          BIGINT NULL REFERENCES users(id) ON DELETE CASCADE,
    payload          TEXT NOT NULL DEFAULT '',
    ip_hash          CHAR(64) NOT NULL DEFAULT '',
    user_agent_hash  CHAR(64) NOT NULL DEFAULT '',
    last_activity_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at       TIMESTAMPTZ NOT NULL,
    revoked_at       TIMESTAMPTZ NULL
);
CREATE INDEX IF NOT EXISTS idx_user_sessions_user ON user_sessions (user_id) WHERE revoked_at IS NULL;
CREATE INDEX IF NOT EXISTS idx_user_sessions_expires ON user_sessions (expires_at);

CREATE TABLE IF NOT EXISTS quota_profiles (
    role              VARCHAR(20) PRIMARY KEY,
    rpm_limit         INT NULL CHECK (rpm_limit IS NULL OR rpm_limit > 0),
    daily_token_limit BIGINT NULL CHECK (daily_token_limit IS NULL OR daily_token_limit > 0),
    is_active         BOOLEAN NOT NULL DEFAULT TRUE,
    updated_at        TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS user_quota_overrides (
    id                BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    user_id           BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    rpm_limit         INT NULL CHECK (rpm_limit IS NULL OR rpm_limit > 0),
    daily_token_limit BIGINT NULL CHECK (daily_token_limit IS NULL OR daily_token_limit > 0),
    expires_at        TIMESTAMPTZ NULL,
    granted_by        BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    reason            TEXT NOT NULL DEFAULT '',
    created_at        TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_user_quota_overrides_user ON user_quota_overrides (user_id, expires_at);

CREATE TABLE IF NOT EXISTS user_quota_usage_windows (
    user_id       BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    window_type   VARCHAR(10) NOT NULL CHECK (window_type IN ('minute', 'day')),
    window_key    VARCHAR(24) NOT NULL,
    request_count INT NOT NULL DEFAULT 0 CHECK (request_count >= 0),
    token_count   BIGINT NOT NULL DEFAULT 0 CHECK (token_count >= 0),
    updated_at    TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, window_type, window_key)
);

CREATE TABLE IF NOT EXISTS user_quota_events (
    id                     BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    request_correlation_id VARCHAR(64) NOT NULL UNIQUE,
    user_id                BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    minute_window_key      VARCHAR(24) NOT NULL,
    day_window_key         VARCHAR(24) NOT NULL,
    status                 VARCHAR(32) NOT NULL CHECK (status IN ('reserved', 'committed', 'released_provider_fault', 'uncertain')),
    tokens_charged         BIGINT NOT NULL DEFAULT 0,
    created_at             TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finalized_at           TIMESTAMPTZ NULL
);

CREATE TABLE IF NOT EXISTS provider_budgets (
    provider_code         VARCHAR(32) PRIMARY KEY REFERENCES ai_providers(code) ON DELETE CASCADE,
    monthly_limit_usd     NUMERIC(12, 4) NULL CHECK (monthly_limit_usd IS NULL OR monthly_limit_usd > 0),
    warn_pct              INT NOT NULL DEFAULT 80,
    alert_pct             INT NOT NULL DEFAULT 90,
    restrict_expert_at_90 BOOLEAN NOT NULL DEFAULT TRUE,
    block_costly_at_100   BOOLEAN NOT NULL DEFAULT TRUE,
    is_active             BOOLEAN NOT NULL DEFAULT FALSE,
    updated_at            TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS budget_alerts_log (
    id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    provider_code   VARCHAR(32) NOT NULL,
    period_key      VARCHAR(16) NOT NULL,
    threshold_level VARCHAR(24) NOT NULL,
    utilization_pct NUMERIC(6, 2) NOT NULL,
    spent_usd       NUMERIC(12, 6) NOT NULL,
    limit_usd       NUMERIC(12, 4) NOT NULL,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (provider_code, period_key, threshold_level)
);

-- 4. LOT 8 : Référentiel académique ESP (DUT1, DUT2, L1, L2, L3 uniquement — ZÉRO DIC, ZÉRO matière fictive)
CREATE TABLE IF NOT EXISTS academic_departments (
    id         BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    code       VARCHAR(24) NOT NULL UNIQUE,
    name       VARCHAR(100) NOT NULL UNIQUE,
    is_active  BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

INSERT INTO academic_departments (code, name)
VALUES ('DGI', 'Genie Informatique')
ON CONFLICT (code) DO NOTHING;

CREATE TABLE IF NOT EXISTS academic_levels (
    id         BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    code       VARCHAR(20) NOT NULL UNIQUE,
    label      VARCHAR(80) NOT NULL,
    cycle      VARCHAR(20) NOT NULL,
    sort_order INT NOT NULL DEFAULT 10,
    is_active  BOOLEAN NOT NULL DEFAULT TRUE
);

-- Périmètre strict validé : DUT1, DUT2, L1, L2, L3 uniquement (AUCUN enregistrement DIC)
INSERT INTO academic_levels (code, label, cycle, sort_order)
VALUES
    ('DUT1', 'DUT 1ère année', 'DUT', 1),
    ('DUT2', 'DUT 2ème année', 'DUT', 2),
    ('L1',   'Licence 1',      'Licence', 3),
    ('L2',   'Licence 2',      'Licence', 4),
    ('L3',   'Licence 3',      'Licence', 5)
ON CONFLICT (code) DO NOTHING;

CREATE TABLE IF NOT EXISTS academic_tracks (
    id            BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    department_id BIGINT NOT NULL REFERENCES academic_departments(id) ON DELETE CASCADE,
    code          VARCHAR(20) NOT NULL,
    name          VARCHAR(120) NOT NULL,
    is_active     BOOLEAN NOT NULL DEFAULT TRUE,
    UNIQUE (department_id, code)
);

INSERT INTO academic_tracks (department_id, code, name)
SELECT d.id, t.code, t.name
FROM academic_departments d
CROSS JOIN (VALUES
    ('GLSI', 'Génie Logiciel et Systèmes d''Information'),
    ('TR',   'Télécommunications et Réseaux')
) AS t(code, name)
WHERE d.code = 'DGI'
ON CONFLICT (department_id, code) DO NOTHING;

CREATE TABLE IF NOT EXISTS academic_years (
    id         BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    label      VARCHAR(16) NOT NULL UNIQUE,
    is_current BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- Structure prête pour les semestres & matières (ZÉRO donnée fictive insérée avant validation humaine)
CREATE TABLE IF NOT EXISTS academic_semesters (
    id       BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    code     VARCHAR(16) NOT NULL,
    label    VARCHAR(80) NOT NULL,
    level_id BIGINT NOT NULL REFERENCES academic_levels(id) ON DELETE CASCADE,
    UNIQUE (level_id, code)
);

CREATE TABLE IF NOT EXISTS academic_subjects (
    id            BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    department_id BIGINT NOT NULL REFERENCES academic_departments(id) ON DELETE CASCADE,
    code          VARCHAR(32) NOT NULL,
    name          VARCHAR(140) NOT NULL,
    is_active     BOOLEAN NOT NULL DEFAULT TRUE,
    UNIQUE (department_id, code)
);

CREATE TABLE IF NOT EXISTS subject_offerings (
    id           BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    subject_id   BIGINT NOT NULL REFERENCES academic_subjects(id) ON DELETE CASCADE,
    level_id     BIGINT NOT NULL REFERENCES academic_levels(id) ON DELETE CASCADE,
    track_id     BIGINT NULL REFERENCES academic_tracks(id) ON DELETE SET NULL,
    semester_id  BIGINT NULL REFERENCES academic_semesters(id) ON DELETE SET NULL,
    variant_note VARCHAR(255) NOT NULL DEFAULT ''
);

CREATE TABLE IF NOT EXISTS user_track_changes (
    id                 BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    user_id            BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    old_track_id       BIGINT NULL REFERENCES academic_tracks(id) ON DELETE SET NULL,
    new_track_id       BIGINT NOT NULL REFERENCES academic_tracks(id) ON DELETE CASCADE,
    is_initial_choice  BOOLEAN NOT NULL DEFAULT FALSE,
    is_admin_exception BOOLEAN NOT NULL DEFAULT FALSE,
    approved_by        BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    reason             TEXT NOT NULL DEFAULT '',
    changed_at         TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_user_track_changes_user_month ON user_track_changes (user_id, changed_at DESC);

-- 5. LOT 9 : Queue asynchrone PostgreSQL (idempotence, leases, retry, DLQ, 4 barrières permissions)
CREATE TABLE IF NOT EXISTS async_jobs (
    id                       BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    user_id                  BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    idempotency_key          VARCHAR(80) NOT NULL,
    job_type                 VARCHAR(40) NOT NULL,
    status                   VARCHAR(24) NOT NULL CHECK (status IN ('pending', 'running', 'completed', 'failed', 'cancelled', 'uncertain_timeout')),
    priority                 INT NOT NULL DEFAULT 5,
    payload_json             JSONB NOT NULL DEFAULT '{}'::jsonb,
    referenced_doc_ids       JSONB NOT NULL DEFAULT '[]'::jsonb,
    progress_pct             INT NOT NULL DEFAULT 0,
    current_step             VARCHAR(160) NOT NULL DEFAULT '',
    intermediate_result_json JSONB NULL,
    attempts                 INT NOT NULL DEFAULT 0,
    max_attempts             INT NOT NULL DEFAULT 3,
    lease_owner              VARCHAR(80) NULL,
    lease_expires_at         TIMESTAMPTZ NULL,
    next_run_at              TIMESTAMPTZ NULL,
    cancel_requested_at      TIMESTAMPTZ NULL,
    last_error               TEXT NULL,
    started_at               TIMESTAMPTZ NULL,
    completed_at             TIMESTAMPTZ NULL,
    created_at               TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at               TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (user_id, idempotency_key)
);
CREATE INDEX IF NOT EXISTS idx_async_jobs_claim ON async_jobs (status, next_run_at, priority DESC, created_at ASC);
CREATE INDEX IF NOT EXISTS idx_async_jobs_user ON async_jobs (user_id, created_at DESC);

CREATE TABLE IF NOT EXISTS async_job_attempts (
    id             BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    job_id         BIGINT NOT NULL REFERENCES async_jobs(id) ON DELETE CASCADE,
    attempt_number INT NOT NULL,
    worker_id      VARCHAR(80) NOT NULL,
    status         VARCHAR(24) NOT NULL,
    started_at     TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finished_at    TIMESTAMPTZ NULL
);

CREATE TABLE IF NOT EXISTS async_job_results (
    job_id          BIGINT PRIMARY KEY REFERENCES async_jobs(id) ON DELETE CASCADE,
    user_id         BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    result_markdown TEXT NOT NULL,
    citations_json  JSONB NOT NULL DEFAULT '[]'::jsonb,
    meta_json       JSONB NOT NULL DEFAULT '{}'::jsonb,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS async_job_dlq (
    id            BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    job_id        BIGINT NOT NULL REFERENCES async_jobs(id) ON DELETE CASCADE,
    user_id       BIGINT NOT NULL,
    job_type      VARCHAR(40) NOT NULL,
    payload_json  JSONB NOT NULL DEFAULT '{}'::jsonb,
    error_code    VARCHAR(60) NOT NULL,
    error_message TEXT NOT NULL,
    attempts      INT NOT NULL DEFAULT 0,
    created_at    TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- 6. LOT 10 : Mémoire opérationnelle structurée (isolée par conversation + utilisateur)
CREATE TABLE IF NOT EXISTS conversation_operational_memory (
    conversation_id VARCHAR(36) PRIMARY KEY REFERENCES conversations(id) ON DELETE CASCADE,
    user_id         BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    state_json      JSONB NOT NULL DEFAULT '{}'::jsonb,
    updated_at      TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);


-- 7. Plugins natifs Sekou AI (gouvernance globale Super Admin)
CREATE TABLE IF NOT EXISTS plugin_settings (
    plugin_id        VARCHAR(60) PRIMARY KEY,
    globally_enabled BOOLEAN NOT NULL DEFAULT TRUE,
    updated_by       BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    updated_at       TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- Clés étrangères additives sur les métadonnées académiques (M-04)
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_users_track') THEN
        UPDATE users SET track_id = NULL WHERE track_id IS NOT NULL AND track_id NOT IN (SELECT id FROM academic_tracks);
        ALTER TABLE users ADD CONSTRAINT fk_users_track FOREIGN KEY (track_id) REFERENCES academic_tracks(id) ON DELETE SET NULL;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_knowledge_docs_track') THEN
        UPDATE knowledge_documents SET track_id = NULL WHERE track_id IS NOT NULL AND track_id NOT IN (SELECT id FROM academic_tracks);
        ALTER TABLE knowledge_documents ADD CONSTRAINT fk_knowledge_docs_track FOREIGN KEY (track_id) REFERENCES academic_tracks(id) ON DELETE SET NULL;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_knowledge_docs_year') THEN
        UPDATE knowledge_documents SET academic_year_id = NULL WHERE academic_year_id IS NOT NULL AND academic_year_id NOT IN (SELECT id FROM academic_years);
        ALTER TABLE knowledge_documents ADD CONSTRAINT fk_knowledge_docs_year FOREIGN KEY (academic_year_id) REFERENCES academic_years(id) ON DELETE SET NULL;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_knowledge_docs_semester') THEN
        UPDATE knowledge_documents SET semester_id = NULL WHERE semester_id IS NOT NULL AND semester_id NOT IN (SELECT id FROM academic_semesters);
        ALTER TABLE knowledge_documents ADD CONSTRAINT fk_knowledge_docs_semester FOREIGN KEY (semester_id) REFERENCES academic_semesters(id) ON DELETE SET NULL;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_knowledge_docs_subject') THEN
        UPDATE knowledge_documents SET subject_id = NULL WHERE subject_id IS NOT NULL AND subject_id NOT IN (SELECT id FROM academic_subjects);
        ALTER TABLE knowledge_documents ADD CONSTRAINT fk_knowledge_docs_subject FOREIGN KEY (subject_id) REFERENCES academic_subjects(id) ON DELETE SET NULL;
    END IF;
END $$;
