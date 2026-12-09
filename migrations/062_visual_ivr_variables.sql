BEGIN;

CREATE TABLE IF NOT EXISTS ivr_node_variable_sets (
    node_id BIGINT PRIMARY KEY,
    dept_id VARCHAR(64) NOT NULL,
    version_id BIGINT NOT NULL,
    context_id BIGINT NOT NULL,
    target_name VARCHAR(64) NOT NULL,
    variable_scope VARCHAR(16) NOT NULL
        CHECK (variable_scope IN ('channel', 'local')),
    inheritance VARCHAR(16) NOT NULL DEFAULT 'none'
        CHECK (inheritance IN ('none', 'single', 'recursive')),
    value_type VARCHAR(16) NOT NULL
        CHECK (value_type IN ('string', 'number', 'boolean')),
    source_type VARCHAR(24) NOT NULL
        CHECK (source_type IN (
            'literal', 'existing_variable', 'call_field', 'system_field', 'concatenate'
        )),
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    CHECK (target_name ~ '^[A-Za-z][A-Za-z0-9_]{0,63}$'),
    CHECK (variable_scope = 'channel' OR inheritance = 'none'),
    UNIQUE (node_id, dept_id),
    UNIQUE (version_id, node_id),
    FOREIGN KEY (version_id, context_id, node_id)
        REFERENCES ivr_nodes(version_id, context_id, node_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (node_id, dept_id)
        REFERENCES ivr_nodes(node_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (version_id, dept_id)
        REFERENCES ivr_versions(version_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (context_id, dept_id)
        REFERENCES ivr_contexts(context_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS ivr_node_variable_sets_dept_version_idx
    ON ivr_node_variable_sets (dept_id, version_id, context_id, target_name);

CREATE TABLE IF NOT EXISTS ivr_node_variable_operands (
    operand_id BIGSERIAL PRIMARY KEY,
    node_id BIGINT NOT NULL,
    dept_id VARCHAR(64) NOT NULL,
    version_id BIGINT NOT NULL,
    operand_index SMALLINT NOT NULL CHECK (operand_index BETWEEN 0 AND 63),
    operand_type VARCHAR(24) NOT NULL
        CHECK (operand_type IN ('literal', 'existing_variable', 'call_field', 'system_field')),
    literal_value VARCHAR(1024),
    variable_name VARCHAR(64),
    field_name VARCHAR(32),
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    UNIQUE (node_id, operand_index),
    CHECK (
        (operand_type = 'literal'
            AND literal_value IS NOT NULL AND variable_name IS NULL AND field_name IS NULL)
        OR (operand_type = 'existing_variable'
            AND literal_value IS NULL AND variable_name IS NOT NULL AND field_name IS NULL)
        OR (operand_type IN ('call_field', 'system_field')
            AND literal_value IS NULL AND variable_name IS NULL AND field_name IS NOT NULL)
    ),
    CHECK (variable_name IS NULL OR variable_name ~ '^[A-Za-z][A-Za-z0-9_]{0,63}$'),
    CHECK (field_name IS NULL OR field_name ~ '^[A-Z0-9_()]{1,32}$'),
    FOREIGN KEY (node_id, dept_id)
        REFERENCES ivr_node_variable_sets(node_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (version_id, node_id)
        REFERENCES ivr_node_variable_sets(version_id, node_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS ivr_node_variable_operands_dept_version_idx
    ON ivr_node_variable_operands (dept_id, version_id, node_id, operand_index);

ALTER TABLE ivr_node_variable_operands
    DROP CONSTRAINT IF EXISTS ivr_node_variable_operands_field_name_check;
ALTER TABLE ivr_node_variable_operands
    ADD CONSTRAINT ivr_node_variable_operands_field_name_check
    CHECK (field_name IS NULL OR field_name ~ '^[A-Za-z0-9_()]{1,32}$');

ALTER TABLE ivr_nodes DROP CONSTRAINT IF EXISTS ivr_nodes_node_type_check;
ALTER TABLE ivr_nodes ADD CONSTRAINT ivr_nodes_node_type_check
    CHECK (node_type IN (
        'start', 'audio', 'dtmf', 'route', 'hangup',
        'goto_context', 'gosub_context', 'return', 'set_variable'
    ));

DO $$
DECLARE
    table_name TEXT;
BEGIN
    FOREACH table_name IN ARRAY ARRAY[
        'ivr_node_variable_sets', 'ivr_node_variable_operands'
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
    ivr_node_variable_sets, ivr_node_variable_operands
    TO asterisk, "astera-panel";
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO asterisk, "astera-panel";

INSERT INTO astera_schema_migrations (version)
VALUES ('062_visual_ivr_variables')
ON CONFLICT (version) DO NOTHING;

COMMIT;
