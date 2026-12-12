<?php

namespace App\Support;

/**
 * Where the app keeps its state, as this request's configuration says:
 * on the Cipi server (MariaDB, Valkey, its disk) or on AWS (RDS,
 * ElastiCache, SQS, S3, SES). It names services, never endpoints.
 *
 * `cipi.yml` moves them: aws.database → RDS, aws.cache → ElastiCache
 * (and the sessions with `sessions: true`), aws.queues → SQS,
 * aws.storage → S3, aws.mail → SES. Cipi writes the .env; nothing here
 * changes with them.
 */
final class Backends
{
    /**
     * @return array<string, array{service: string, on_aws: bool, detail: string|null}>
     */
    public static function describe(): array
    {
        $db = (string) config('database.default');
        $cacheStore = (string) config('cache.default');
        $session = (string) config('session.driver');
        $queue = (string) config('queue.default');
        $disk = (string) config('filesystems.default');
        $mailer = (string) config('mail.default');

        return [
            'database' => self::database($db),
            'cache' => self::cache($cacheStore),
            'sessions' => self::sessions($session),
            'queue' => self::queue($queue),
            'files' => config("filesystems.disks.{$disk}.driver") === 's3'
                ? self::entry('Amazon S3', true, $disk)
                : self::entry("the server's disk", false, $disk),
            'mail' => config("mail.mailers.{$mailer}.transport") === 'ses'
                ? self::entry('Amazon SES', true, $mailer)
                : self::entry($mailer === '' ? '—' : $mailer, false, null),
        ];
    }

    /**
     * @return array{service: string, on_aws: bool, detail: string|null}
     */
    private static function database(string $connection): array
    {
        $driver = (string) config("database.connections.{$connection}.driver");

        if ($driver === 'sqlite') {
            return self::entry('SQLite (a file: not for Lambda)', false, $driver);
        }

        $host = (string) config("database.connections.{$connection}.host");

        return self::isAws($host, '.rds.amazonaws.com')
            ? self::entry('Amazon RDS', true, $driver)
            : self::entry('the Cipi server', false, $driver);
    }

    /**
     * @return array{service: string, on_aws: bool, detail: string|null}
     */
    private static function cache(string $store): array
    {
        if (config("cache.stores.{$store}.driver") !== 'redis') {
            return self::entry(match ((string) config("cache.stores.{$store}.driver")) {
                'database' => "the database's cache table",
                'file' => 'files (not shared with Lambda)',
                default => (string) config("cache.stores.{$store}.driver"),
            }, false, $store);
        }

        return self::redis((string) config("cache.stores.{$store}.connection", 'cache'), 'redis');
    }

    /**
     * @return array{service: string, on_aws: bool, detail: string|null}
     */
    private static function sessions(string $driver): array
    {
        return match ($driver) {
            'redis' => self::redis((string) (config('session.connection') ?: 'default'), 'redis'),
            'database' => self::entry("the database's sessions table", false, $driver),
            'cookie' => self::entry('the visitor\'s cookie', false, $driver),
            default => self::entry($driver === 'file' ? 'files (not shared with Lambda)' : $driver, false, $driver),
        };
    }

    /**
     * @return array{service: string, on_aws: bool, detail: string|null}
     */
    private static function queue(string $connection): array
    {
        $driver = (string) config("queue.connections.{$connection}.driver");

        return match ($driver) {
            'sqs' => self::entry('Amazon SQS', true, config("queue.connections.{$connection}.queue").config("queue.connections.{$connection}.suffix")),
            'redis' => self::redis((string) config("queue.connections.{$connection}.connection", 'default'), 'redis'),
            'database' => self::entry("the database's jobs table", false, $driver),
            default => self::entry($driver, false, $driver),
        };
    }

    /**
     * @return array{service: string, on_aws: bool, detail: string|null}
     */
    private static function redis(string $connection, string $detail): array
    {
        $url = (string) config("database.redis.{$connection}.url");
        $host = $url !== '' ? (string) parse_url($url, PHP_URL_HOST) : (string) config("database.redis.{$connection}.host");

        return self::isAws($host, '.cache.amazonaws.com')
            ? self::entry('Amazon ElastiCache (Valkey)', true, $detail)
            : self::entry('Valkey on the Cipi server', false, $detail);
    }

    private static function isAws(string $host, string $suffix): bool
    {
        return $host !== '' && str_ends_with(strtolower($host), $suffix);
    }

    /**
     * @return array{service: string, on_aws: bool, detail: string|null}
     */
    private static function entry(string $service, bool $onAws, ?string $detail): array
    {
        return ['service' => $service, 'on_aws' => $onAws, 'detail' => $detail];
    }
}
