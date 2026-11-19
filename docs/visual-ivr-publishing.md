# Visual IVR publishing

Publishing always uses a saved immutable `ivr_versions.version_id`. It never accepts
uploaded dialplan text. The server loads the tenant-owned version, compiles it for
Asterisk 13 or 22, runs a structural preflight, checks active context-name conflicts,
and writes the artifact with a lock, temporary file, SHA-256 verification, and atomic
rename. It also persists tenant-scoped entry routes and atomically generates
`/etc/asterisk/astera-ivr-routes/dept_<code>.conf`.

## Artifact convention

Default directory:

`/etc/asterisk/astera-ivr-published`

File name:

`dept_<department-code>_project_<project-slug>_v<version>_asterisk<13|22>.conf`

Set `ASTERA_IVR_PUBLISH_DIR` for installations that use another server-side directory.
The UI displays the absolute path, checksum, entry context, include line, and complete
artifact after a successful test publish.

Provision the directory outside the web application with owner `astera-panel`, group
`asterisk`, and mode `2750`. The setgid bit makes atomically renamed artifacts inherit
the `asterisk` group; generated files use mode `0640`. Grant the PHP worker traverse-only
access to `/etc/asterisk` without making the other configuration files world-readable.

## Department context integration

Generated `from-<code>` contexts contain:

`#tryinclude astera-ivr-routes/dept_<code>.conf`

They also include the separate administrator-owned
`/etc/asterisk/from-<code>_custom.conf` after the Visual IVR routes. Publishing never
writes that custom file. See `docs/custom-extension-files.md` for its SSH-only workflow.

The route file contains explicit stubs, for example:

`exten => _2000,1,Goto(astera-vivr-2abaca4911-p5v7-main-0d6e4079,_2000,1)`

Publishing a new version of the same project deactivates its old entry routes. Publishing
a different active project with the same entry pattern is rejected. Route files are
checksum-audited and replaced atomically. A database failure restores the previous route
file. The rollback API deactivates that publish's entries and regenerates the department
route file.

The immutable artifact must still be included once from the administrator-owned global
dialplan area, for example:

`#include "/etc/asterisk/astera-ivr-published/dept_acme_project_welcome_v3_asterisk22.conf"`

Publish and rollback do not reload Asterisk. Run `asterisk -rx "dialplan reload"` in a
maintenance window, then verify both contexts:

1. `asterisk -rx "dialplan show from-<code>"`
2. `asterisk -rx "dialplan show <entry-context>"`

Migration `068_visual_ivr_publish_artifacts.sql` stores immutable artifact audit data.
Migration `069_visual_ivr_department_routes.sql` adds route audit fields and the
tenant-scoped `ivr_published_entries` conflict/visibility map.
