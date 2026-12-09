BEGIN;

CREATE TABLE IF NOT EXISTS ivr_context_entries (
    entry_id BIGSERIAL PRIMARY KEY,
    dept_id VARCHAR(64) NOT NULL,
    version_id BIGINT NOT NULL,
    context_id BIGINT NOT NULL,
    entry_key VARCHAR(64) NOT NULL,
    extension_pattern VARCHAR(128) NOT NULL,
    start_priority INTEGER NOT NULL DEFAULT 1 CHECK (start_priority BETWEEN 1 AND 9999),
    start_label VARCHAR(64) NOT NULL DEFAULT '',
    description VARCHAR(500) NOT NULL DEFAULT '',
    callerid_match VARCHAR(128),
    is_primary BOOLEAN NOT NULL DEFAULT FALSE,
    sort_order INTEGER NOT NULL DEFAULT 0 CHECK (sort_order >= 0),
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    CHECK (entry_key ~ '^[A-Za-z][A-Za-z0-9_-]{0,63}$'),
    CHECK (extension_pattern ~ '^[A-Za-z0-9_*#!.\[\]-]{1,128}$'),
    CHECK (start_label = '' OR start_label ~ '^[A-Za-z][A-Za-z0-9_-]{0,63}$'),
    CHECK (callerid_match IS NULL OR callerid_match ~ '^[A-Za-z0-9_*#!.\[\]-]{1,128}$'),
    UNIQUE (entry_id, dept_id),
    UNIQUE (version_id, context_id, entry_key),
    UNIQUE (version_id, context_id, extension_pattern, callerid_match),
    FOREIGN KEY (version_id, context_id)
        REFERENCES ivr_contexts(version_id, context_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (context_id, dept_id)
        REFERENCES ivr_contexts(context_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (version_id, dept_id)
        REFERENCES ivr_versions(version_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
);

CREATE UNIQUE INDEX IF NOT EXISTS ivr_context_entries_one_primary_uidx
    ON ivr_context_entries (version_id, context_id) WHERE is_primary;
CREATE UNIQUE INDEX IF NOT EXISTS ivr_context_entries_pattern_uidx
    ON ivr_context_entries (
        version_id, context_id, extension_pattern, COALESCE(callerid_match, '')
    );
CREATE INDEX IF NOT EXISTS ivr_context_entries_dept_context_idx
    ON ivr_context_entries (dept_id, version_id, context_id, sort_order, entry_id);

INSERT INTO ivr_context_entries (
    dept_id, version_id, context_id, entry_key, extension_pattern,
    start_priority, description, is_primary, sort_order
)
SELECT c.dept_id, c.version_id, c.context_id, 'primary', 's', 1,
       '065 öncesi sürüm için uyumluluk girişi', TRUE, 0
FROM ivr_contexts c
WHERE NOT EXISTS (
    SELECT 1 FROM ivr_context_entries e
    WHERE e.version_id=c.version_id AND e.context_id=c.context_id
);

CREATE TABLE IF NOT EXISTS ivr_node_time_conditions (
    node_id BIGINT PRIMARY KEY,
    dept_id VARCHAR(64) NOT NULL,
    version_id BIGINT NOT NULL,
    context_id BIGINT NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,
    weekdays VARCHAR(64) NOT NULL DEFAULT '*',
    month_days VARCHAR(96) NOT NULL DEFAULT '*',
    months VARCHAR(64) NOT NULL DEFAULT '*',
    timezone VARCHAR(64),
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    CHECK (weekdays ~ '^(\*|[a-z]{3}(-[a-z]{3})?(,[a-z]{3}(-[a-z]{3})?)*)$'),
    CHECK (month_days ~ '^(\*|[0-9]{1,2}(-[0-9]{1,2})?(,[0-9]{1,2}(-[0-9]{1,2})?)*)$'),
    CHECK (months ~ '^(\*|[a-z]{3}(-[a-z]{3})?(,[a-z]{3}(-[a-z]{3})?)*)$'),
    CHECK (timezone IS NULL OR timezone ~ '^[A-Za-z0-9_+-]+(/[A-Za-z0-9_+-]+)+$'),
    UNIQUE (node_id, dept_id),
    UNIQUE (version_id, node_id),
    FOREIGN KEY (version_id, context_id, node_id)
        REFERENCES ivr_nodes(version_id, context_id, node_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (node_id, dept_id)
        REFERENCES ivr_nodes(node_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (context_id, dept_id)
        REFERENCES ivr_contexts(context_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (version_id, dept_id)
        REFERENCES ivr_versions(version_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS ivr_node_time_conditions_dept_version_idx
    ON ivr_node_time_conditions (dept_id, version_id, context_id, node_id);

CREATE TABLE IF NOT EXISTS ivr_node_reads (
    node_id BIGINT PRIMARY KEY,
    dept_id VARCHAR(64) NOT NULL,
    version_id BIGINT NOT NULL,
    context_id BIGINT NOT NULL,
    definition_id BIGINT NOT NULL,
    variable_name VARCHAR(64) NOT NULL,
    prompt_audio_ref VARCHAR(512) NOT NULL DEFAULT '',
    max_digits SMALLINT NOT NULL CHECK (max_digits BETWEEN 1 AND 255),
    attempts SMALLINT NOT NULL DEFAULT 1 CHECK (attempts BETWEEN 1 AND 10),
    timeout_seconds SMALLINT NOT NULL DEFAULT 3 CHECK (timeout_seconds BETWEEN 1 AND 60),
    skip_if_unanswered BOOLEAN NOT NULL DEFAULT FALSE,
    no_answer BOOLEAN NOT NULL DEFAULT FALSE,
    indication_tone BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    CHECK (variable_name ~ '^[A-Za-z][A-Za-z0-9_]{0,63}$'),
    CHECK (prompt_audio_ref = '' OR prompt_audio_ref ~ '^[A-Za-z0-9_.\/-]{1,512}$'),
    UNIQUE (node_id, dept_id),
    UNIQUE (version_id, node_id),
    FOREIGN KEY (version_id, context_id, node_id)
        REFERENCES ivr_nodes(version_id, context_id, node_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (definition_id, dept_id)
        REFERENCES ivr_variable_definitions(definition_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (node_id, dept_id)
        REFERENCES ivr_nodes(node_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (context_id, dept_id)
        REFERENCES ivr_contexts(context_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (version_id, dept_id)
        REFERENCES ivr_versions(version_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS ivr_node_reads_dept_definition_idx
    ON ivr_node_reads (dept_id, version_id, definition_id, node_id);

ALTER TABLE ivr_node_variable_sets ADD COLUMN IF NOT EXISTS function_name VARCHAR(32);
ALTER TABLE ivr_node_variable_sets DROP CONSTRAINT IF EXISTS ivr_node_variable_sets_source_type_check;
ALTER TABLE ivr_node_variable_sets ADD CONSTRAINT ivr_node_variable_sets_source_type_check
    CHECK (source_type IN (
        'literal', 'existing_variable', 'call_field', 'system_field', 'concatenate', 'expression'
    ));
ALTER TABLE ivr_node_variable_sets DROP CONSTRAINT IF EXISTS ivr_node_variable_sets_function_name_check;
ALTER TABLE ivr_node_variable_sets ADD CONSTRAINT ivr_node_variable_sets_function_name_check
    CHECK (
        (source_type = 'expression' AND function_name IN (
            'tolower', 'toupper', 'len', 'eq', 'ne', 'add', 'sub', 'mul', 'div'
        ))
        OR (source_type <> 'expression' AND function_name IS NULL)
    );

ALTER TABLE ivr_nodes DROP CONSTRAINT IF EXISTS ivr_nodes_node_type_check;
ALTER TABLE ivr_nodes ADD CONSTRAINT ivr_nodes_node_type_check
    CHECK (node_type IN (
        'start', 'audio', 'dtmf', 'route', 'hangup',
        'goto_context', 'gosub_context', 'return', 'set_variable',
        'http_request', 'time_condition', 'read_dtmf'
    ));

DO $$
DECLARE
    table_name TEXT;
BEGIN
    FOREACH table_name IN ARRAY ARRAY[
        'ivr_context_entries', 'ivr_node_time_conditions', 'ivr_node_reads'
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
    ivr_context_entries, ivr_node_time_conditions, ivr_node_reads
    TO asterisk, "astera-panel";
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO asterisk, "astera-panel";

INSERT INTO astera_schema_migrations (version)
VALUES ('065_visual_ivr_context_designer')
ON CONFLICT (version) DO NOTHING;

COMMIT;
