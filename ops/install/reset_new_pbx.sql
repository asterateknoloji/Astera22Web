\set ON_ERROR_STOP on
BEGIN;

TRUNCATE TABLE
    cdr,
    cdr_unpartitioned_archive,
    queue_log,
    call_recordings,
    call_transfer_events
RESTART IDENTITY CASCADE;

TRUNCATE TABLE
    callcenter_agents,
    callcenter_surveys,
    callcenter_break_types,
    callcenter_queue_missed_followups,
    callcenter_queue_notification_deliveries,
    callcenter_queue_notification_recipients,
    callcenter_queue_notification_state,
    callcenter_queue_settings,
    callcenter_settings,
    callcenter_audit_logs,
    callcenter_alarm_delivery_attempts,
    callcenter_alarm_events,
    callcenter_alarm_states
RESTART IDENTITY CASCADE;

DELETE FROM callcenter_supervisor_users
WHERE NOT (username='admin' AND role='admin');
UPDATE callcenter_supervisor_users
SET active=TRUE, must_change_password=TRUE, updated_at=now()
WHERE username='admin' AND role='admin';

TRUNCATE TABLE
    panel_users,
    crm_customers,
    autoprovision_devices,
    autoprovision_templates,
    integration_connectors,
    integration_syslog_cursors,
    integration_syslog_settings,
    pms_fias_events,
    pms_fidelio_settings,
    pms_room_mappings,
    report_mail_deliveries,
    report_mail_runs,
    report_mail_schedules,
    softphone_crm_tokens,
    feature_code_settings,
    feature_takeover_settings,
    system_backup_archives,
    system_backup_jobs,
    license_usage_snapshots
RESTART IDENTITY CASCADE;

TRUNCATE TABLE
    ivr_projects,
    ivr_contexts,
    ivr_db_connections,
    ivr_http_endpoints
RESTART IDENTITY CASCADE;

TRUNCATE TABLE
    license_installations,
    license_issuer_customers
RESTART IDENTITY CASCADE;

TRUNCATE TABLE
    astera_apply_history,
    astera_config_audit
RESTART IDENTITY;

WITH customer_tenant AS (
    SELECT dept_id
    FROM astera_tenants
    WHERE active AND dept_id <> 'genel'
    ORDER BY dept_id
    LIMIT 1
)
UPDATE astera_tenants AS tenant
SET name=:'customer_name', updated_at=now()
FROM customer_tenant
WHERE tenant.dept_id=customer_tenant.dept_id;

COMMIT;

DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM cdr)
        OR EXISTS (SELECT 1 FROM queue_log)
        OR EXISTS (SELECT 1 FROM call_recordings)
        OR EXISTS (SELECT 1 FROM callcenter_agents)
        OR EXISTS (SELECT 1 FROM callcenter_agent_sessions)
        OR EXISTS (SELECT 1 FROM callcenter_survey_evaluations)
        OR EXISTS (SELECT 1 FROM crm_customers)
        OR EXISTS (SELECT 1 FROM panel_users)
    THEN
        RAISE EXCEPTION 'Yeni PBX veri sifirlama dogrulamasi basarisiz';
    END IF;
END
$$;
