#!/bin/sh
# Keeps the inbox importer running (use with nohup, screen, or a systemd service).
cd "$(dirname "$0")"
while true; do
  php artisan inbox:import --watch
  sleep 10
done
