BEGIN;

-- Extension configuration is already normalized in pbx_config_values. Add
-- explicit false values so older subscribers keep their current behaviour.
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
    privacy.field_name,
    'boolean',
    FALSE
FROM pbx_config_entities AS entity
CROSS JOIN (
    VALUES ('mask_incoming_number'), ('mask_outgoing_number')
) AS privacy(field_name)
WHERE entity.store_name = 'extensions'
  AND entity.parent_entity_id IS NULL
  AND NOT EXISTS (
      SELECT 1
      FROM pbx_config_values AS value
      WHERE value.entity_id = entity.entity_id
        AND value.field_name = privacy.field_name
  );

INSERT INTO astera_schema_migrations (version)
VALUES ('058_extension_caller_privacy')
ON CONFLICT (version) DO NOTHING;

COMMIT;
