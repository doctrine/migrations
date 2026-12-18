<?php

declare(strict_types=1);

namespace Doctrine\Migrations\Tests\Configuration\Migration;

use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\Configuration\Migration\Exception\InvalidConfigurationKey;
use PHPUnit\Framework\TestCase;

class ArrayLoaderTest extends TestCase
{
    public function testFormattedConfigurationDefaultsToFalse(): void
    {
        self::assertFalse((new ConfigurationArray([]))->getConfiguration()->isFormatted());
    }

    public function testFormattedConfigurationAcceptsBooleans(): void
    {
        self::assertTrue((new ConfigurationArray(['formatted' => true]))->getConfiguration()->isFormatted());
        self::assertFalse((new ConfigurationArray(['formatted' => false]))->getConfiguration()->isFormatted());
    }

    public function testFormattedConfigurationAcceptsBooleanStrings(): void
    {
        self::assertTrue((new ConfigurationArray(['formatted' => 'true']))->getConfiguration()->isFormatted());
        self::assertFalse((new ConfigurationArray(['formatted' => 'false']))->getConfiguration()->isFormatted());
    }

    public function testInvalidKey(): void
    {
        $loader = new ConfigurationArray(['foo' => 'aaa']);

        $this->expectException(InvalidConfigurationKey::class);
        $this->expectExceptionMessage('Migrations configuration key "foo" does not exist');

        $loader->getConfiguration();
    }
}
