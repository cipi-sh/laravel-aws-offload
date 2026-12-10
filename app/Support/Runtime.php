<?php

namespace App\Support;

/**
 * Where is this request running: on the Cipi server (nginx + PHP-FPM) or on
 * AWS Lambda (Bref)? Lambda sets LAMBDA_TASK_ROOT and the AWS_LAMBDA_*
 * variables; the server never does. Cipi adds CIPI_ENV_REVISION to the
 * function, a hash of the environment it synced from the app's .env.
 *
 * The "instance" is read from a small file in the temporary directory:
 * on Lambda every instance has a /tmp of its own, created empty, so the
 * first request an instance serves is its cold start. On the server all
 * PHP-FPM workers share one /tmp.
 */
final class Runtime
{
    /** @var array{id: string, started_at: int, requests: int, cold: bool}|null */
    private static ?array $instance = null;

    public static function onLambda(): bool
    {
        return self::env('LAMBDA_TASK_ROOT') !== null;
    }

    public static function where(): string
    {
        return self::onLambda() ? 'lambda' : 'server';
    }

    /**
     * @return array<string, scalar|null>
     */
    public static function describe(): array
    {
        $instance = self::instance();

        $common = [
            'where' => self::where(),
            'php' => PHP_VERSION,
            'host' => gethostname() ?: null,
            'instance' => $instance['id'],
            'cold_start' => $instance['cold'],
            'instance_requests' => $instance['requests'],
            'instance_age_seconds' => max(0, time() - $instance['started_at']),
        ];

        if (self::onLambda()) {
            return $common + [
                'function' => self::env('AWS_LAMBDA_FUNCTION_NAME'),
                'version' => self::env('AWS_LAMBDA_FUNCTION_VERSION'),
                'memory_mb' => self::env('AWS_LAMBDA_FUNCTION_MEMORY_SIZE'),
                'region' => self::env('AWS_REGION'),
                'env_revision' => self::env('CIPI_ENV_REVISION'),
            ];
        }

        return $common + [
            'sapi' => PHP_SAPI,
            // Cipi deploys every release in /home/<app>/releases/<n>, linked as current/.
            'release' => basename((string) realpath(base_path())),
        ];
    }

    /**
     * A one-line summary for the X-Cipi-Runtime response header.
     */
    public static function header(): string
    {
        $r = self::describe();

        $parts = self::onLambda()
            ? [
                'lambda',
                'function='.($r['function'] ?? '?'),
                'version='.($r['version'] ?? '?'),
                'instance='.$r['instance'],
                'cold='.($r['cold_start'] ? 'yes' : 'no'),
            ]
            : [
                'server',
                'host='.($r['host'] ?? '?'),
                'release='.($r['release'] ?? '?'),
            ];

        return implode('; ', $parts);
    }

    /**
     * @return array{id: string, started_at: int, requests: int, cold: bool}
     */
    public static function instance(): array
    {
        if (self::$instance !== null) {
            return self::$instance;
        }

        $file = sys_get_temp_dir().DIRECTORY_SEPARATOR.'cipi-demo-instance.json';
        $fh = @fopen($file, 'c+');

        if ($fh === false) {
            return self::$instance = ['id' => 'n/a', 'started_at' => time(), 'requests' => 1, 'cold' => false];
        }

        flock($fh, LOCK_EX);
        $data = json_decode((string) stream_get_contents($fh), true);
        $cold = ! is_array($data) || ! isset($data['id'], $data['started_at'], $data['requests']);

        if ($cold) {
            $data = ['id' => bin2hex(random_bytes(4)), 'started_at' => time(), 'requests' => 0];
        }

        $data['requests'] = (int) $data['requests'] + 1;

        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, (string) json_encode($data));
        fflush($fh);
        flock($fh, LOCK_UN);
        fclose($fh);

        return self::$instance = [
            'id' => (string) $data['id'],
            'started_at' => (int) $data['started_at'],
            'requests' => (int) $data['requests'],
            'cold' => $cold,
        ];
    }

    /**
     * Forget the instance read for this request (tests run many requests in one process).
     */
    public static function flush(): void
    {
        self::$instance = null;
    }

    private static function env(string $key): ?string
    {
        $value = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);

        return ($value === false || $value === null || $value === '') ? null : (string) $value;
    }
}
