#!/usr/bin/env bash
set -euo pipefail
[[ $# -ge 6 && $1 == exec && $2 == -T && $3 == web && $4 == php && $5 == artisan && $6 == queue:work ]] || exit 64
shift 6
for arg in "$@"; do
    case "$arg" in --once|--queue=default,meetings|--tries=1|--timeout=600|--stop-when-empty) ;; *) exit 64 ;; esac
done
[[ ${APP_ENV:-} == testing && ${DB_CONNECTION:-} == sqlite && ${DB_DATABASE:-} == /scratch/database.sqlite && ${QUEUE_CONNECTION:-} == sync ]] || exit 65
[[ -f $DB_DATABASE && ! -L $DB_DATABASE && -z ${DB_URL:-} ]] || exit 65
cd /source/team-sync-be
exec php artisan queue:work "$@"
