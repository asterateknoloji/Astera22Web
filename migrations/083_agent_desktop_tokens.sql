BEGIN;

CREATE TABLE IF NOT EXISTS callcenter_agent_desktop_tokens (
    token_id BIGSERIAL PRIMARY KEY,
    dept_id VARCHAR(64) NOT NULL REFERENCES astera_tenants(dept_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    agent_id BIGINT NOT NULL,
    session_id BIGINT,
    token_hash CHAR(64) NOT NULL UNIQUE,
    device_id VARCHAR(160) NOT NULL,
    expires_at TIMESTAMPTZ NOT NULL,
    last_used_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    revoked_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    FOREIGN KEY (agent_id, dept_id)
        REFERENCES callcenter_agents(agent_id, dept_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    FOREIGN KEY (session_id, dept_id)
        REFERENCES callcenter_agent_sessions(session_id, dept_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CHECK (btrim(device_id) <> ''),
    CHECK (expires_at > created_at),
    CHECK (revoked_at IS NULL OR revoked_at >= created_at)
);

CREATE INDEX IF NOT EXISTS callcenter_agent_desktop_tokens_dept_agent_idx
    ON callcenter_agent_desktop_tokens (dept_id, agent_id, created_at DESC);
CREATE INDEX IF NOT EXISTS callcenter_agent_desktop_tokens_active_idx
    ON callcenter_agent_desktop_tokens (token_hash, expires_at)
    WHERE revoked_at IS NULL;

DO $$
DECLARE
    app_role TEXT;
BEGIN
    FOREACH app_role IN ARRAY ARRAY['astera_panel', 'astera-panel']
    LOOP
        IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = app_role) THEN
            EXECUTE format(
                'GRANT SELECT,INSERT,UPDATE,DELETE ON callcenter_agent_desktop_tokens TO %I',
                app_role
            );
            EXECUTE format(
                'GRANT USAGE,SELECT ON SEQUENCE callcenter_agent_desktop_tokens_token_id_seq TO %I',
                app_role
            );
        END IF;
    END LOOP;
END
$$;

INSERT INTO astera_schema_migrations(version)
VALUES ('083_agent_desktop_tokens')
ON CONFLICT (version) DO NOTHING;

COMMIT;
