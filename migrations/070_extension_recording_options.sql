BEGIN;

-- Per-extension recording policies are stored in pbx_config_values like other
-- extension fields. Existing subscribers keep legacy behavior via dontcare.
INSERT INTO pbx_config_values (
    dept_id,
    entity_id,
    field_name,
    value_type,
    text_value
)
SELECT
    entity.dept_id,
    entity.entity_id,
    policy.field_name,
    'string',
    'dontcare'
FROM pbx_config_entities AS entity
CROSS JOIN (
    VALUES
        ('record_inbound_external'),
        ('record_outbound_external'),
        ('record_inbound_internal'),
        ('record_outbound_internal')
) AS policy(field_name)
WHERE entity.store_name = 'extensions'
  AND entity.parent_entity_id IS NULL
  AND NOT EXISTS (
      SELECT 1
      FROM pbx_config_values AS value
      WHERE value.entity_id = entity.entity_id
        AND value.field_name = policy.field_name
  );

INSERT INTO pbx_config_values (
    dept_id,
    entity_id,
    field_name,
    value_type,
    boolean_value
)
SELECT
    entity.dept_id,
    entity.entity_id,
    'record_on_demand',
    'boolean',
    FALSE
FROM pbx_config_entities AS entity
WHERE entity.store_name = 'extensions'
  AND entity.parent_entity_id IS NULL
  AND NOT EXISTS (
      SELECT 1
      FROM pbx_config_values AS value
      WHERE value.entity_id = entity.entity_id
        AND value.field_name = 'record_on_demand'
  );

INSERT INTO pbx_config_values (
    dept_id,
    entity_id,
    field_name,
    value_type,
    integer_value
)
SELECT
    entity.dept_id,
    entity.entity_id,
    'record_priority',
    'integer',
    10
FROM pbx_config_entities AS entity
WHERE entity.store_name = 'extensions'
  AND entity.parent_entity_id IS NULL
  AND NOT EXISTS (
      SELECT 1
      FROM pbx_config_values AS value
      WHERE value.entity_id = entity.entity_id
        AND value.field_name = 'record_priority'
  );

INSERT INTO astera_schema_migrations (version)
VALUES ('070_extension_recording_options')
ON CONFLICT (version) DO NOTHING;

COMMIT;