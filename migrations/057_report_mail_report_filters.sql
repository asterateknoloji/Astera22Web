BEGIN;

ALTER TABLE report_mail_schedules
    ADD COLUMN IF NOT EXISTS filter_src VARCHAR(64) NOT NULL DEFAULT '',
    ADD COLUMN IF NOT EXISTS filter_dst VARCHAR(64) NOT NULL DEFAULT '',
    ADD COLUMN IF NOT EXISTS filter_internal VARCHAR(64) NOT NULL DEFAULT '',
    ADD COLUMN IF NOT EXISTS filter_disposition VARCHAR(32) NOT NULL DEFAULT '',
    ADD COLUMN IF NOT EXISTS filter_uniqueid VARCHAR(64) NOT NULL DEFAULT '',
    ADD COLUMN IF NOT EXISTS filter_queue_id VARCHAR(64) NOT NULL DEFAULT '',
    ADD COLUMN IF NOT EXISTS filter_phone VARCHAR(32) NOT NULL DEFAULT '',
    ADD COLUMN IF NOT EXISTS filter_mail_status VARCHAR(16) NOT NULL DEFAULT '';

DO $$
BEGIN
    IF EXISTS (
        SELECT 1 FROM pg_constraint
        WHERE conrelid = 'report_mail_schedules'::regclass
          AND conname = 'report_mail_schedules_report_type_check'
    ) THEN
        ALTER TABLE report_mail_schedules DROP CONSTRAINT report_mail_schedules_report_type_check;
    END IF;
END
$$;

ALTER TABLE report_mail_schedules
    ADD CONSTRAINT report_mail_schedules_report_type_check
    CHECK (report_type IN ('trunk', 'cdr', 'queue_missed'));

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint
        WHERE conrelid = 'report_mail_schedules'::regclass
          AND conname = 'report_mail_schedules_filter_mail_status_check'
    ) THEN
        ALTER TABLE report_mail_schedules
            ADD CONSTRAINT report_mail_schedules_filter_mail_status_check
            CHECK (filter_mail_status IN (
                '', 'sent', 'partial', 'failed', 'pending', 'not_sent'
            ));
    END IF;
END
$$;

INSERT INTO astera_schema_migrations (version)
VALUES ('057_report_mail_report_filters')
ON CONFLICT (version) DO NOTHING;

COMMIT;