# Astera Visual IVR — context-centric design

## Screenshot mapping

- Visual DialPlan file/project → `ivr_projects`
- Context list row → immutable-version-owned `ivr_contexts` row
- Context Name → `context_key` plus user-facing `display_name` and retained `source_alias`
- Description → `ivr_contexts.description`
- Entry point/role → `context_role` (`entry`, `standard`, `subroutine`)
- Status → `context_status` (`draft`, `ready`, `disabled`)
- Open context canvas → nodes and edges scoped by `(dept_id, version_id, context_id)`
- Goto Context → terminal `goto_context` node referencing a context ID in the same tenant/version
- Gosub Context / Return → `gosub_context` call to a `subroutine` context and `return` terminal node
- Saved file revision → immutable `ivr_versions` snapshot containing every context, node and edge

## Safety and compilation

The API accepts context keys, never raw Asterisk context expressions. Database foreign keys bind
cross-context calls to the same tenant and version. External/system contexts are not accepted by
the Phase 2 model; a future system destination must be selected from a server-owned allowlist.

Compilation creates deterministic namespaced Asterisk context names from tenant, project, version,
source alias and a context-key hash. Names use the Asterisk-safe lowercase charset and are capped at
79 characters for Asterisk 13 and 22. Display names and imported aliases remain unchanged in the
snapshot and IR.

Each context must have exactly one Start node and all local nodes must be reachable. Return is valid
only in a subroutine context. Missing targets and duplicate context names/keys are rejected.
Cross-context cycles require explicit positive guards on every call in the cycle.

## Typed variables and Set

`set_variable` is a non-terminal node with one `out` transition. Its immutable configuration is
stored in `ivr_node_variable_sets`; expression pieces are ordered rows in
`ivr_node_variable_operands`. The browser JSON is only transport and is not authoritative.

- Target names match `^[A-Za-z][A-Za-z0-9_]{0,63}$`; Asterisk/system-reserved names are rejected.
- Scope is `channel` or `local`. Channel inheritance is `none`, `single` (`_VAR`) or `recursive`
  (`__VAR`). Local values compile as `LOCAL(VAR)` and cannot be inherited.
- Value types are String, Number and Boolean. Sources are Literal, Existing Variable, Call Field,
  System Field and Concatenate.
- Call fields are limited to `CALLERID(num)`, `CALLERID(name)`, `CALLERID(dnid)`, `ANI` and `RDNIS`.
  System fields are limited to `EXTEN`, `CONTEXT`, `UNIQUEID`, `LINKEDID` and `CHANNEL`.
- Literal `${...}` expansion, newlines and NUL are rejected. Asterisk argument punctuation is
  escaped by the renderer. Raw functions and raw dialplan expressions are never accepted.

The Visual DialPlan example “Channel Variables / TelefonNo / Call / CALLERID() / Number” maps to
`targetName=TelefonNo`, `scope=channel`, `inheritance=none`, `valueType=number`,
`sourceType=call_field`, `field=callerid_num`, and renders:

```text
same => n,Set(TelefonNo=${CALLERID(num)})
```

## HTTP/API operation nodes

`http_request` is separate from Set. Endpoint bases are tenant-owned allowlist rows in
`ivr_http_endpoints`; a node stores a static path and structured parameter rows. Dynamic values are
variable bindings or `ivr_http_secret_refs` metadata references. Secret material is not stored in
the IVR version or emitted into dialplan. Sensitive parameter names cannot use literal values.
Responses bind through `ivr_node_http_outputs`, then branch over required `success` and `error`
ports.

Endpoints permit only HTTP(S), GET/POST, explicit ports and safe host syntax. Loopback, private,
reserved, link-local and local-name destinations are rejected by default; a tenant administrator
must explicitly set `allow_private` for an approved private endpoint. Paths reject traversal and
parameters are RFC 3986 or JSON encoded rather than interpolated into raw URLs.

`bin/astera_http_operation.php` is the local Asterisk AGI entry point. Dialplan passes only
tenant/project/version/node identifiers. The runtime reloads the immutable normalized operation,
endpoint, parameter and output rows from PostgreSQL, reads bound channel variables over AGI, then
resolves and validates every endpoint address. cURL is pinned to the validated address with TLS
verification, redirects disabled, bounded timeout and response size. It writes the configured
output plus `ASTERA_HTTP_STATUS`, `ASTERA_HTTP_ERROR`, `ASTERA_HTTP_CODE`, and
`ASTERA_HTTP_TRUNCATED`; generated dialplan branches on `ASTERA_HTTP_STATUS`.

Secret metadata must use `env:ASTERA_IVR_SECRET_<NAME>` in
`ivr_http_secret_refs.provider_ref`. Provision the corresponding variable in
`/etc/astera/ivr-http.env`, for example:

```text
ASTERA_IVR_SECRET_CUSTOMER_PASSWORD=<secret>
```

The non-secret runtime flags belong in `/etc/astera/astera.env`:

```text
ASTERA_IVR_HTTP_RUNTIME_ENABLED=1
ASTERA_IVR_HTTP_AGI_PATH=/var/lib/asterisk/agi-bin/astera_http_operation.php
```

Keep `/etc/astera/ivr-http.env` owned by `root:asterisk` mode `0640`. The AGI reads it for each
operation, so secret rotation does not require dialplan regeneration or an Asterisk restart. Install
the AGI root-owned mode `0755`, with its isolated root-owned runtime library under
`/usr/share/astera/agi`. The Asterisk account does not need access to the protected web application
configuration directory. Missing or malformed references are rejected. Syslog audit records
only identifiers, result/error code, HTTP status, and duration—never parameters, URL, secret, or
response body. Preview remains `PREVIEW-ONLY` only when the enabled executable cannot be validated.

## Version workflow

Context create, rename, duplicate and delete operations edit only the browser's unpublished working
document. Saving validates the complete project and transactionally writes a new immutable version;
previous versions are never modified.
