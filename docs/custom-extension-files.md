# Department custom extensions

Each generated `from-<code>` context ends with these server-side includes:

```asterisk
#tryinclude astera-ivr-routes/dept_<code>.conf
#tryinclude "/etc/asterisk/from-<code>_custom.conf"
```

The Visual IVR publisher owns only `astera-ivr-routes/dept_<code>.conf`. Administrators
own `/etc/asterisk/from-<code>_custom.conf`; the panel has no upload or write API for it.
The generator and installer create a missing custom file as `root:asterisk` with mode
`0640`, but never replace or truncate an existing file.

Lines in the custom file are parsed in the enclosing `from-<code>` context. Do not add
a context header. For department `120`, edit the file over an administrative SSH
session:

```asterisk
exten => _2000,1,Goto(astera-vivr-example,_2000,1)
```

Then apply it without regenerating the panel configuration:

```sh
asterisk -rx "dialplan reload"
asterisk -rx "dialplan show from-120"
```

`#tryinclude` permits a missing file and does not prevent Asterisk from starting.
A syntax error inside an existing custom file is reported by Asterisk during reload;
validate and correct the file if the new extension does not appear.
