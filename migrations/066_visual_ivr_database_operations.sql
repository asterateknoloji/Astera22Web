BEGIN;

CREATE TABLE IF NOT EXISTS ivr_db_connections (
    connection_id BIGSERIAL PRIMARY KEY,
    dept_id VARCHAR(64) NOT NULL REFERENCES astera_tenants(dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    connection_key VARCHAR(64) NOT NULL,
    display_name VARCHAR(160) NOT NULL,
    driver VARCHAR(16) NOT NULL CHECK (driver IN ('pgsql', 'mysql')),
    host VARCHAR(253) NOT NULL,
    port INTEGER NOT NULL CHECK (port BETWEEN 1 AND 65535),
    database_name VARCHAR(128) NOT NULL,
    schema_name VARCHAR(128),
    read_only BOOLEAN NOT NULL DEFAULT TRUE,
    tls_mode VARCHAR(16) NOT NULL DEFAULT 'require'
        CHECK (tls_mode IN ('disable', 'prefer', 'require', 'verify_ca', 'verify_full')),
    tls_ca_provider_ref VARCHAR(255),
    username_provider_ref VARCHAR(255) NOT NULL,
    password_provider_ref VARCHAR(255) NOT NULL,
    allow_private BOOLEAN NOT NULL DEFAULT FALSE,
    enabled BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    CHECK (connection_key ~ '^[A-Za-z][A-Za-z0-9_-]{0,63}$'),
    CHECK (host ~ '^[A-Za-z0-9.-]{1,253}$'),
    CHECK (database_name ~ '^[A-Za-z0-9_.-]{1,128}$'),
    CHECK (schema_name IS NULL OR schema_name ~ '^[A-Za-z_][A-Za-z0-9_]{0,127}$'),
    CHECK (username_provider_ref ~ '^env:ASTERA_IVR_DB_[A-Z0-9_]{1,96}_USER$'),
    CHECK (password_provider_ref ~ '^env:ASTERA_IVR_DB_[A-Z0-9_]{1,96}_PASSWORD$'),
    CHECK (tls_ca_provider_ref IS NULL
        OR tls_ca_provider_ref ~ '^env:ASTERA_IVR_DB_[A-Z0-9_]{1,96}_TLS_CA$'),
    UNIQUE (connection_id, dept_id),
    UNIQUE (dept_id, connection_key)
);

CREATE INDEX IF NOT EXISTS ivr_db_connections_dept_enabled_idx
    ON ivr_db_connections (dept_id, enabled, connection_key);

CREATE TABLE IF NOT EXISTS ivr_db_operations (
    operation_id BIGSERIAL PRIMARY KEY,
    dept_id VARCHAR(64) NOT NULL,
    connection_id BIGINT NOT NULL,
    operation_key VARCHAR(64) NOT NULL,
    display_name VARCHAR(160) NOT NULL,
    revision INTEGER NOT NULL DEFAULT 1 CHECK (revision > 0),
    operation_kind VARCHAR(16) NOT NULL CHECK (operation_kind IN ('select_one', 'select_value')),
    sql_statement TEXT NOT NULL,
    timeout_ms INTEGER NOT NULL DEFAULT 3000 CHECK (timeout_ms BETWEEN 100 AND 30000),
    max_rows SMALLINT NOT NULL DEFAULT 1 CHECK (max_rows = 1),
    max_output_bytes INTEGER NOT NULL DEFAULT 4096 CHECK (max_output_bytes BETWEEN 1 AND 65536),
    enabled BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    created_by VARCHAR(120) NOT NULL DEFAULT '',
    CHECK (operation_key ~ '^[A-Za-z][A-Za-z0-9_-]{0,63}$'),
    CHECK (length(sql_statement) BETWEEN 8 AND 65535),
    UNIQUE (operation_id, dept_id),
    UNIQUE (dept_id, operation_key, revision),
    FOREIGN KEY (connection_id, dept_id)
        REFERENCES ivr_db_connections(connection_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
);

CREATE UNIQUE INDEX IF NOT EXISTS ivr_db_operations_one_enabled_revision_uidx
    ON ivr_db_operations (dept_id, operation_key) WHERE enabled;
CREATE INDEX IF NOT EXISTS ivr_db_operations_dept_connection_idx
    ON ivr_db_operations (dept_id, connection_id, enabled, operation_key, revision DESC);

CREATE TABLE IF NOT EXISTS ivr_db_operation_parameters (
    operation_parameter_id BIGSERIAL PRIMARY KEY,
    operation_id BIGINT NOT NULL,
    dept_id VARCHAR(64) NOT NULL,
    parameter_index SMALLINT NOT NULL CHECK (parameter_index BETWEEN 0 AND 63),
    parameter_name VARCHAR(64) NOT NULL,
    value_type VARCHAR(16) NOT NULL CHECK (value_type IN ('string', 'integer', 'number', 'boolean')),
    required BOOLEAN NOT NULL DEFAULT TRUE,
    max_length INTEGER NOT NULL DEFAULT 1024 CHECK (max_length BETWEEN 1 AND 4096),
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    CHECK (parameter_name ~ '^[A-Za-z][A-Za-z0-9_]{0,63}$'),
    UNIQUE (operation_parameter_id, dept_id),
    UNIQUE (operation_id, parameter_index),
    UNIQUE (operation_id, parameter_name),
    FOREIGN KEY (operation_id, dept_id)
        REFERENCES ivr_db_operations(operation_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS ivr_db_operation_parameters_dept_operation_idx
    ON ivr_db_operation_parameters (dept_id, operation_id, parameter_index);

CREATE TABLE IF NOT EXISTS ivr_db_operation_outputs (
    operation_output_id BIGSERIAL PRIMARY KEY,
    operation_id BIGINT NOT NULL,
    dept_id VARCHAR(64) NOT NULL,
    output_index SMALLINT NOT NULL CHECK (output_index BETWEEN 0 AND 63),
    field_name VARCHAR(64) NOT NULL,
    value_type VARCHAR(16) NOT NULL CHECK (value_type IN ('string', 'integer', 'number', 'boolean')),
    required BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    CHECK (field_name ~ '^[A-Za-z_][A-Za-z0-9_]{0,63}$'),
    UNIQUE (operation_output_id, dept_id),
    UNIQUE (operation_id, output_index),
    UNIQUE (operation_id, field_name),
    FOREIGN KEY (operation_id, dept_id)
        REFERENCES ivr_db_operations(operation_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS ivr_db_operation_outputs_dept_operation_idx
    ON ivr_db_operation_outputs (dept_id, operation_id, output_index);

CREATE TABLE IF NOT EXISTS ivr_node_db_operations (
    node_id BIGINT PRIMARY KEY,
    dept_id VARCHAR(64) NOT NULL,
    version_id BIGINT NOT NULL,
    context_id BIGINT NOT NULL,
    operation_id BIGINT NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    UNIQUE (node_id, dept_id),
    UNIQUE (version_id, node_id),
    FOREIGN KEY (version_id, context_id, node_id)
        REFERENCES ivr_nodes(version_id, context_id, node_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (node_id, dept_id)
        REFERENCES ivr_nodes(node_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (operation_id, dept_id)
        REFERENCES ivr_db_operations(operation_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS ivr_node_db_operations_dept_operation_idx
    ON ivr_node_db_operations (dept_id, version_id, operation_id, node_id);

CREATE TABLE IF NOT EXISTS ivr_node_db_parameters (
    node_parameter_id BIGSERIAL PRIMARY KEY,
    node_id BIGINT NOT NULL,
    dept_id VARCHAR(64) NOT NULL,
    version_id BIGINT NOT NULL,
    operation_parameter_id BIGINT NOT NULL,
    source_type VARCHAR(16) NOT NULL CHECK (source_type IN ('variable', 'literal', 'secret_ref')),
    variable_name VARCHAR(64),
    literal_value VARCHAR(4096),
    secret_provider_ref VARCHAR(255),
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    CHECK (
        (source_type='variable' AND variable_name IS NOT NULL
            AND literal_value IS NULL AND secret_provider_ref IS NULL)
        OR (source_type='literal' AND variable_name IS NULL
            AND literal_value IS NOT NULL AND secret_provider_ref IS NULL)
        OR (source_type='secret_ref' AND variable_name IS NULL
            AND literal_value IS NULL
            AND secret_provider_ref ~ '^env:ASTERA_IVR_DB_[A-Z0-9_]{1,96}$')
    ),
    CHECK (variable_name IS NULL OR variable_name ~ '^[A-Za-z][A-Za-z0-9_]{0,63}$'),
    UNIQUE (node_id, operation_parameter_id),
    FOREIGN KEY (node_id, dept_id)
        REFERENCES ivr_node_db_operations(node_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (version_id, node_id)
        REFERENCES ivr_node_db_operations(version_id, node_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (operation_parameter_id, dept_id)
        REFERENCES ivr_db_operation_parameters(operation_parameter_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS ivr_node_db_parameters_dept_node_idx
    ON ivr_node_db_parameters (dept_id, version_id, node_id, operation_parameter_id);

CREATE TABLE IF NOT EXISTS ivr_node_db_outputs (
    node_output_id BIGSERIAL PRIMARY KEY,
    node_id BIGINT NOT NULL,
    dept_id VARCHAR(64) NOT NULL,
    version_id BIGINT NOT NULL,
    operation_output_id BIGINT NOT NULL,
    definition_id BIGINT NOT NULL,
    variable_name VARCHAR(64) NOT NULL,
    variable_scope VARCHAR(16) NOT NULL CHECK (variable_scope IN ('channel', 'local')),
    inheritance VARCHAR(16) NOT NULL DEFAULT 'none'
        CHECK (inheritance IN ('none', 'single', 'recursive')),
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    CHECK (variable_name ~ '^[A-Za-z][A-Za-z0-9_]{0,63}$'),
    CHECK (variable_scope='channel' OR inheritance='none'),
    UNIQUE (node_id, operation_output_id),
    FOREIGN KEY (node_id, dept_id)
        REFERENCES ivr_node_db_operations(node_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (version_id, node_id)
        REFERENCES ivr_node_db_operations(version_id, node_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (operation_output_id, dept_id)
        REFERENCES ivr_db_operation_outputs(operation_output_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (definition_id, dept_id)
        REFERENCES ivr_variable_definitions(definition_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS ivr_node_db_outputs_dept_node_idx
    ON ivr_node_db_outputs (dept_id, version_id, node_id, operation_output_id);

ALTER TABLE ivr_nodes DROP CONSTRAINT IF EXISTS ivr_nodes_node_type_check;
ALTER TABLE ivr_nodes ADD CONSTRAINT ivr_nodes_node_type_check
    CHECK (node_type IN (
        'start', 'audio', 'dtmf', 'route', 'hangup',
        'goto_context', 'gosub_context', 'return', 'set_variable',
        'http_request', 'time_condition', 'read_dtmf', 'db_query'
    ));

DO $$
DECLARE table_name TEXT;
BEGIN
    FOREACH table_name IN ARRAY ARRAY[
        'ivr_db_operation_parameters', 'ivr_db_operation_outputs',
        'ivr_node_db_operations', 'ivr_node_db_parameters', 'ivr_node_db_outputs'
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
    ivr_db_connections, ivr_db_operations, ivr_db_operation_parameters,
    ivr_db_operation_outputs, ivr_node_db_operations, ivr_node_db_parameters,
    ivr_node_db_outputs TO asterisk, "astera-panel";
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO asterisk, "astera-panel";

INSERT INTO astera_schema_migrations (version)
VALUES ('066_visual_ivr_database_operations')
ON CONFLICT (version) DO NOTHING;

COMMIT;
