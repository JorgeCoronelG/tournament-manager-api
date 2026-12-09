#!/bin/sh
set -e
# Repara archivos de root que hayan quedado en el volumen (por un artisan ejecutado como root).
# storage/app no se toca: ahí se guardan fotos y archivos que crecen con el tiempo.
# Los comandos artisan manuales deben ejecutarse con: docker exec -u www-data <contenedor> php artisan ...
mkdir -p /var/www/html/storage/framework/cache/data /var/www/html/storage/framework/sessions /var/www/html/storage/framework/views /var/www/html/storage/logs
chown -R www-data:www-data /var/www/html/storage/framework /var/www/html/storage/logs /var/www/html/bootstrap/cache
exec "$@"
