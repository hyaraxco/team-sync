#!/usr/bin/env bash
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
backend="${root}/team-sync-be"
guard="${backend}/scripts/e2e-prepare-be-guard.sh"
tmp="$(mktemp -d "${TMPDIR:-/tmp}/teamsync-e2e-guard.XXXXXXXX")"
trap 'rm -rf "${tmp}"' EXIT
tmp="$(cd "${tmp}" && pwd -P)"
export TMPDIR="${tmp}"

expect_refusal() {
  if "$@"; then echo "Expected refusal: $*" >&2; exit 1; fi
}

expect_refusal bash "${guard}" "${tmp}/missing.yml"
expect_refusal bash "${guard}" "${backend}/docker-compose.yml"
expect_refusal bash "${guard}" "${backend}/e2e/altered.yml"

guard_root="${tmp}/backend"
mkdir -p "${guard_root}/scripts" "${guard_root}/e2e"
cp "${guard}" "${guard_root}/scripts/e2e-prepare-be-guard.sh"
cp "${backend}/e2e/docker-compose.e2e.yml" "${guard_root}/e2e/docker-compose.e2e.yml"
bash "${guard_root}/scripts/e2e-prepare-be-guard.sh" "${guard_root}/e2e/docker-compose.e2e.yml"
printf '\n# altered definition\n' >> "${guard_root}/e2e/docker-compose.e2e.yml"
expect_refusal bash "${guard_root}/scripts/e2e-prepare-be-guard.sh" "${guard_root}/e2e/docker-compose.e2e.yml"

cp "${backend}/e2e/docker-compose.e2e.yml" "${tmp}/copy.yml"
expect_refusal bash "${guard}" "${tmp}/copy.yml"

fixture="${tmp}/fixture workspace"
fake_bin="${tmp}/bin"
log="${tmp}/docker.log"
mkdir -p "${fake_bin}" "${fixture}/team-sync-fe/e2e" "${fixture}/team-sync-fe/scripts" \
    "${fixture}/team-sync-be/e2e" "${fixture}/team-sync-be/scripts"
cp "${root}"/team-sync-fe/e2e/{preflight,compose,target}.mjs "${fixture}/team-sync-fe/e2e/"
cp "${root}/team-sync-fe/scripts/e2e-prepare-be.sh" "${fixture}/team-sync-fe/scripts/"
cp "${guard}" "${fixture}/team-sync-be/scripts/"
cp "${backend}"/e2e/{docker-compose.e2e.yml,assert-isolated-config.php} "${fixture}/team-sync-be/e2e/"

compose_file="${fixture}/team-sync-be/e2e/docker-compose.e2e.yml"
wrapper="${fixture}/team-sync-fe/scripts/e2e-prepare-be.sh"
cat > "${fake_bin}/docker" <<'FAKE'
#!/usr/bin/env bash
set -euo pipefail
printf '%s\n' "$*" >> "$FIXTURE_DOCKER_CALLS"
case "$1" in
    context)
        [[ $2 == inspect && $3 == --format && $4 == '{{.Endpoints.docker.Host}}' ]] || exit 97
        case "${5:-} ${6:-}" in
            ' ') printf 'unix:///current-local.sock\n' ;;
            '-- remote-test') printf 'ssh://remote.invalid\n' ;;
            *) exit 97 ;;
        esac
        ;;
    inspect)
        case "$*" in
            *project.config_files*) printf '%s\n%s\n' "${FIXTURE_LABEL:-$FIXTURE_COMPOSE}" fixture-hash ;;
            *State.Health*) printf 'healthy\n' ;;
            *) exit 97 ;;
        esac
        ;;
    compose)
        [[ ${2:-} == --env-file && ${3:-} == /dev/null && ${4:-} == -p && ${5:-} == teamsync-e2e-reset &&
           ${6:-} == -f && ${7:-} == "$FIXTURE_COMPOSE" && $PWD == "${FIXTURE_COMPOSE%/e2e/*}" ]] || exit 97
        shift 7
        printf '%s\n' "$*" >> "$FIXTURE_LOG"
        case "$*" in
            'ps --all --quiet') if [[ -n ${FIXTURE_LABEL:-} ]]; then printf 'foreign-web\n'; fi ;;
            'up -d mysql redis meilisearch web') ;;
            'ps -q '*) printf '%s-id\n' "$3" ;;
            'ps --status running --quiet web') printf 'web-id\n' ;;
            'config --hash web') printf 'web fixture-hash\n' ;;
            'port web 80') printf '127.0.0.1:8002\n' ;;
            'exec -T web php e2e/assert-isolated-config.php')
                env -i PATH="$PATH" APP_CONFIG_CACHE="${FIXTURE_CACHE_PATH:-/tmp/teamsync-e2e-config.php}" \
                    FIXTURE_CACHED="${FIXTURE_CACHED:-0}" FIXTURE_BAD_SETTING="${FIXTURE_BAD_SETTING:-}" \
                    php e2e/assert-isolated-config.php
                ;;
            'exec -T web php artisan '*) : ;;
            *) exit 97 ;;
        esac
        ;;
    *) echo "Unexpected fake Docker invocation: $*" >&2; exit 97 ;;
esac
FAKE
chmod +x "${fake_bin}/docker"

# Provide only Laravel's config-loading boundary; no framework, endpoint, or database is used.
mkdir -p "${fixture}/team-sync-be/"{vendor,bootstrap/cache}
cat > "${fixture}/team-sync-be/bootstrap/cache/config.php" <<'PHP'
<?php
return ['database' => ['default' => 'persistent-db.invalid'], 'scout' => ['driver' => 'persistent-search.invalid']];
PHP
cat > "${fixture}/team-sync-be/vendor/autoload.php" <<'PHP'
<?php
namespace Illuminate\Foundation\Bootstrap;

class LoadEnvironmentVariables {
    public function bootstrap($app) {}
}

class LoadConfiguration {
    public function bootstrap($app) {
        $app['config'] = new class {
            public function get($key) {
                $mysql = ['driver' => 'mysql', 'host' => 'mysql', 'port' => 3306,
                    'database' => 'teamsync_e2e', 'username' => 'teamsync_e2e'];
                $bad = getenv('FIXTURE_BAD_SETTING');
                if ($bad === 'mysql') $mysql['host'] = 'persistent-db.invalid';
                if ($bad === 'db-url') $mysql['url'] = 'mysql://persistent-db.invalid/wrong_database';
                return match ($key) {
                    'app.env' => 'testing',
                    'database.default', 'queue.connections.database.connection' => 'mysql',
                    'database.connections.mysql' => $mysql,
                    'queue.default', 'queue.connections.database.driver' => 'database',
                    'cache.default', 'cache.stores.redis.driver' => 'redis',
                    'cache.stores.redis.connection' => 'cache',
                    'database.redis.cache' => ['host' => 'redis', 'port' => 6379, 'database' => 1,
                        'url' => $bad === 'redis' ? 'redis://persistent-cache.invalid' : null],
                    'scout.driver' => 'meilisearch',
                    'scout.meilisearch.host' => $bad === 'search' ? 'http://persistent-search.invalid:7700' : 'http://meilisearch:7700',
                };
            }
        };
    }
}
PHP
cat > "${fixture}/team-sync-be/bootstrap/app.php" <<'PHP'
<?php
return new class extends ArrayObject {
    public function getCachedConfigPath() { return getenv('APP_CONFIG_CACHE'); }
    public function configurationIsCached() {
        return getenv('FIXTURE_CACHED') === '1' && is_file('bootstrap/cache/config.php');
    }
};
PHP

run_wrapper() {
    env -i PATH="${fake_bin}:${PATH}" TMPDIR="${tmp}" DOCKER_HOST=unix:///fake-do-not-connect.sock \
        FIXTURE_COMPOSE="${compose_file}" FIXTURE_LOG="${log}" FIXTURE_DOCKER_CALLS="${tmp}/docker-calls.log" "$@" bash "${wrapper}"
}

expect_clean_refusal() {
    : > "${tmp}/docker-calls.log"
    : > "${log}"
    expect_refusal run_wrapper "$@"
    [[ ! -s "${tmp}/docker-calls.log" ]] || { echo 'Docker was called before target refusal.' >&2; exit 1; }
}

for url in http://127.0.0.1:8000/api/v1 http://127.0.0.1:8001/api/v1 https://persistent.invalid/api/v1; do
    expect_clean_refusal VITE_API_BASE_URL="${url}"
done
expect_clean_refusal E2E_FE_BASE_URL=http://127.0.0.1:5173
expect_clean_refusal E2E_BE_DIR="${backend}"
expect_clean_refusal E2E_BE_COMPOSE_CMD="php"
expect_clean_refusal DOCKER_HOST=tcp://remote.invalid:2375

: > "${tmp}/docker-calls.log"
expect_refusal run_wrapper DOCKER_CONTEXT=remote-test
[[ $(cat "${tmp}/docker-calls.log") == 'context inspect --format {{.Endpoints.docker.Host}} -- remote-test' ]]

printf '\n# altered definition\n' >> "${compose_file}"
expect_clean_refusal
cp "${backend}/e2e/docker-compose.e2e.yml" "${compose_file}"

: > "${log}"
run_wrapper E2E_PREPARE_PREFLIGHT_ONLY=1
[[ ! -s "${log}" ]]
expect_refusal run_wrapper FIXTURE_LABEL=/foreign/checkout/docker-compose.e2e.yml
[[ $(cat "${log}") == 'ps --all --quiet' ]]

expected_before_reset=$'ps --all --quiet\nup -d mysql redis meilisearch web\nps -q mysql\nps -q redis\nps -q meilisearch\nps --status running --quiet web\nconfig --hash web\nport web 80\nexec -T web php e2e/assert-isolated-config.php'
for scenario in FIXTURE_BAD_SETTING=mysql FIXTURE_BAD_SETTING=db-url FIXTURE_BAD_SETTING=redis \
    FIXTURE_BAD_SETTING=search FIXTURE_CACHED=1 FIXTURE_CACHE_PATH=bootstrap/cache/config.php; do
    : > "${log}"
    expect_refusal run_wrapper "${scenario}"
    [[ $(cat "${log}") == "${expected_before_reset}" ]] || { echo "Unexpected calls for ${scenario}" >&2; exit 1; }
done

: > "${log}"
run_wrapper
[[ $(head -n 11 "${log}") == "${expected_before_reset}"$'\nexec -T web php artisan migrate:fresh\nexec -T web php artisan cache:clear' ]]
echo 'E2E reset guard checks passed (fake Docker only).'

