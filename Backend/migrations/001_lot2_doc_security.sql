-- Migration additive idempotente Lot 2 : Sécurité documentaire & Soft-Delete
-- Sûre pour exécution multiple, compatible rollback (contrainte unidirectionnelle), zéro élargissement silencieux.

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = current_schema()
          AND table_name = 'knowledge_documents'
          AND column_name = 'visibility_scope'
    ) THEN
        ALTER TABLE knowledge_documents
            ADD COLUMN visibility_scope VARCHAR(20) NOT NULL DEFAULT 'promotion';

        -- Backfill unique à la création de la colonne (sans élargir un éventuel ('ESP', level <> 'Tous'))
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
          AND table_name = 'knowledge_documents'
          AND column_name = 'deleted_at'
    ) THEN
        ALTER TABLE knowledge_documents ADD COLUMN deleted_at TIMESTAMPTZ NULL;
        UPDATE knowledge_documents
        SET deleted_at = COALESCE(updated_at, CURRENT_TIMESTAMP)
        WHERE is_active = FALSE AND deleted_at IS NULL;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = current_schema()
          AND table_name = 'knowledge_documents'
          AND column_name = 'deleted_by'
    ) THEN
        ALTER TABLE knowledge_documents
            ADD COLUMN deleted_by BIGINT NULL REFERENCES users(id) ON DELETE SET NULL;
    END IF;
END $$;

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'chk_knowledge_docs_visibility_scope') THEN
        ALTER TABLE knowledge_documents
            ADD CONSTRAINT chk_knowledge_docs_visibility_scope
            CHECK (visibility_scope IN ('promotion', 'department', 'esp'));
    END IF;
    -- Contrainte unidirectionnelle compatible rollback : si deleted_at est défini, is_active DOIT être FALSE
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
