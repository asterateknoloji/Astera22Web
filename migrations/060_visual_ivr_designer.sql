BEGIN;

CREATE TABLE IF NOT EXISTS ivr_projects (
    project_id BIGSERIAL PRIMARY KEY,
    dept_id VARCHAR(64) NOT NULL REFERENCES astera_tenants(dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    project_name VARCHAR(160) NOT NULL,
    project_slug VARCHAR(80) NOT NULL,
    archived_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    created_by VARCHAR(120) NOT NULL DEFAULT '',
    updated_by VARCHAR(120) NOT NULL DEFAULT '',
    CHECK (btrim(project_name) <> ''),
    CHECK (project_slug ~ '^[a-z0-9][a-z0-9-]{0,79}$'),
    UNIQUE (project_id, dept_id),
    UNIQUE (dept_id, project_slug)
);

CREATE INDEX IF NOT EXISTS ivr_projects_dept_updated_idx
    ON ivr_projects (dept_id, updated_at DESC, project_id DESC);

CREATE TABLE IF NOT EXISTS ivr_versions (
    version_id BIGSERIAL PRIMARY KEY,
    dept_id VARCHAR(64) NOT NULL,
    project_id BIGINT NOT NULL,
    version_number INTEGER NOT NULL CHECK (version_number > 0),
    version_status VARCHAR(16) NOT NULL DEFAULT 'draft'
        CHECK (version_status IN ('draft', 'published')),
    based_on_version_id BIGINT,
    title VARCHAR(160) NOT NULL DEFAULT '',
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    created_by VARCHAR(120) NOT NULL DEFAULT '',
    published_at TIMESTAMPTZ,
    published_by VARCHAR(120) NOT NULL DEFAULT '',
    CHECK (
        (version_status = 'draft' AND published_at IS NULL)
        OR (version_status = 'published' AND published_at IS NOT NULL)
    ),
    UNIQUE (version_id, dept_id),
    UNIQUE (project_id, version_number),
    FOREIGN KEY (project_id, dept_id)
        REFERENCES ivr_projects(project_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (based_on_version_id, dept_id)
        REFERENCES ivr_versions(version_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS ivr_versions_dept_project_idx
    ON ivr_versions (dept_id, project_id, version_number DESC);

CREATE TABLE IF NOT EXISTS ivr_nodes (
    node_id BIGSERIAL PRIMARY KEY,
    dept_id VARCHAR(64) NOT NULL,
    version_id BIGINT NOT NULL,
    node_key VARCHAR(64) NOT NULL,
    node_type VARCHAR(16) NOT NULL
        CHECK (node_type IN ('start', 'audio', 'dtmf', 'route', 'hangup')),
    node_label VARCHAR(160) NOT NULL DEFAULT '',
    position_x NUMERIC(12,3) NOT NULL DEFAULT 0,
    position_y NUMERIC(12,3) NOT NULL DEFAULT 0,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    CHECK (node_key ~ '^[A-Za-z0-9_-]{1,64}$'),
    UNIQUE (node_id, dept_id),
    UNIQUE (version_id, node_key),
    UNIQUE (version_id, node_id),
    FOREIGN KEY (version_id, dept_id)
        REFERENCES ivr_versions(version_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS ivr_nodes_dept_version_idx
    ON ivr_nodes (dept_id, version_id, node_key);

CREATE TABLE IF NOT EXISTS ivr_edges (
    edge_id BIGSERIAL PRIMARY KEY,
    dept_id VARCHAR(64) NOT NULL,
    version_id BIGINT NOT NULL,
    edge_key VARCHAR(64) NOT NULL,
    source_node_id BIGINT NOT NULL,
    target_node_id BIGINT NOT NULL,
    source_port VARCHAR(32) NOT NULL DEFAULT 'out',
    target_port VARCHAR(32) NOT NULL DEFAULT 'in',
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    CHECK (edge_key ~ '^[A-Za-z0-9_-]{1,64}$'),
    CHECK (source_port ~ '^[A-Za-z0-9_*#-]{1,32}$'),
    CHECK (target_port = 'in'),
    UNIQUE (version_id, edge_key),
    FOREIGN KEY (version_id, source_node_id)
        REFERENCES ivr_nodes(version_id, node_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (source_node_id, dept_id)
        REFERENCES ivr_nodes(node_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (version_id, target_node_id)
        REFERENCES ivr_nodes(version_id, node_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (target_node_id, dept_id)
        REFERENCES ivr_nodes(node_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (version_id, dept_id)
        REFERENCES ivr_versions(version_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS ivr_edges_dept_version_idx
    ON ivr_edges (dept_id, version_id, source_node_id, source_port);

CREATE TABLE IF NOT EXISTS ivr_node_audio (
    node_id BIGINT PRIMARY KEY,
    dept_id VARCHAR(64) NOT NULL,
    version_id BIGINT NOT NULL,
    audio_ref VARCHAR(512) NOT NULL,
    interruptible BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    CHECK (btrim(audio_ref) <> ''),
    FOREIGN KEY (version_id, node_id)
        REFERENCES ivr_nodes(version_id, node_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (node_id, dept_id)
        REFERENCES ivr_nodes(node_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (version_id, dept_id)
        REFERENCES ivr_versions(version_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS ivr_node_audio_dept_version_idx
    ON ivr_node_audio (dept_id, version_id, node_id);

CREATE TABLE IF NOT EXISTS ivr_node_dtmf_menus (
    node_id BIGINT PRIMARY KEY,
    dept_id VARCHAR(64) NOT NULL,
    version_id BIGINT NOT NULL,
    prompt_audio_ref VARCHAR(512) NOT NULL DEFAULT '',
    timeout_seconds SMALLINT NOT NULL DEFAULT 5 CHECK (timeout_seconds BETWEEN 1 AND 60),
    max_attempts SMALLINT NOT NULL DEFAULT 1 CHECK (max_attempts BETWEEN 1 AND 5),
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    FOREIGN KEY (version_id, node_id)
        REFERENCES ivr_nodes(version_id, node_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (node_id, dept_id)
        REFERENCES ivr_nodes(node_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (version_id, dept_id)
        REFERENCES ivr_versions(version_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS ivr_node_dtmf_dept_version_idx
    ON ivr_node_dtmf_menus (dept_id, version_id, node_id);

CREATE TABLE IF NOT EXISTS ivr_node_dtmf_options (
    option_id BIGSERIAL PRIMARY KEY,
    dept_id VARCHAR(64) NOT NULL,
    version_id BIGINT NOT NULL,
    node_id BIGINT NOT NULL,
    digit VARCHAR(4) NOT NULL CHECK (digit ~ '^([0-9]{1,4}|[*#])$'),
    option_label VARCHAR(120) NOT NULL DEFAULT '',
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    UNIQUE (node_id, digit),
    FOREIGN KEY (version_id, node_id)
        REFERENCES ivr_nodes(version_id, node_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (node_id, dept_id)
        REFERENCES ivr_nodes(node_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (version_id, dept_id)
        REFERENCES ivr_versions(version_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS ivr_node_dtmf_options_dept_idx
    ON ivr_node_dtmf_options (dept_id, version_id, node_id, digit);

CREATE TABLE IF NOT EXISTS ivr_node_routes (
    node_id BIGINT PRIMARY KEY,
    dept_id VARCHAR(64) NOT NULL,
    version_id BIGINT NOT NULL,
    target_type VARCHAR(16) NOT NULL CHECK (target_type IN ('extension', 'queue')),
    target_ref VARCHAR(128) NOT NULL,
    ring_seconds SMALLINT NOT NULL DEFAULT 30 CHECK (ring_seconds BETWEEN 5 AND 300),
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    CHECK (btrim(target_ref) <> ''),
    FOREIGN KEY (version_id, node_id)
        REFERENCES ivr_nodes(version_id, node_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (node_id, dept_id)
        REFERENCES ivr_nodes(node_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (version_id, dept_id)
        REFERENCES ivr_versions(version_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS ivr_node_routes_dept_target_idx
    ON ivr_node_routes (dept_id, target_type, target_ref, version_id);

CREATE OR REPLACE FUNCTION astera_ivr_guard_immutable_version()
RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'IVR version content is immutable; create a new version';
END;
$$;

CREATE OR REPLACE FUNCTION astera_ivr_guard_version_update()
RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'IVR versions are immutable; create a new version';
END;
$$;

DROP TRIGGER IF EXISTS ivr_versions_immutable_guard ON ivr_versions;
CREATE TRIGGER ivr_versions_immutable_guard
BEFORE UPDATE OR DELETE ON ivr_versions
FOR EACH ROW EXECUTE FUNCTION astera_ivr_guard_version_update();

DO $$
DECLARE
    table_name TEXT;
BEGIN
    FOREACH table_name IN ARRAY ARRAY[
        'ivr_nodes', 'ivr_edges', 'ivr_node_audio', 'ivr_node_dtmf_menus',
        'ivr_node_dtmf_options', 'ivr_node_routes'
    ] LOOP
        EXECUTE format('DROP TRIGGER IF EXISTS %I ON %I', table_name || '_immutable_guard', table_name);
        EXECUTE format(
            'CREATE TRIGGER %I BEFORE UPDATE OR DELETE ON %I '
            'FOR EACH ROW EXECUTE FUNCTION astera_ivr_guard_immutable_version()',
            table_name || '_immutable_guard', table_name
        );
    END LOOP;
END;
$$;

GRANT SELECT, INSERT, UPDATE, DELETE ON
    ivr_projects, ivr_versions, ivr_nodes, ivr_edges, ivr_node_audio,
    ivr_node_dtmf_menus, ivr_node_dtmf_options, ivr_node_routes
    TO asterisk, "astera-panel";
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO asterisk, "astera-panel";

INSERT INTO astera_schema_migrations (version)
VALUES ('060_visual_ivr_designer')
ON CONFLICT (version) DO NOTHING;

COMMIT;
