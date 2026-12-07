#!/bin/sh
set -e

: "${RAILWAY_VOLUME_PATH:=/data}"
: "${APACHE_PORT:=8080}"
: "${APACHE_DOCUMENT_ROOT:=/app/web}"

# Persistent writable directories on the mounted volume.
mkdir -p "$RAILWAY_VOLUME_PATH/files" "$RAILWAY_VOLUME_PATH/private" "$RAILWAY_VOLUME_PATH/config-sync"
chmod 0775 "$RAILWAY_VOLUME_PATH/files" "$RAILWAY_VOLUME_PATH/private" "$RAILWAY_VOLUME_PATH/config-sync"

# Link them into the Drupal file structure.
rm -rf /app/web/sites/default/files
ln -sfn "$RAILWAY_VOLUME_PATH/files" /app/web/sites/default/files
mkdir -p /app/web/sites/default
ln -sfn "$RAILWAY_VOLUME_PATH/private" /app/private
ln -sfn "$RAILWAY_VOLUME_PATH/config-sync" /app/config/sync

# Apache must listen on Railway's assigned PORT.
: "${PORT:=$APACHE_PORT}"
if [ -f /etc/apache2/ports.conf ]; then
  sed -i "s/^Listen .*/Listen ${PORT}/" /etc/apache2/ports.conf
fi
sed -i "s/<VirtualHost \*:80>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf

# One-time installation marker lives on the volume.
INSTALL_MARKER="$RAILWAY_VOLUME_PATH/installed.txt"
if [ ! -f "$INSTALL_MARKER" ]; then
  echo "First boot: Drupal will be installed by the deploy step."
fi

exec apache2-foreground
