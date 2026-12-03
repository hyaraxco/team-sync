<?php

use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';

$refuse = static function (string $target): never {
    fwrite(STDERR, "Refusing E2E backend: unsafe {$target}.\n");
    exit(1);
};

if ($app->getCachedConfigPath() !== '/tmp/teamsync-e2e-config.php' || $app->configurationIsCached()) {
    $refuse('Laravel config cache');
}

(new LoadEnvironmentVariables)->bootstrap($app);
(new LoadConfiguration)->bootstrap($app);
$config = $app['config'];

$mysql = $config->get('database.connections.mysql');
if ($config->get('app.env') !== 'testing'
    || $config->get('database.default') !== 'mysql'
    || ($mysql['driver'] ?? null) !== 'mysql'
    || ($mysql['host'] ?? null) !== 'mysql'
    || (string) ($mysql['port'] ?? '') !== '3306'
    || ($mysql['database'] ?? null) !== 'teamsync_e2e'
    || ($mysql['username'] ?? null) !== 'teamsync_e2e'
    || ! empty($mysql['url']) || ! empty($mysql['unix_socket'])
    || isset($mysql['read']) || isset($mysql['write'])) {
    $refuse('MySQL target');
}

if ($config->get('queue.default') !== 'database'
    || $config->get('queue.connections.database.driver') !== 'database'
    || ! in_array($config->get('queue.connections.database.connection'), [null, 'mysql'], true)) {
    $refuse('queue database target');
}

if ($config->get('cache.default') !== 'redis'
    || $config->get('cache.stores.redis.driver') !== 'redis'
    || $config->get('cache.stores.redis.connection') !== 'cache') {
    $refuse('cache store');
}

$redis = $config->get('database.redis.cache');
if (($redis['host'] ?? null) !== 'redis' || (string) ($redis['port'] ?? '') !== '6379'
    || (string) ($redis['database'] ?? '') !== '1' || ! empty($redis['url'])) {
    $refuse('Redis target');
}

if ($config->get('scout.driver') !== 'meilisearch'
    || $config->get('scout.meilisearch.host') !== 'http://meilisearch:7700') {
    $refuse('Meilisearch target');
}
