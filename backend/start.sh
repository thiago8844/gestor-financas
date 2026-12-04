#!/bin/sh
# Boot do container: cria o banco se preciso, limpa config, migra e sobe o servidor.
# A saída dos passos de preparação vai para arquivo e é exibida depois: no Railway,
# escrever direto no pipe de logs travou o boot (502).
LOG=/tmp/start.log
: > "$LOG"
{
php -r 'try{$p=new PDO("mysql:host=".getenv("DB_HOST").";port=".getenv("DB_PORT"),getenv("DB_USERNAME"),getenv("DB_PASSWORD"));$p->exec("CREATE DATABASE IF NOT EXISTS `".getenv("DB_DATABASE")."` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");echo "db ok\n";}catch(Exception $e){echo $e->getMessage()."\n";exit(1);}' || exit 1
php artisan config:clear
php artisan migrate --force || exit 1
} > "$LOG" 2>&1 < /dev/null
rc=$?
cat "$LOG"
[ $rc -eq 0 ] || exit $rc
exec php artisan serve --host=0.0.0.0 --port=8080
