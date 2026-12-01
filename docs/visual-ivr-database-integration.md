# Visual IVR database integration

Visual DialPlan's `MySQLCon` is only an example of an Astera connection alias. Profiles
are database-neutral: the administrator selects PostgreSQL, MySQL/MariaDB, Microsoft
SQL Server, a registered ODBC system DSN, or native Oracle when its PDO driver exists.
Credentials and SQL never enter the graph or generated dialplan.

The UI reads actual PHP extension availability. On `.87`, verification on 16 November
2026 found `pdo_pgsql` and `pdo_mysql` available; `pdo_sqlsrv`, `pdo_odbc`, `pdo_oci`
and `oci8` were not installed. Unavailable choices remain visible with their exact
extension requirement. Oracle can use an allowlisted ODBC system DSN when `pdo_odbc`
is installed; native Oracle requires `pdo_oci`. SQLite is intentionally excluded.

## Provision on the .87 Integration Server

1. Back up the application and PostgreSQL database on `.87`.
2. Apply migrations 066 and corrective 067 in order:
   `php bin/migrate_visual_ivr_database_operations.php`, then
   `php bin/migrate_visual_ivr_database_driver_adapters.php`.
3. Install the runtime library as
   `/usr/share/astera/agi/visual_ivr_db_runtime.php`, owned by `root:asterisk`, mode `0640`.
4. Install `bin/astera_db_operation.php` as
   `/var/lib/asterisk/agi-bin/astera_db_operation.php`, owned by
   `root:asterisk`, mode `0750`.
5. Install only the required PDO drivers. The adapter registry checks `pdo_pgsql`,
   `pdo_mysql`, `pdo_sqlsrv`, `pdo_odbc`, and `pdo_oci` at runtime.
6. Create `/etc/astera/ivr-db.env`, owned by `root:asterisk`, mode `0640`:

   ```ini
   ASTERA_IVR_DB_CRM_USER=ivr_readonly
   ASTERA_IVR_DB_CRM_PASSWORD=replace-through-secure-provisioning
   ```

7. Set the service environment:

   ```ini
   ASTERA_IVR_DB_RUNTIME_ENABLED=1
   ASTERA_IVR_DB_HOST_ALLOWLIST=db.internal.example,10.20.30.40
   ASTERA_IVR_DB_ODBC_DSN_ALLOWLIST=ERP_ORACLE,REPORTING_SQLSERVER
   ASTERA_IVR_DB_AGI_PATH=/var/lib/asterisk/agi-bin/astera_db_operation.php
   ```

8. In **Integration Server → DB Connections**, select an available driver. Network
   drivers use the static allowlisted host, port, database/service, optional schema and
   TLS policy. ODBC accepts only a preconfigured system DSN from the DSN allowlist.
   Use `env:ASTERA_IVR_DB_CRM_USER` / `env:ASTERA_IVR_DB_CRM_PASSWORD`.
9. Test the connection. The response contains only latency and a redacted category:
   success, unavailable driver, authentication failure, network failure, or connection
   failure.
10. Register a read-only operation, for example:

    ```sql
    SELECT customer_name, account_state
    FROM customers
    WHERE customer_no = :customer_no
    ```

    Define `customer_no` as a string parameter and define both result fields. The
    validator rejects writes, comments, multiple statements, DDL, file operations and
    administrative/sleep functions.
11. Add a **Database Query** node, bind `customer_no` to a project variable or literal,
    map result fields to typed project variables, and connect `success`, `not_found`,
    `timeout`, and `error`.
12. Run PHP lint and `php tests/visual_ivr_db_runtime_test.php`, then validate the
    generated Asterisk 13 and 22 preview. Do not publish or activate a trunk as part of
    provisioning.

Generated dialplan contains only authoritative identifiers:

```asterisk
same => n(n_8ad3a067af31),NoOp(Astera node customer_lookup)
same => n,AGI(astera_db_operation.php,tenant_01,7,3,customer_lookup)
same => n,GotoIf($["${ASTERA_DB_STATUS}"="SUCCESS"]?n_success)
same => n,GotoIf($["${ASTERA_DB_STATUS}"="NOT_FOUND"]?n_not_found)
same => n,GotoIf($["${ASTERA_DB_STATUS}"="TIMEOUT"]?n_timeout:n_error)
```

The AGI reloads the tenant/project/version/node snapshot and chooses an authoritative
dialect adapter. PostgreSQL and MySQL/MariaDB set read-only transactions and
server-side timeouts; SQL Server and generic ODBC require a read-only login in addition
to the SELECT validator. PostgreSQL/MySQL use dialect limits, SQL Server injects
`TOP`, Oracle wraps with `ROWNUM`, and ODBC enforces the fetch limit client-side.
Named placeholders remain authoritative; the ODBC adapter rewrites them to positional
bindings without concatenating values.
