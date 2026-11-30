<?php

declare(strict_types=1);

namespace Tests\Support;

use Tests\TestCase;

abstract class DomainIdentificationTestCase extends TestCase
{
    private array $previousIdentificationEnvironment = [];

    protected function setUp(): void
    {
        $this->previousIdentificationEnvironment = [
            'getenv' => getenv('TENANCY_IDENTIFICATION_MODE'),
            '_ENV' => array_key_exists('TENANCY_IDENTIFICATION_MODE', $_ENV)
                ? $_ENV['TENANCY_IDENTIFICATION_MODE']
                : null,
            '_SERVER' => array_key_exists('TENANCY_IDENTIFICATION_MODE', $_SERVER)
                ? $_SERVER['TENANCY_IDENTIFICATION_MODE']
                : null,
            'env_exists' => array_key_exists('TENANCY_IDENTIFICATION_MODE', $_ENV),
            'server_exists' => array_key_exists('TENANCY_IDENTIFICATION_MODE', $_SERVER),
        ];

        putenv('TENANCY_IDENTIFICATION_MODE=domain');
        $_ENV['TENANCY_IDENTIFICATION_MODE'] = 'domain';
        $_SERVER['TENANCY_IDENTIFICATION_MODE'] = 'domain';

        parent::setUp();
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $previous = $this->previousIdentificationEnvironment;

            if ($previous['getenv'] === false) {
                putenv('TENANCY_IDENTIFICATION_MODE');
            } else {
                putenv('TENANCY_IDENTIFICATION_MODE='.$previous['getenv']);
            }

            if ($previous['env_exists']) {
                $_ENV['TENANCY_IDENTIFICATION_MODE'] = $previous['_ENV'];
            } else {
                unset($_ENV['TENANCY_IDENTIFICATION_MODE']);
            }

            if ($previous['server_exists']) {
                $_SERVER['TENANCY_IDENTIFICATION_MODE'] = $previous['_SERVER'];
            } else {
                unset($_SERVER['TENANCY_IDENTIFICATION_MODE']);
            }
        }
    }
}
