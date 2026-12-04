<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Config\Backend;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use MageOS\Redirect\Model\Config\Backend\LifetimeDays;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `automatic/lifetime_days`: empty or 0 for ever, else a whole number from 1 to 36500.
 */
class LifetimeDaysTest extends TestCase
{
    /**
     * @dataProvider acceptedValues
     * @param string $value
     * @param string $stored
     */
    #[DataProvider('acceptedValues')]
    public function testAUsableValueIsStoredTrimmed(string $value, string $stored): void
    {
        $backend = $this->backend();
        $backend->setValue($value);

        $backend->beforeSave();

        $this->assertSame($stored, $backend->getValue());
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function acceptedValues(): array
    {
        return [
            'empty'     => ['', ''],
            'spaces'    => ['  ', ''],
            'zero'      => ['0', '0'],
            'one'       => ['1', '1'],
            'a year'    => [' 365 ', '365'],
            'the limit' => ['36500', '36500'],
        ];
    }

    /**
     * @dataProvider refusedValues
     * @param string $value
     */
    #[DataProvider('refusedValues')]
    public function testAnUnusableValueIsRefused(string $value): void
    {
        $backend = $this->backend();
        $backend->setValue($value);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('whole number from 1 to 36500');

        $backend->beforeSave();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function refusedValues(): array
    {
        return [
            'above the limit'  => ['36501'],
            'overflowing'      => ['99999999999999999999999'],
            'negative'         => ['-1'],
            'a fraction'       => ['1.5'],
            'text'             => ['abc'],
            'exponent'         => ['1e3'],
            'a leading plus'   => ['+5'],
        ];
    }

    /**
     * @return LifetimeDays
     */
    private function backend(): LifetimeDays
    {
        $context = $this->createStub(Context::class);
        $context->method('getEventDispatcher')->willReturn($this->createStub(ManagerInterface::class));

        return new LifetimeDays(
            $context,
            $this->createStub(Registry::class),
            $this->createStub(ScopeConfigInterface::class),
            $this->createStub(TypeListInterface::class)
        );
    }
}
