BEGIN;

CREATE TABLE IF NOT EXISTS report_mail_schedules (
    schedule_id BIGSERIAL PRIMARY KEY,
    dept_id VARCHAR(64) NOT NULL REFERENCES astera_tenants(dept_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    schedule_name VARCHAR(120) NOT NULL,
    report_type VARCHAR(32) NOT NULL DEFAULT 'trunk',
    report_period VARCHAR(32) NOT NULL DEFAULT 'yesterday',
    report_date_from DATE,
    report_date_to DATE,
    export_format VARCHAR(8) NOT NULL DEFAULT 'excel',
    recipient_emails TEXT[] NOT NULL DEFAULT ARRAY[]::TEXT[],
    schedule_enabled BOOLEAN NOT NULL DEFAULT TRUE,
    schedule_frequency VARCHAR(12) NOT NULL DEFAULT 'daily',
    schedule_time TIME NOT NULL DEFAULT '08:00',
    schedule_weekday SMALLINT NOT NULL DEFAULT 1,
    schedule_day SMALLINT NOT NULL DEFAULT 1,
    schedule_month SMALLINT NOT NULL DEFAULT 1,
    schedule_once_at TIMESTAMPTZ,
    schedule_next_run TIMESTAMPTZ,
    schedule_last_run TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    created_by VARCHAR(120) NOT NULL DEFAULT '',
    updated_by VARCHAR(120) NOT NULL DEFAULT '',
    CHECK (btrim(schedule_name) <> ''),
    CHECK (report_type IN ('trunk')),
    CHECK (report_period IN (
        'today', 'yesterday', 'this_week', 'previous_week', 'this_month', 'previous_month', 'custom'
    )),
    CHECK (export_format IN ('excel', 'pdf')),
    CHECK (schedule_frequency IN ('once', 'daily', 'weekly', 'monthly', 'yearly')),
    CHECK (schedule_weekday BETWEEN 1 AND 7),
    CHECK (schedule_day BETWEEN 1 AND 31),
    CHECK (schedule_month BETWEEN 1 AND 12),
    CHECK (
        report_period <> 'custom'
        OR (report_date_from IS NOT NULL AND report_date_to IS NOT NULL)
    ),
    CHECK (cardinality(recipient_emails) <= 30)
);

CREATE INDEX IF NOT EXISTS report_mail_schedules_dept_idx
    ON report_mail_schedules (dept_id, schedule_enabled, schedule_next_run);
CREATE INDEX IF NOT EXISTS report_mail_schedules_due_idx
    ON report_mail_schedules (schedule_next_run, schedule_id)
    WHERE schedule_enabled AND schedule_next_run IS NOT NULL;

CREATE TABLE IF NOT EXISTS report_mail_runs (
    run_id BIGSERIAL PRIMARY KEY,
    schedule_id BIGINT NOT NULL REFERENCES report_mail_schedules(schedule_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    dept_id VARCHAR(64) NOT NULL REFERENCES astera_tenants(dept_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    status VARCHAR(16) NOT NULL DEFAULT 'running',
    report_period_label VARCHAR(80) NOT NULL DEFAULT '',
    report_date_from DATE,
    report_date_to DATE,
    export_format VARCHAR(8) NOT NULL DEFAULT 'excel',
    error_message TEXT NOT NULL DEFAULT '',
    started_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    completed_at TIMESTAMPTZ,
    CHECK (status IN ('running', 'sent', 'partial', 'failed')),
    CHECK (export_format IN ('excel', 'pdf'))
);

CREATE INDEX IF NOT EXISTS report_mail_runs_schedule_idx
    ON report_mail_runs (schedule_id, started_at DESC, run_id DESC);
CREATE INDEX IF NOT EXISTS report_mail_runs_dept_idx
    ON report_mail_runs (dept_id, started_at DESC, run_id DESC);

CREATE TABLE IF NOT EXISTS report_mail_deliveries (
    delivery_id BIGSERIAL PRIMARY KEY,
    run_id BIGINT NOT NULL REFERENCES report_mail_runs(run_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    dept_id VARCHAR(64) NOT NULL REFERENCES astera_tenants(dept_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    recipient_email VARCHAR(255) NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'queued',
    error_message TEXT NOT NULL DEFAULT '',
    sent_at TIMESTAMPTZ,
    CHECK (status IN ('queued', 'sent', 'failed')),
    CHECK (btrim(recipient_email) <> '')
);

CREATE INDEX IF NOT EXISTS report_mail_deliveries_run_idx
    ON report_mail_deliveries (run_id, delivery_id);
CREATE INDEX IF NOT EXISTS report_mail_deliveries_dept_idx
    ON report_mail_deliveries (dept_id, sent_at DESC, delivery_id DESC);

GRANT SELECT, INSERT, UPDATE, DELETE ON
    report_mail_schedules,
    report_mail_runs,
    report_mail_deliveries
    TO asterisk, "astera-panel";
GRANT USAGE, SELECT ON SEQUENCE
    report_mail_schedules_schedule_id_seq,
    report_mail_runs_run_id_seq,
    report_mail_deliveries_delivery_id_seq
    TO asterisk, "astera-panel";

INSERT INTO astera_schema_migrations (version)
VALUES ('056_report_mail_schedules')
ON CONFLICT (version) DO NOTHING;

COMMIT;