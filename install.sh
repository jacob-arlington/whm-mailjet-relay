#!/usr/bin/env bash
set -euo pipefail

if [[ $EUID -ne 0 ]]; then
    printf '%s\n' 'Run this installer as root on the intended WHM server.' >&2
    exit 1
fi

source_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
cpanel=/usr/local/cpanel
state=/var/cpanel/mailjet-relay
addon=/var/cpanel/addons/MailjetRelay
entry=$cpanel/whostmgr/docroot/cgi/addons/MailjetRelay
hook=$cpanel/scripts/prebuildeximconf
local_config=/etc/exim.conf.local
live_config=/etc/exim.conf

for path in "$state" "$addon" "$entry" "$hook" /var/cpanel/apps/MailjetRelay.conf; do
    if [[ -e $path || -L $path ]]; then
        printf 'Existing installation or hook found at %s. Use the upgrade instructions.\n' "$path" >&2
        exit 1
    fi
done

"$cpanel/3rdparty/bin/php" -l "$source_dir/index.php"
"$cpanel/3rdparty/bin/php" -r 'foreach (["curl", "posix", "session"] as $ext) { if (!extension_loaded($ext)) exit(1); }'
getent group mail >/dev/null
test -f "$local_config" -a -f "$live_config" -a -f /etc/exim_smtp2go
umask 077
backup=$(mktemp -d /root/whm-mailjet-relay-backup.XXXXXX)
cp -p "$local_config" "$live_config" "$backup/"
printf 'Private backup directory: %s\n' "$backup"
python3 "$source_dir/stage-exim.py" "$local_config" "$backup/candidate"
if ! "$cpanel/scripts/buildeximconf" --local="$backup/candidate" >"$backup/preview.log" 2>&1; then
    printf 'Exim preview failed. See the private log in %s.\n' "$backup" >&2
    exit 1
fi

install -d -m 0750 -o root -g mail "$state"
install -d -m 0700 "$state/sessions"
install -m 0640 -o root -g mail /dev/null "$state/routes"
install -d -m 0755 "$addon" "$entry"
install -m 0644 "$source_dir/index.php" "$addon/index.php"
ln -s "$addon/index.php" "$entry/index.php"
install -m 0755 "$source_dir/prebuildeximconf" "$hook"
install -m 0644 "$backup/candidate" "$state/exim.conf.local.new"
mv -T "$state/exim.conf.local.new" "$local_config"

if ! "$cpanel/scripts/buildeximconf" >"$backup/build.log" 2>&1 ||
   ! /usr/sbin/exim -bP router mailjet_relay_router >/dev/null ||
   ! "$cpanel/scripts/restartsrv_exim" >"$backup/restart.log" 2>&1; then
    cp -p "$backup/exim.conf.local" "$local_config"
    cp -p "$backup/exim.conf" "$live_config"
    unlink "$hook"
    "$cpanel/scripts/restartsrv_exim" >>"$backup/restart.log" 2>&1 || true
    printf 'Exim installation failed. Original files restored. See %s.\n' "$backup" >&2
    exit 1
fi
"$cpanel/bin/register_appconfig" "$source_dir/MailjetRelay.conf"
printf '%s\n' 'Open WHM → Plugins → Mailjet Relay. All domains start disabled.'
