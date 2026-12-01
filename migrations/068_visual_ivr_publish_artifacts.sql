BEGIN;

CREATE TABLE IF NOT EXISTS ivr_publish_records (
    publish_id BIGSERIAL PRIMARY KEY,
    dept_id VARCHAR(64) NOT NULL,
    project_id BIGINT NOT NULL,
    version_id BIGINT NOT NULL,
    target_asterisk SMALLINT NOT NULL CHECK (target_asterisk IN (13, 22)),
    target_server VARCHAR(128) NOT NULL DEFAULT 'local',
    publish_mode VARCHAR(16) NOT NULL DEFAULT 'test'
        CHECK (publish_mode IN ('test', 'production', 'rollback')),
    publish_status VARCHAR(16) NOT NULL DEFAULT 'pending'
        CHECK (publish_status IN ('pending', 'published', 'failed', 'rolled_back')),
    artifact_path VARCHAR(1024) NOT NULL DEFAULT '',
    artifact_checksum CHAR(64),
    artifact_bytes BIGINT CHECK (artifact_bytes IS NULL OR artifact_bytes >= 0),
    entry_context VARCHAR(80) NOT NULL DEFAULT '',
    context_names TEXT[] NOT NULL DEFAULT ARRAY[]::TEXT[],
    error_message VARCHAR(2000) NOT NULL DEFAULT '',
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    completed_at TIMESTAMPTZ,
    created_by VARCHAR(120) NOT NULL DEFAULT '',
    CHECK (target_server ~ '^[A-Za-z0-9_.-]{1,128}$'),
    CHECK (artifact_checksum IS NULL OR artifact_checksum ~ '^[a-f0-9]{64}$'),
    UNIQUE (publish_id, dept_id),
    FOREIGN KEY (project_id, dept_id)
        REFERENCES ivr_projects(project_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (version_id, dept_id)
        REFERENCES ivr_versions(version_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS ivr_publish_records_dept_created_idx
    ON ivr_publish_records (dept_id, created_at DESC, publish_id DESC);
CREATE INDEX IF NOT EXISTS ivr_publish_records_dept_project_idx
    ON ivr_publish_records (dept_id, project_id, version_id, created_at DESC);
CREATE INDEX IF NOT EXISTS ivr_publish_records_dept_server_status_idx
    ON ivr_publish_records (dept_id, target_server, publish_status, created_at DESC);

CREATE OR REPLACE FUNCTION astera_ivr_guard_version_update()
RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'UPDATE'
       AND OLD.version_status = 'draft'
       AND NEW.version_status = 'published'
       AND NEW.published_at IS NOT NULL
       AND btrim(NEW.published_by) <> ''
       AND (to_jsonb(NEW) - ARRAY['version_status', 'published_at', 'published_by'])
           = (to_jsonb(OLD) - ARRAY['version_status', 'published_at', 'published_by'])
    THEN
        RETURN NEW;
    END IF;
    RAISE EXCEPTION 'IVR versions are immutable; create a new version';
END;
$$;

GRANT SELECT, INSERT, UPDATE, DELETE ON ivr_publish_records
    TO asterisk, "astera-panel";
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO asterisk, "astera-panel";

INSERT INTO astera_schema_migrations (version)
VALUES ('068_visual_ivr_publish_artifacts')
ON CONFLICT (version) DO NOTHING;

COMMIT;
