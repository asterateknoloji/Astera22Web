BEGIN;

CREATE TABLE IF NOT EXISTS panel_users (
    user_id BIGSERIAL PRIMARY KEY,
    dept_id VARCHAR(64) NOT NULL REFERENCES astera_tenants(dept_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    username VARCHAR(120) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role_code VARCHAR(32) NOT NULL DEFAULT 'custom',
    active BOOLEAN NOT NULL DEFAULT TRUE,
    can_listen_recordings BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    CHECK (btrim(username) <> ''),
    CHECK (role_code IN ('report_user', 'limited_admin', 'custom'))
);
CREATE UNIQUE INDEX IF NOT EXISTS panel_users_username_uq
    ON panel_users (lower(username));
CREATE UNIQUE INDEX IF NOT EXISTS panel_users_id_tenant_uq
    ON panel_users (user_id, dept_id);
CREATE INDEX IF NOT EXISTS panel_users_tenant_active_idx
    ON panel_users (dept_id, active, user_id);

CREATE TABLE IF NOT EXISTS panel_user_page_permissions (
    user_id BIGINT NOT NULL REFERENCES panel_users(user_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    dept_id VARCHAR(64) NOT NULL REFERENCES astera_tenants(dept_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    page_code VARCHAR(64) NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    PRIMARY KEY (user_id, page_code),
    FOREIGN KEY (user_id, dept_id) REFERENCES panel_users(user_id, dept_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CHECK (btrim(page_code) <> '')
);
CREATE INDEX IF NOT EXISTS panel_user_page_permissions_tenant_page_idx
    ON panel_user_page_permissions (dept_id, page_code, user_id);

GRANT SELECT, INSERT, UPDATE, DELETE ON panel_users, panel_user_page_permissions
    TO "astera-panel";
GRANT USAGE, SELECT, UPDATE ON SEQUENCE panel_users_user_id_seq TO "astera-panel";

ALTER TABLE license_entitlements DROP CONSTRAINT IF EXISTS license_entitlements_feature_code_check;
ALTER TABLE license_entitlements ADD CONSTRAINT license_entitlements_feature_code_check CHECK (feature_code IN (
    'subscribers.extensions', 'concurrent.external_calls', 'panel.users',
    'callcenter.queues', 'callcenter.ringgroups', 'callcenter.agents',
    'callcenter.supervisors', 'callcenter.wallboard', 'callcenter.monitor',
    'recording.enabled', 'ivr.enabled', 'integrations.enabled',
    'ai.enabled', 'enterprise.multitenant'
));

ALTER TABLE license_usage_snapshots DROP CONSTRAINT IF EXISTS license_usage_snapshots_feature_code_check;
ALTER TABLE license_usage_snapshots ADD CONSTRAINT license_usage_snapshots_feature_code_check CHECK (feature_code IN (
    'subscribers.extensions', 'concurrent.external_calls', 'panel.users',
    'callcenter.queues', 'callcenter.ringgroups', 'callcenter.agents',
    'callcenter.supervisors', 'callcenter.wallboard', 'callcenter.monitor',
    'recording.enabled', 'ivr.enabled', 'integrations.enabled',
    'ai.enabled', 'enterprise.multitenant'
));

DO $$
BEGIN
    IF to_regclass('public.license_issuer_entitlements') IS NOT NULL THEN
        ALTER TABLE license_issuer_entitlements
            DROP CONSTRAINT IF EXISTS license_issuer_entitlements_feature_code_check;
        ALTER TABLE license_issuer_entitlements
            ADD CONSTRAINT license_issuer_entitlements_feature_code_check CHECK (feature_code IN (
                'subscribers.extensions', 'concurrent.external_calls', 'panel.users',
                'callcenter.queues', 'callcenter.ringgroups', 'callcenter.agents',
                'callcenter.supervisors', 'callcenter.wallboard', 'callcenter.monitor',
                'recording.enabled', 'ivr.enabled', 'integrations.enabled',
                'ai.enabled', 'enterprise.multitenant'
            ));
    END IF;
END
$$;

INSERT INTO astera_schema_migrations (version)
VALUES ('071_panel_users')
ON CONFLICT (version) DO NOTHING;

COMMIT;
