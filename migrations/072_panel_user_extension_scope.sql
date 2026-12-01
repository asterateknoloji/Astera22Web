BEGIN;

ALTER TABLE panel_users
    ADD COLUMN IF NOT EXISTS extension_scope VARCHAR(16) NOT NULL DEFAULT 'all';
ALTER TABLE panel_users
    DROP CONSTRAINT IF EXISTS panel_users_extension_scope_check;
ALTER TABLE panel_users
    ADD CONSTRAINT panel_users_extension_scope_check
    CHECK (extension_scope IN ('all', 'selected'));

CREATE TABLE IF NOT EXISTS panel_user_extension_permissions (
    user_id BIGINT NOT NULL,
    dept_id VARCHAR(64) NOT NULL,
    store_name VARCHAR(32) NOT NULL DEFAULT 'extensions',
    extension_id VARCHAR(128) NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    PRIMARY KEY (user_id, extension_id),
    FOREIGN KEY (user_id, dept_id) REFERENCES panel_users(user_id, dept_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CHECK (store_name = 'extensions')
);
ALTER TABLE panel_user_extension_permissions
    ADD COLUMN IF NOT EXISTS store_name VARCHAR(32) NOT NULL DEFAULT 'extensions';
ALTER TABLE panel_user_extension_permissions
    DROP CONSTRAINT IF EXISTS panel_user_extension_permissions_extension_id_dept_id_fkey;
ALTER TABLE panel_user_extension_permissions
    DROP CONSTRAINT IF EXISTS panel_user_extension_permissions_store_name_check;
ALTER TABLE panel_user_extension_permissions
    ADD CONSTRAINT panel_user_extension_permissions_store_name_check
    CHECK (store_name = 'extensions');
CREATE UNIQUE INDEX IF NOT EXISTS pbx_config_entities_tenant_store_external_uq
    ON pbx_config_entities (dept_id, store_name, external_id);
ALTER TABLE panel_user_extension_permissions
    DROP CONSTRAINT IF EXISTS panel_user_extension_permissions_extension_fk;
ALTER TABLE panel_user_extension_permissions
    ADD CONSTRAINT panel_user_extension_permissions_extension_fk
    FOREIGN KEY (dept_id, store_name, extension_id)
    REFERENCES pbx_config_entities(dept_id, store_name, external_id)
    ON UPDATE CASCADE ON DELETE CASCADE;
CREATE INDEX IF NOT EXISTS panel_user_extension_permissions_tenant_extension_idx
    ON panel_user_extension_permissions (dept_id, extension_id, user_id);

GRANT SELECT, INSERT, UPDATE, DELETE ON panel_user_extension_permissions
    TO "astera-panel";

INSERT INTO astera_schema_migrations (version)
VALUES ('072_panel_user_extension_scope')
ON CONFLICT (version) DO NOTHING;

COMMIT;
