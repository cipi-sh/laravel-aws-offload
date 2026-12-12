<?php

namespace Tests\Unit;

use App\Support\Backends;
use Tests\TestCase;

class BackendsTest extends TestCase
{
    public function test_on_the_server_alone_everything_is_local(): void
    {
        config([
            'database.default' => 'mariadb',
            'database.connections.mariadb.host' => '127.0.0.1',
            'cache.default' => 'redis',
            'database.redis.cache.url' => null,
            'database.redis.cache.host' => '127.0.0.1',
            'database.redis.default.url' => null,
            'database.redis.default.host' => '127.0.0.1',
            'session.driver' => 'redis',
            'queue.default' => 'redis',
        ]);

        $state = Backends::describe();

        $this->assertSame('the Cipi server', $state['database']['service']);
        $this->assertSame('Valkey on the Cipi server', $state['cache']['service']);
        $this->assertSame('Valkey on the Cipi server', $state['sessions']['service']);
        $this->assertSame('Valkey on the Cipi server', $state['queue']['service']);
        $this->assertFalse($state['database']['on_aws']);
    }

    public function test_with_rds_elasticache_and_sqs_from_cipi_yml(): void
    {
        // What `cipi aws database|cache|queues` writes in the .env.
        config([
            'database.default' => 'mariadb',
            'database.connections.mariadb.host' => 'cipi-i-0abc-db.c1x2y3.eu-south-1.rds.amazonaws.com',
            'cache.default' => 'redis',
            'database.redis.cache.url' => 'tls://cipi_billing:secret@master.cipi-i-0abc-cache.x1y2z3.eus1.cache.amazonaws.com:6379',
            'database.redis.default.url' => 'tls://cipi_billing:secret@master.cipi-i-0abc-cache.x1y2z3.eus1.cache.amazonaws.com:6379',
            'session.driver' => 'redis',
            'queue.default' => 'sqs',
            'queue.connections.sqs.queue' => 'webhooks',
            'queue.connections.sqs.suffix' => '-cipi-billing',
            'filesystems.default' => 's3',
            'mail.default' => 'ses',
        ]);

        $state = Backends::describe();

        $this->assertSame('Amazon RDS', $state['database']['service']);
        $this->assertSame('Amazon ElastiCache (Valkey)', $state['cache']['service']);
        $this->assertSame('Amazon ElastiCache (Valkey)', $state['sessions']['service']);
        $this->assertSame('Amazon SQS', $state['queue']['service']);
        $this->assertSame('webhooks-cipi-billing', $state['queue']['detail']);
        $this->assertSame('Amazon S3', $state['files']['service']);
        $this->assertSame('Amazon SES', $state['mail']['service']);

        foreach ($state as $entry) {
            $this->assertTrue($entry['on_aws']);
            $this->assertStringNotContainsString('amazonaws.com', (string) $entry['detail']);
        }
    }
}
