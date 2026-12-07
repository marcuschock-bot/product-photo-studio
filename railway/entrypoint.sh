#!/bin/sh
set -e

: "${RAILWAY_VOLUME_PATH:=/data}"
: "${APACHE_DOCUMENT_ROOT:=/app/web}"
: "${PORT:=8080}"

# Initialize persistent directories on the volume. Apache runs as www-data,
# so the worker must own and be able to write these paths.
mkdir -p "$RAILWAY_VOLUME_PATH/files" \
  "$RAILWAY_VOLUME_PATH/private" \
  "$RAILWAY_VOLUME_PATH/config-sync"
chown -R www-data:www-data "$RAILWAY_VOLUME_PATH"
chmod 0775 "$RAILWAY_VOLUME_PATH/files" \
  "$RAILWAY_VOLUME_PATH/private" \
  "$RAILWAY_VOLUME_PATH/config-sync"

# Public uploads: replace the default dir with the volume-backed one.
rm -rf /app/web/sites/default/files
mkdir -p /app/web/sites/default
ln -sfn "$RAILWAY_VOLUME_PATH/files" /app/web/sites/default/files
chown -h www-data:www-data /app/web/sites/default/files

# Private files and config sync: create parent directories BEFORE linking.
mkdir -p /app/private
mkdir -p /app/config
ln -sfn "$RAILWAY_VOLUME_PATH/private" /app/private
ln -sfn "$RAILWAY_VOLUME_PATH/config-sync" /app/config/sync
chown -h www-data:www-data /app/private /app/config/sync

# Verify the Apache worker can actually write the paths it needs. Run the
# checks as www-data so a permissions failure fails the boot loudly.
runuser -u www-data -- test -w "$RAILWAY_VOLUME_PATH/files"
runuser -u www-data -- test -w "$RAILWAY_VOLUME_PATH/private"
runuser -u www-data -- test -w "$RAILWAY_VOLUME_PATH/config-sync"
runuser -u www-data -- test -w /app/web/sites/default/files

# Apache must listen on Railway's assigned PORT.
if [ -f /etc/apache2/ports.conf ]; then
  sed -i "s/^Listen .*/Listen ${PORT}/" /etc/apache2/ports.conf
fi
sed -i "s/<VirtualHost \*:80>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf

# The Apache PHP module requires prefork, including on restored image layers.
a2dismod -q mpm_event mpm_worker
a2enmod -q mpm_prefork
apache2ctl configtest

exec apache2-foreground
