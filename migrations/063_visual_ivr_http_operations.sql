BEGIN;

CREATE TABLE IF NOT EXISTS ivr_http_endpoints (
    endpoint_id BIGSERIAL PRIMARY KEY,
    dept_id VARCHAR(64) NOT NULL REFERENCES astera_tenants(dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    endpoint_key VARCHAR(64) NOT NULL,
    display_name VARCHAR(160) NOT NULL,
    scheme VARCHAR(8) NOT NULL CHECK (scheme IN ('http', 'https')),
    host VARCHAR(253) NOT NULL,
    port INTEGER NOT NULL CHECK (port BETWEEN 1 AND 65535),
    base_path VARCHAR(512) NOT NULL DEFAULT '',
    allow_private BOOLEAN NOT NULL DEFAULT FALSE,
    enabled BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    CHECK (endpoint_key ~ '^[A-Za-z][A-Za-z0-9_-]{0,63}$'),
    CHECK (host ~ '^[A-Za-z0-9.-]{1,253}$'),
    CHECK (base_path = '' OR base_path ~ '^/[A-Za-z0-9._~!$&''*+;=:@%/-]*$'),
    UNIQUE (endpoint_id, dept_id),
    UNIQUE (dept_id, endpoint_key)
);

CREATE INDEX IF NOT EXISTS ivr_http_endpoints_dept_enabled_idx
    ON ivr_http_endpoints (dept_id, enabled, endpoint_key);

CREATE TABLE IF NOT EXISTS ivr_http_secret_refs (
    secret_ref_id BIGSERIAL PRIMARY KEY,
    dept_id VARCHAR(64) NOT NULL REFERENCES astera_tenants(dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    secret_key VARCHAR(64) NOT NULL,
    display_name VARCHAR(160) NOT NULL,
    provider_ref VARCHAR(255) NOT NULL,
    enabled BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    CHECK (secret_key ~ '^[A-Za-z][A-Za-z0-9_-]{0,63}$'),
    CHECK (btrim(provider_ref) <> ''),
    UNIQUE (secret_ref_id, dept_id),
    UNIQUE (dept_id, secret_key)
);

CREATE INDEX IF NOT EXISTS ivr_http_secret_refs_dept_enabled_idx
    ON ivr_http_secret_refs (dept_id, enabled, secret_key);

CREATE TABLE IF NOT EXISTS ivr_node_http_operations (
    node_id BIGINT PRIMARY KEY,
    dept_id VARCHAR(64) NOT NULL,
    version_id BIGINT NOT NULL,
    context_id BIGINT NOT NULL,
    endpoint_id BIGINT NOT NULL,
    http_method VARCHAR(8) NOT NULL CHECK (http_method IN ('GET', 'POST', 'PUT', 'PATCH')),
    request_path VARCHAR(512) NOT NULL,
    request_mode VARCHAR(16) NOT NULL CHECK (request_mode IN ('query', 'json')),
    timeout_ms INTEGER NOT NULL DEFAULT 5000 CHECK (timeout_ms BETWEEN 100 AND 30000),
    max_response_bytes INTEGER NOT NULL DEFAULT 65536
        CHECK (max_response_bytes BETWEEN 1 AND 1048576),
    expected_response_type VARCHAR(16) NOT NULL
        CHECK (expected_response_type IN ('string', 'number', 'boolean', 'json')),
    redirect_limit SMALLINT NOT NULL DEFAULT 0 CHECK (redirect_limit BETWEEN 0 AND 3),
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    CHECK (request_path ~ '^/[A-Za-z0-9._~!$&''*+;=:@%/-]+$'),
    UNIQUE (node_id, dept_id),
    UNIQUE (version_id, node_id),
    FOREIGN KEY (version_id, context_id, node_id)
        REFERENCES ivr_nodes(version_id, context_id, node_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (node_id, dept_id)
        REFERENCES ivr_nodes(node_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (endpoint_id, dept_id)
        REFERENCES ivr_http_endpoints(endpoint_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS ivr_node_http_operations_dept_endpoint_idx
    ON ivr_node_http_operations (dept_id, version_id, endpoint_id, node_id);

CREATE TABLE IF NOT EXISTS ivr_node_http_parameters (
    parameter_id BIGSERIAL PRIMARY KEY,
    node_id BIGINT NOT NULL,
    dept_id VARCHAR(64) NOT NULL,
    version_id BIGINT NOT NULL,
    parameter_index SMALLINT NOT NULL CHECK (parameter_index BETWEEN 0 AND 63),
    parameter_name VARCHAR(64) NOT NULL,
    source_type VARCHAR(16) NOT NULL
        CHECK (source_type IN ('variable', 'literal', 'secret_ref')),
    variable_name VARCHAR(64),
    literal_value VARCHAR(1024),
    secret_ref_id BIGINT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    CHECK (parameter_name ~ '^[A-Za-z][A-Za-z0-9_.-]{0,63}$'),
    CHECK (
        (source_type = 'variable'
            AND variable_name IS NOT NULL AND literal_value IS NULL AND secret_ref_id IS NULL)
        OR (source_type = 'literal'
            AND variable_name IS NULL AND literal_value IS NOT NULL AND secret_ref_id IS NULL)
        OR (source_type = 'secret_ref'
            AND variable_name IS NULL AND literal_value IS NULL AND secret_ref_id IS NOT NULL)
    ),
    CHECK (variable_name IS NULL OR variable_name ~ '^[A-Za-z][A-Za-z0-9_]{0,63}$'),
    UNIQUE (node_id, parameter_index),
    UNIQUE (node_id, parameter_name),
    FOREIGN KEY (node_id, dept_id)
        REFERENCES ivr_node_http_operations(node_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (version_id, node_id)
        REFERENCES ivr_node_http_operations(version_id, node_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (secret_ref_id, dept_id)
        REFERENCES ivr_http_secret_refs(secret_ref_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS ivr_node_http_parameters_dept_node_idx
    ON ivr_node_http_parameters (dept_id, version_id, node_id, parameter_index);

CREATE TABLE IF NOT EXISTS ivr_node_http_outputs (
    node_id BIGINT PRIMARY KEY,
    dept_id VARCHAR(64) NOT NULL,
    version_id BIGINT NOT NULL,
    variable_name VARCHAR(64) NOT NULL,
    variable_scope VARCHAR(16) NOT NULL CHECK (variable_scope IN ('channel', 'local')),
    inheritance VARCHAR(16) NOT NULL DEFAULT 'none'
        CHECK (inheritance IN ('none', 'single', 'recursive')),
    value_type VARCHAR(16) NOT NULL
        CHECK (value_type IN ('string', 'number', 'boolean', 'json')),
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    CHECK (variable_name ~ '^[A-Za-z][A-Za-z0-9_]{0,63}$'),
    CHECK (variable_scope = 'channel' OR inheritance = 'none'),
    FOREIGN KEY (node_id, dept_id)
        REFERENCES ivr_node_http_operations(node_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (version_id, node_id)
        REFERENCES ivr_node_http_operations(version_id, node_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS ivr_node_http_outputs_dept_version_idx
    ON ivr_node_http_outputs (dept_id, version_id, node_id, variable_name);

ALTER TABLE ivr_http_endpoints
    DROP CONSTRAINT IF EXISTS ivr_http_endpoints_base_path_check;
ALTER TABLE ivr_http_endpoints
    ADD CONSTRAINT ivr_http_endpoints_base_path_check
    CHECK (base_path = '' OR base_path ~ '^/[A-Za-z0-9._~!$&''*+;=:@%/-]*$');
ALTER TABLE ivr_node_http_operations
    DROP CONSTRAINT IF EXISTS ivr_node_http_operations_request_path_check;
ALTER TABLE ivr_node_http_operations
    ADD CONSTRAINT ivr_node_http_operations_request_path_check
    CHECK (request_path ~ '^/[A-Za-z0-9._~!$&''*+;=:@%/-]+$');

ALTER TABLE ivr_nodes DROP CONSTRAINT IF EXISTS ivr_nodes_node_type_check;
ALTER TABLE ivr_nodes ADD CONSTRAINT ivr_nodes_node_type_check
    CHECK (node_type IN (
        'start', 'audio', 'dtmf', 'route', 'hangup',
        'goto_context', 'gosub_context', 'return', 'set_variable', 'http_request'
    ));

DO $$
DECLARE
    table_name TEXT;
BEGIN
    FOREACH table_name IN ARRAY ARRAY[
        'ivr_node_http_operations', 'ivr_node_http_parameters', 'ivr_node_http_outputs'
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
    ivr_http_endpoints, ivr_http_secret_refs, ivr_node_http_operations,
    ivr_node_http_parameters, ivr_node_http_outputs
    TO asterisk, "astera-panel";
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO asterisk, "astera-panel";

INSERT INTO astera_schema_migrations (version)
VALUES ('063_visual_ivr_http_operations')
ON CONFLICT (version) DO NOTHING;

COMMIT;
