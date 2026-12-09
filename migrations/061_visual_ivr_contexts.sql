BEGIN;

CREATE TABLE IF NOT EXISTS ivr_contexts (
    context_id BIGSERIAL PRIMARY KEY,
    dept_id VARCHAR(64) NOT NULL,
    version_id BIGINT NOT NULL,
    context_key VARCHAR(64) NOT NULL,
    display_name VARCHAR(160) NOT NULL,
    source_alias VARCHAR(160) NOT NULL DEFAULT '',
    description VARCHAR(500) NOT NULL DEFAULT '',
    context_role VARCHAR(16) NOT NULL DEFAULT 'standard'
        CHECK (context_role IN ('entry', 'standard', 'subroutine')),
    context_status VARCHAR(16) NOT NULL DEFAULT 'draft'
        CHECK (context_status IN ('draft', 'ready', 'disabled')),
    sort_order INTEGER NOT NULL DEFAULT 0,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    CHECK (context_key ~ '^[A-Za-z0-9_-]{1,64}$'),
    CHECK (btrim(display_name) <> ''),
    UNIQUE (context_id, dept_id),
    UNIQUE (version_id, context_id),
    UNIQUE (version_id, context_key),
    FOREIGN KEY (version_id, dept_id)
        REFERENCES ivr_versions(version_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS ivr_contexts_dept_version_idx
    ON ivr_contexts (dept_id, version_id, sort_order, context_id);

ALTER TABLE ivr_nodes ADD COLUMN IF NOT EXISTS context_id BIGINT;
ALTER TABLE ivr_edges ADD COLUMN IF NOT EXISTS context_id BIGINT;

ALTER TABLE ivr_nodes DISABLE TRIGGER ivr_nodes_immutable_guard;
ALTER TABLE ivr_edges DISABLE TRIGGER ivr_edges_immutable_guard;

INSERT INTO ivr_contexts (
    dept_id, version_id, context_key, display_name, source_alias,
    description, context_role, context_status, sort_order
)
SELECT v.dept_id, v.version_id, 'main', 'Main', 'main',
       '060 sürümünden taşınan akış', 'entry', 'ready', 0
FROM ivr_versions v
WHERE EXISTS (SELECT 1 FROM ivr_nodes n WHERE n.version_id = v.version_id)
  AND NOT EXISTS (SELECT 1 FROM ivr_contexts c WHERE c.version_id = v.version_id);

UPDATE ivr_nodes n
SET context_id = c.context_id
FROM ivr_contexts c
WHERE n.context_id IS NULL
  AND c.version_id = n.version_id
  AND c.context_key = 'main';

UPDATE ivr_edges e
SET context_id = n.context_id
FROM ivr_nodes n
WHERE e.context_id IS NULL
  AND n.version_id = e.version_id
  AND n.node_id = e.source_node_id;

ALTER TABLE ivr_nodes ENABLE TRIGGER ivr_nodes_immutable_guard;
ALTER TABLE ivr_edges ENABLE TRIGGER ivr_edges_immutable_guard;

DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM ivr_nodes WHERE context_id IS NULL) THEN
        RAISE EXCEPTION '061: ivr_nodes.context_id backfill incomplete';
    END IF;
    IF EXISTS (SELECT 1 FROM ivr_edges WHERE context_id IS NULL) THEN
        RAISE EXCEPTION '061: ivr_edges.context_id backfill incomplete';
    END IF;
END;
$$;

ALTER TABLE ivr_nodes ALTER COLUMN context_id SET NOT NULL;
ALTER TABLE ivr_edges ALTER COLUMN context_id SET NOT NULL;

ALTER TABLE ivr_nodes DROP CONSTRAINT IF EXISTS ivr_nodes_version_id_node_key_key;
ALTER TABLE ivr_edges DROP CONSTRAINT IF EXISTS ivr_edges_version_id_edge_key_key;

CREATE UNIQUE INDEX IF NOT EXISTS ivr_nodes_version_context_node_uidx
    ON ivr_nodes (version_id, context_id, node_id);
CREATE UNIQUE INDEX IF NOT EXISTS ivr_nodes_version_context_key_uidx
    ON ivr_nodes (version_id, context_id, node_key);
CREATE UNIQUE INDEX IF NOT EXISTS ivr_edges_version_context_key_uidx
    ON ivr_edges (version_id, context_id, edge_key);
CREATE INDEX IF NOT EXISTS ivr_nodes_dept_context_idx
    ON ivr_nodes (dept_id, version_id, context_id, node_key);
CREATE INDEX IF NOT EXISTS ivr_edges_dept_context_idx
    ON ivr_edges (dept_id, version_id, context_id, source_node_id, source_port);

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'ivr_nodes_context_tenant_fk') THEN
        ALTER TABLE ivr_nodes
            ADD CONSTRAINT ivr_nodes_context_tenant_fk
            FOREIGN KEY (context_id, dept_id)
            REFERENCES ivr_contexts(context_id, dept_id)
            ON UPDATE CASCADE ON DELETE RESTRICT;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'ivr_nodes_context_version_fk') THEN
        ALTER TABLE ivr_nodes
            ADD CONSTRAINT ivr_nodes_context_version_fk
            FOREIGN KEY (version_id, context_id)
            REFERENCES ivr_contexts(version_id, context_id)
            ON UPDATE CASCADE ON DELETE RESTRICT;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'ivr_edges_source_context_fk') THEN
        ALTER TABLE ivr_edges
            ADD CONSTRAINT ivr_edges_source_context_fk
            FOREIGN KEY (version_id, context_id, source_node_id)
            REFERENCES ivr_nodes(version_id, context_id, node_id)
            ON UPDATE CASCADE ON DELETE RESTRICT;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'ivr_edges_target_context_fk') THEN
        ALTER TABLE ivr_edges
            ADD CONSTRAINT ivr_edges_target_context_fk
            FOREIGN KEY (version_id, context_id, target_node_id)
            REFERENCES ivr_nodes(version_id, context_id, node_id)
            ON UPDATE CASCADE ON DELETE RESTRICT;
    END IF;
END;
$$;

CREATE TABLE IF NOT EXISTS ivr_node_context_calls (
    node_id BIGINT PRIMARY KEY,
    dept_id VARCHAR(64) NOT NULL,
    version_id BIGINT NOT NULL,
    context_id BIGINT NOT NULL,
    target_context_id BIGINT NOT NULL,
    call_mode VARCHAR(8) NOT NULL CHECK (call_mode IN ('goto', 'gosub')),
    loop_guard SMALLINT NOT NULL DEFAULT 0 CHECK (loop_guard BETWEEN 0 AND 100),
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    FOREIGN KEY (version_id, context_id, node_id)
        REFERENCES ivr_nodes(version_id, context_id, node_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (target_context_id, dept_id)
        REFERENCES ivr_contexts(context_id, dept_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (version_id, target_context_id)
        REFERENCES ivr_contexts(version_id, context_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS ivr_node_context_calls_dept_target_idx
    ON ivr_node_context_calls (dept_id, version_id, target_context_id, call_mode);

ALTER TABLE ivr_nodes DROP CONSTRAINT IF EXISTS ivr_nodes_node_type_check;
ALTER TABLE ivr_nodes ADD CONSTRAINT ivr_nodes_node_type_check
    CHECK (node_type IN (
        'start', 'audio', 'dtmf', 'route', 'hangup',
        'goto_context', 'gosub_context', 'return'
    ));

DO $$
DECLARE
    table_name TEXT;
BEGIN
    FOREACH table_name IN ARRAY ARRAY['ivr_contexts', 'ivr_node_context_calls'] LOOP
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
    ivr_contexts, ivr_node_context_calls
    TO asterisk, "astera-panel";
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO asterisk, "astera-panel";

INSERT INTO astera_schema_migrations (version)
VALUES ('061_visual_ivr_contexts')
ON CONFLICT (version) DO NOTHING;

COMMIT;
