#!/bin/bash
set -euo pipefail

STAGE="$(cd "$(dirname "$0")/.." && pwd)"
LIVE=/home/bitnami/video-search
PLUGIN=/opt/bitnami/wordpress/wp-content/mu-plugins/dhd-prayer-search.php
NODE=/home/bitnami/.nvm/versions/node/v22.23.3/bin/node
PHP=/opt/bitnami/php/bin/php
BACKUP="/home/bitnami/prophetic-search-backup-$(date +%Y%m%d-%H%M%S)"

cd "$LIVE"
for source in prayer-search.js prophetic-index.js; do
    "$NODE" --check "$STAGE/$source"
done
"$PHP" -l "$STAGE/wordpress/prayer-search.php"
mkdir -m 700 "$BACKUP"
cp -p server.js prayer-search.js "$BACKUP/"
sudo -n cp -p "$PLUGIN" "$BACKUP/dhd-prayer-search.php"
if [[ -f prophetic-index.js ]]; then cp -p prophetic-index.js "$BACKUP/"; fi
cp -p server.js "$STAGE/server.production.js"
"$NODE" - "$STAGE/server.production.js" <<'NODE'
const fs = require('fs');
const filename = process.argv[2];
let text = fs.readFileSync(filename, 'utf8');
const old = "app.use('/api/prayer', createPrayerRouter({ s3, token: process.env.PRAYER_SEARCH_TOKEN, bucket: BUCKET }));";
const replacement = "app.use('/api/prayer', createPrayerRouter({ s3, token: process.env.PRAYER_SEARCH_TOKEN, bucket: BUCKET, sources: require('./prophetic-index').SOURCES }));";
if (text.includes(replacement)) process.exit(0);
if (text.split(old).length !== 2) throw new Error('Expected exactly one private router registration; deploy aborted');
fs.writeFileSync(filename, text.replace(old, replacement));
NODE
"$NODE" --check "$STAGE/server.production.js"
rollback() {
    cp -p "$BACKUP/server.js" "$LIVE/server.js"
    cp -p "$BACKUP/prayer-search.js" "$LIVE/prayer-search.js"
    sudo -n cp -p "$BACKUP/dhd-prayer-search.php" "$PLUGIN"
    if [[ -f "$BACKUP/prophetic-index.js" ]]; then cp -p "$BACKUP/prophetic-index.js" "$LIVE/prophetic-index.js"; fi
    sudo -n systemctl restart video-search
    printf 'Rolled back from %s\n' "$BACKUP"
}
trap rollback ERR
install -m 644 "$STAGE/prophetic-index.js" "$LIVE/prophetic-index.js"
install -m 644 "$STAGE/prayer-search.js" "$LIVE/prayer-search.js"
install -m 644 "$STAGE/server.production.js" "$LIVE/server.js"
sudo -n install -m 644 -o bitnami -g daemon "$STAGE/wordpress/prayer-search.php" "$PLUGIN"
sudo -n systemctl restart video-search
systemctl is-active --quiet video-search
trap - ERR
printf 'Deployed. Backup: %s\n' "$BACKUP"