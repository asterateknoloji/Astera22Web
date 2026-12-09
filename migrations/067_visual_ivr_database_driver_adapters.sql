BEGIN;

ALTER TABLE ivr_db_connections
    ADD COLUMN IF NOT EXISTS dsn_name VARCHAR(128);
ALTER TABLE ivr_db_connections
    ALTER COLUMN port DROP NOT NULL;

ALTER TABLE ivr_db_connections
    DROP CONSTRAINT IF EXISTS ivr_db_connections_driver_check;
ALTER TABLE ivr_db_connections
    ADD CONSTRAINT ivr_db_connections_driver_check
    CHECK (driver IN ('pgsql', 'mysql', 'sqlsrv', 'odbc', 'oracle'));

ALTER TABLE ivr_db_connections
    DROP CONSTRAINT IF EXISTS ivr_db_connections_tls_mode_check;
ALTER TABLE ivr_db_connections
    ADD CONSTRAINT ivr_db_connections_tls_mode_check
    CHECK (tls_mode IN (
        'disable', 'prefer', 'require', 'verify_ca', 'verify_full', 'driver_managed'
    ));

ALTER TABLE ivr_db_connections
    DROP CONSTRAINT IF EXISTS ivr_db_connections_host_check;
ALTER TABLE ivr_db_connections
    DROP CONSTRAINT IF EXISTS ivr_db_connections_port_check;
ALTER TABLE ivr_db_connections
    DROP CONSTRAINT IF EXISTS ivr_db_connections_database_name_check;
ALTER TABLE ivr_db_connections
    DROP CONSTRAINT IF EXISTS ivr_db_connections_driver_fields_check;
ALTER TABLE ivr_db_connections
    ADD CONSTRAINT ivr_db_connections_driver_fields_check CHECK (
        (
            driver = 'odbc'
            AND dsn_name ~ '^[A-Za-z0-9_.-]{1,128}$'
            AND host = ''
            AND port IS NULL
            AND database_name = ''
            AND tls_mode = 'driver_managed'
        )
        OR (
            driver <> 'odbc'
            AND dsn_name IS NULL
            AND host ~ '^[A-Za-z0-9.-]{1,253}$'
            AND port BETWEEN 1 AND 65535
            AND database_name ~ '^[A-Za-z0-9_.-]{1,128}$'
            AND tls_mode <> 'driver_managed'
        )
    );

CREATE INDEX IF NOT EXISTS ivr_db_connections_dept_driver_idx
    ON ivr_db_connections (dept_id, driver, enabled, connection_key);

INSERT INTO astera_schema_migrations (version)
VALUES ('067_visual_ivr_database_driver_adapters')
ON CONFLICT (version) DO NOTHING;

COMMIT;
