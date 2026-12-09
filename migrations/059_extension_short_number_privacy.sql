BEGIN;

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
    'show_short_numbers',
    'boolean',
    TRUE
FROM pbx_config_entities AS entity
WHERE entity.store_name = 'extensions'
  AND entity.parent_entity_id IS NULL
  AND NOT EXISTS (
      SELECT 1
      FROM pbx_config_values AS value
      WHERE value.entity_id = entity.entity_id
        AND value.field_name = 'show_short_numbers'
  );

INSERT INTO astera_schema_migrations (version)
VALUES ('059_extension_short_number_privacy')
ON CONFLICT (version) DO NOTHING;

COMMIT;
