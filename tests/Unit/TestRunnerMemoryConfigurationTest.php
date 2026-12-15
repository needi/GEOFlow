<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class TestRunnerMemoryConfigurationTest extends TestCase
{
    public function test_phpunit_project_configuration_declares_the_expected_memory_limit(): void
    {
        $configuration = dirname(__DIR__, 2).'/phpunit.xml';
        $xml = file_get_contents($configuration);

        $this->assertIsString($xml);
        $this->assertMatchesRegularExpression('/<ini\s+name="memory_limit"\s+value="512M"\s*\/>/', $xml);
    }
}
