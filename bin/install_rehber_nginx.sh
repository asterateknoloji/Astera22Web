#!/usr/bin/env bash
set -Eeuo pipefail

config="${1:-/etc/nginx/sites-available/astera}"
network="${PROVISION_NETWORK:-${ASTERA_PHONEBOOK_NETWORK:-192.168.181.0/24}}"
backup="${config}.rehber-backup-$(date +%Y%m%d-%H%M%S)"
marker="# ASTERA YEALINK PHONEBOOK"

[[ $EUID -eq 0 ]] || { echo "Root yetkisi gerekli." >&2; exit 1; }
[[ -f "$config" ]] || { echo "Nginx site dosyasi bulunamadi: $config" >&2; exit 1; }
[[ "$network" =~ ^([0-9]{1,3}\.){3}[0-9]{1,3}/([0-9]|[12][0-9]|3[0-2])$ ]] \
    || { echo "Gecersiz ag maskesi: $network" >&2; exit 1; }

php_socket="$(grep -Eo 'unix:/[^; ]+' "$config" | head -n1 || true)"
if [[ -z "$php_socket" ]]; then
    for candidate in /run/php/php8.3-fpm-astera.sock /run/php/php8.3-fpm.sock /run/php/php-fpm.sock; do
        if [[ -S "${candidate#unix:}" || -S "$candidate" ]]; then
            php_socket="unix:${candidate#unix:}"
            php_socket="${php_socket#unix:unix:}"
            [[ "$php_socket" == unix:* ]] || php_socket="unix:$php_socket"
            break
        fi
    done
fi
[[ -n "$php_socket" ]] || { echo "PHP-FPM socket bulunamadi." >&2; exit 1; }

cp -a "$config" "$backup"
install -d -o astera-panel -g astera-panel -m 0755 /var/www/astera/rehber

python3 - "$config" "$network" "$marker" "$php_socket" <<'PY'
import pathlib
import re
import sys

path = pathlib.Path(sys.argv[1])
network = sys.argv[2]
marker = sys.argv[3]
php_socket = sys.argv[4]
text = path.read_text(encoding="utf-8")

if marker in text:
    print("Rehber Nginx blogu zaten mevcut.")
    raise SystemExit(0)

location = f"""    {marker}
    location ~ ^/rehber/(?:([A-Za-z0-9_-]+)/)?rehber\\.xml$ {{
        allow {network};
        deny all;
        include fastcgi_params;
        fastcgi_pass {php_socket};
        fastcgi_param SCRIPT_FILENAME /var/www/astera/rehber/index.php;
        fastcgi_param QUERY_STRING dept=$1;
        add_header Cache-Control 'public, max-age=60' always;
    }}

"""

text = re.sub(
    r"    # ASTERA YEALINK PHONEBOOK\n    location ~ \^/rehber/\(\?:\(\[A-Za-z0-9_-\]\+\)/\)\?rehber\\.xml\$ \{.*?\n    \}\n\n",
    "",
    text,
    count=0,
    flags=re.S,
)

provision_tail = re.compile(
    r"(    # ASTERA AUTOPROVISION\n    location \^~ /provision/ \{.*?\n    \}\n)(\n    location / \{)",
    re.S,
)
if not provision_tail.search(text):
    raise SystemExit("Provision blogu bulunamadi; Nginx sablonu beklenenden farkli")

text, count = provision_tail.subn(r"\1\n" + location + r"\2", text, count=0)
if count < 1:
    raise SystemExit("Rehber blogu provision sonrasina eklenemedi")

if "listen [::]:80 default_server;" in text and not re.search(
    r"listen \[::\]:80 default_server;\n    root /var/www/astera;",
    text,
):
    text = re.sub(
        r"(listen \[::\]:80 default_server;\n    server_name [^\n]+\n)",
        r"\1    root /var/www/astera;\n    index index.php;\n",
        text,
        count=1,
    )

path.write_text(text, encoding="utf-8")
print(f"Rehber blogu {count} server bloguna eklendi.")
PY

if ! nginx -t; then
    cp -a "$backup" "$config"
    nginx -t
    echo "Nginx dogrulamasi basarisiz; eski ayar geri yuklendi." >&2
    exit 1
fi

systemctl reload nginx
echo "Yealink rehber URL etkin: /rehber/rehber.xml (ag: $network)"