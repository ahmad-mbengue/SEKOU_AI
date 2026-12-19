CREATE TABLE IF NOT EXISTS users (
    id            BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    name          VARCHAR(100) NOT NULL,
    email         VARCHAR(255) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role          VARCHAR(20) NOT NULL DEFAULT 'student',
    department    VARCHAR(80) NOT NULL DEFAULT 'Genie Informatique',
    level         VARCHAR(20) NOT NULL DEFAULT '2A',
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
                WHERE table_name = 'users' AND column_name = 'level') THEN
        ALTER TABLE users ADD COLUMN level VARCHAR(20) NOT NULL DEFAULT '2A';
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
