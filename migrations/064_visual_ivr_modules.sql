BEGIN;

CREATE TABLE IF NOT EXISTS ivr_variable_definitions (
    definition_id BIGSERIAL PRIMARY KEY,
    dept_id VARCHAR(64) NOT NULL,
    project_id BIGINT NOT NULL,
    version_id BIGINT NOT NULL,
    definition_key VARCHAR(64) NOT NULL,
    variable_name VARCHAR(64) NOT NULL,
    value_type VARCHAR(16) NOT NULL
        CHECK (value_type IN ('string', 'number', 'boolean')),
    default_kind VARCHAR(16) NOT NULL DEFAULT 'literal'
        CHECK (default_kind IN ('literal', 'env_secret', 'runtime')),
    default_value VARCHAR(1024),
    description VARCHAR(500) NOT NULL DEFAULT '',
    variable_scope VARCHAR(16) NOT NULL DEFAULT 'channel'
        CHECK (variable_scope IN ('channel', 'local')),
    inheritance VARCHAR(16) NOT NULL DEFAULT 'none'
        CHECK (inheritance IN ('none', 'single', 'recursive')),
    sensitive BOOLEAN NOT NULL DEFAULT FALSE,
    sort_order INTEGER NOT NULL DEFAULT 0 CHECK (sort_order >= 0),
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    CHECK (definition_key ~ '^[A-Za-z][A-Za-z0-9_-]{0,63}$'),
    CHECK (variable_name ~ '^[A-Za-z][A-Za-z0-9_]{0,63}$'),
    CHECK (variable_scope = 'channel' OR inheritance = 'none'),
    CHECK (
        (default_kind = 'literal' AND default_value IS NOT NULL AND sensitive = FALSE)
        OR (default_kind = 'env_secret' AND default_value ~ '^[A-Z][A-Z0-9_]{0,127}$' AND sensitive = TRUE)
        OR (default_kind = 'runtime' AND default_value IS NULL)
    ),
    UNIQUE (definition_id, dept_id),
    UNIQUE (version_id, definition_key),
    UNIQUE (version_id, variable_name),
    FOREIGN KEY (project_id, dept_id)
        REFERENCES ivr_projects(project_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (version_id, dept_id)
        REFERENCES ivr_versions(version_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS ivr_variable_definitions_dept_project_version_idx
    ON ivr_variable_definitions (dept_id, project_id, version_id, sort_order, definition_id);

ALTER TABLE ivr_node_variable_sets ADD COLUMN IF NOT EXISTS definition_id BIGINT;
DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint
        WHERE conname = 'ivr_node_variable_sets_definition_tenant_fk'
    ) THEN
        ALTER TABLE ivr_node_variable_sets
            ADD CONSTRAINT ivr_node_variable_sets_definition_tenant_fk
            FOREIGN KEY (definition_id, dept_id)
            REFERENCES ivr_variable_definitions(definition_id, dept_id)
            ON UPDATE CASCADE ON DELETE RESTRICT;
    END IF;
END;
$$;
CREATE INDEX IF NOT EXISTS ivr_node_variable_sets_dept_definition_idx
    ON ivr_node_variable_sets (dept_id, version_id, definition_id);

ALTER TABLE ivr_node_http_outputs ADD COLUMN IF NOT EXISTS definition_id BIGINT;
DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint
        WHERE conname = 'ivr_node_http_outputs_definition_tenant_fk'
    ) THEN
        ALTER TABLE ivr_node_http_outputs
            ADD CONSTRAINT ivr_node_http_outputs_definition_tenant_fk
            FOREIGN KEY (definition_id, dept_id)
            REFERENCES ivr_variable_definitions(definition_id, dept_id)
            ON UPDATE CASCADE ON DELETE RESTRICT;
    END IF;
END;
$$;
CREATE INDEX IF NOT EXISTS ivr_node_http_outputs_dept_definition_idx
    ON ivr_node_http_outputs (dept_id, version_id, definition_id);

ALTER TABLE ivr_node_routes
    DROP CONSTRAINT IF EXISTS ivr_node_routes_target_type_check;
ALTER TABLE ivr_node_routes
    ADD CONSTRAINT ivr_node_routes_target_type_check
    CHECK (target_type IN (
        'extension', 'queue', 'ringgroup', 'ivr', 'time', 'announcement',
        'conference', 'flow', 'disa', 'paging', 'custom', 'hangup'
    ));

DROP TRIGGER IF EXISTS ivr_variable_definitions_immutable_guard ON ivr_variable_definitions;
CREATE TRIGGER ivr_variable_definitions_immutable_guard
BEFORE UPDATE OR DELETE ON ivr_variable_definitions
FOR EACH ROW EXECUTE FUNCTION astera_ivr_guard_immutable_version();

GRANT SELECT, INSERT, UPDATE, DELETE ON ivr_variable_definitions
    TO asterisk, "astera-panel";
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO asterisk, "astera-panel";

INSERT INTO astera_schema_migrations (version)
VALUES ('064_visual_ivr_modules')
ON CONFLICT (version) DO NOTHING;

COMMIT;
