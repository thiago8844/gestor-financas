#!/bin/sh
# Ponto de entrada do container: ignora o startCommand do Railway e mantém a lógica no repositório.
set -x
php -r 'try{$p=new PDO("mysql:host=".getenv("DB_HOST").";port=".getenv("DB_PORT"),getenv("DB_USERNAME"),getenv("DB_PASSWORD"));$p->exec("CREATE DATABASE IF NOT EXISTS `".getenv("DB_DATABASE")."` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");echo "db ok\n";}catch(Exception $e){echo $e->getMessage()."\n";exit(1);}' || exit 1
php artisan config:clear
php artisan migrate --force || exit 1
echo "starting server on 0.0.0.0:8080"
exec php artisan serve --host=0.0.0.0 --port=8080
