#!/bin/sh
# Diagnóstico temporário: serve o log de inicialização em :8080 enquanto o boot roda.
LOG=/tmp/start.log
: > $LOG
mkdir -p /tmp/diag
cat > /tmp/diag/index.php <<'PHP'
<?php header('Content-Type: text/plain'); readfile('/tmp/start.log');
PHP
php -S 0.0.0.0:8080 -t /tmp/diag >/dev/null 2>&1 &
DIAG=$!
{
echo "start $(date)"; id; pwd
php -r 'try{$p=new PDO("mysql:host=".getenv("DB_HOST").";port=".getenv("DB_PORT"),getenv("DB_USERNAME"),getenv("DB_PASSWORD"));$p->exec("CREATE DATABASE IF NOT EXISTS `".getenv("DB_DATABASE")."` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");echo "db ok\n";}catch(Exception $e){echo $e->getMessage()."\n";exit(1);}'
echo "rc=$?"; date
timeout 60 php artisan config:clear; echo "config:clear rc=$?"; date
timeout 120 php artisan migrate --force; echo "migrate rc=$?"; date
} >> $LOG 2>&1
if grep -q "migrate rc=0" $LOG; then
  kill $DIAG; sleep 1
  # Agendador (recorrências, faturas com quitação automática, notificações). As recorrências são
  # geradas já na subida, porque a rotina diária pode ter sido perdida enquanto o serviço estava fora.
  timeout 120 php artisan recorrencias:gerar || echo "recorrencias:gerar falhou"
  ( while true; do php artisan schedule:work; sleep 60; done ) &
  echo "starting server" >> $LOG
  exec php artisan serve --host=0.0.0.0 --port=8080
fi
wait $DIAG
