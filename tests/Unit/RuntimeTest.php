<?php

namespace Tests\Unit;

use App\Models\JobRun;
use App\Support\Runtime;
use Tests\TestCase;

class RuntimeTest extends TestCase
{
    private const LAMBDA = [
        'LAMBDA_TASK_ROOT' => '/var/task',
        'AWS_LAMBDA_FUNCTION_NAME' => 'cipi-demo-web',
        'AWS_LAMBDA_FUNCTION_VERSION' => '7',
        'AWS_LAMBDA_FUNCTION_MEMORY_SIZE' => '2048',
        'AWS_REGION' => 'eu-south-1',
        'CIPI_ENV_REVISION' => 'abc123',
    ];

    protected function tearDown(): void
    {
        foreach (array_keys(self::LAMBDA) as $key) {
            unset($_SERVER[$key], $_ENV[$key]);
            putenv($key);
        }
        Runtime::flush();

        parent::tearDown();
    }

    public function test_on_the_server_it_names_the_host_and_the_release(): void
    {
        $this->assertFalse(Runtime::onLambda());

        $runtime = Runtime::describe();

        $this->assertSame('server', $runtime['where']);
        $this->assertArrayHasKey('release', $runtime);
        $this->assertArrayNotHasKey('function', $runtime);
        $this->assertStringStartsWith('server; host=', Runtime::header());
    }

    public function test_on_lambda_it_names_the_function_and_its_version(): void
    {
        foreach (self::LAMBDA as $key => $value) {
            $_SERVER[$key] = $value;
        }
        Runtime::flush();

        $runtime = Runtime::describe();

        $this->assertTrue(Runtime::onLambda());
        $this->assertSame('lambda', $runtime['where']);
        $this->assertSame('cipi-demo-web', $runtime['function']);
        $this->assertSame('7', $runtime['version']);
        $this->assertSame('2048', $runtime['memory_mb']);
        $this->assertSame('abc123', $runtime['env_revision']);
        $this->assertStringStartsWith('lambda; function=cipi-demo-web; version=7; instance=', Runtime::header());
    }

    public function test_the_first_request_of_an_instance_is_its_cold_start(): void
    {
        @unlink(sys_get_temp_dir().DIRECTORY_SEPARATOR.'cipi-demo-instance.json');
        Runtime::flush();

        $first = Runtime::instance();
        Runtime::flush();
        $second = Runtime::instance();

        $this->assertTrue($first['cold']);
        $this->assertFalse($second['cold']);
        $this->assertSame($first['id'], $second['id']);
        $this->assertSame($first['requests'] + 1, $second['requests']);
    }

    public function test_an_email_is_masked_on_the_public_dashboard(): void
    {
        $this->assertSame('an***@example.com', JobRun::mask('andrea@example.com'));
        $this->assertSame('a***@example.com', JobRun::mask('a@example.com'));
    }
}
