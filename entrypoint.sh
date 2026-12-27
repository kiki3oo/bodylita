#!/bin/sh
set -e
mkdir -p /data/outbox
# Le stock n'est écrit qu'au tout premier démarrage : un redéploiement ne le remet jamais à 10.
[ -f /data/stock.json ] || echo "{\"units\":${INITIAL_STOCK:-10}}" > /data/stock.json
chown -R www-data:www-data /data && chmod 750 /data
php /app/render.php
setpriv --reuid=www-data --regid=www-data --clear-groups /app/sync.sh &
exec apache2-foreground
