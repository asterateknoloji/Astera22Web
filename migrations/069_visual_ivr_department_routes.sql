BEGIN;

ALTER TABLE ivr_publish_records
    ADD COLUMN IF NOT EXISTS route_path VARCHAR(1024) NOT NULL DEFAULT '',
    ADD COLUMN IF NOT EXISTS route_checksum CHAR(64),
    ADD COLUMN IF NOT EXISTS route_bytes BIGINT,
    ADD COLUMN IF NOT EXISTS route_entry_count INTEGER NOT NULL DEFAULT 0;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint
        WHERE conname = 'ivr_publish_records_route_checksum_check'
    ) THEN
        ALTER TABLE ivr_publish_records
            ADD CONSTRAINT ivr_publish_records_route_checksum_check
            CHECK (route_checksum IS NULL OR route_checksum ~ '^[a-f0-9]{64}$');
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint
        WHERE conname = 'ivr_publish_records_route_bytes_check'
    ) THEN
        ALTER TABLE ivr_publish_records
            ADD CONSTRAINT ivr_publish_records_route_bytes_check
            CHECK (route_bytes IS NULL OR route_bytes >= 0);
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint
        WHERE conname = 'ivr_publish_records_route_entry_count_check'
    ) THEN
        ALTER TABLE ivr_publish_records
            ADD CONSTRAINT ivr_publish_records_route_entry_count_check
            CHECK (route_entry_count >= 0);
    END IF;
END;
$$;

CREATE TABLE IF NOT EXISTS ivr_published_entries (
    route_id BIGSERIAL PRIMARY KEY,
    dept_id VARCHAR(64) NOT NULL,
    publish_id BIGINT NOT NULL,
    project_id BIGINT NOT NULL,
    version_id BIGINT NOT NULL,
    target_server VARCHAR(128) NOT NULL DEFAULT 'local',
    extension_pattern VARCHAR(128) NOT NULL,
    target_context VARCHAR(80) NOT NULL,
    target_extension VARCHAR(128) NOT NULL,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    deactivated_at TIMESTAMPTZ,
    CHECK (extension_pattern ~ '^_?[0-9XZN*#+.!\[\]-]+$'),
    CHECK (target_extension ~ '^_?[0-9XZN*#+.!\[\]-]+$'),
    CHECK (target_context ~ '^[A-Za-z0-9_.-]{1,80}$'),
    CHECK (target_server ~ '^[A-Za-z0-9_.-]{1,128}$'),
    CHECK (
        (is_active AND deactivated_at IS NULL)
        OR (NOT is_active AND deactivated_at IS NOT NULL)
    ),
    UNIQUE (route_id, dept_id),
    FOREIGN KEY (publish_id, dept_id)
        REFERENCES ivr_publish_records(publish_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (project_id, dept_id)
        REFERENCES ivr_projects(project_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (version_id, dept_id)
        REFERENCES ivr_versions(version_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
);

CREATE UNIQUE INDEX IF NOT EXISTS ivr_published_entries_active_pattern_uidx
    ON ivr_published_entries (dept_id, target_server, extension_pattern)
    WHERE is_active;
CREATE INDEX IF NOT EXISTS ivr_published_entries_dept_active_idx
    ON ivr_published_entries (dept_id, target_server, is_active, extension_pattern);
CREATE INDEX IF NOT EXISTS ivr_published_entries_dept_project_idx
    ON ivr_published_entries (dept_id, project_id, created_at DESC, route_id DESC);

GRANT SELECT, INSERT, UPDATE, DELETE ON ivr_published_entries
    TO asterisk, "astera-panel";
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO asterisk, "astera-panel";

INSERT INTO astera_schema_migrations (version)
VALUES ('069_visual_ivr_department_routes')
ON CONFLICT (version) DO NOTHING;

COMMIT;
