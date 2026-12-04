<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Config\Backend;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use MageOS\Redirect\Model\Config;
use MageOS\Redirect\Model\Config\Backend\Fallback;
use MageOS\Redirect\Model\Config\Source\Fallback as FallbackSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `automatic/fallback`: exactly the select's four values.
 */
class FallbackTest extends TestCase
{
    /**
     * @dataProvider offeredValues
     * @param string $value
     */
    #[DataProvider('offeredValues')]
    public function testEveryOfferedValueIsAccepted(string $value): void
    {
        $backend = $this->backend();
        $backend->setValue(' ' . $value . ' ');

        $backend->beforeSave();

        $this->assertSame($value, $backend->getValue());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function offeredValues(): array
    {
        return [
            'home'      => [Config::FALLBACK_HOME],
            'gone'      => [Config::FALLBACK_GONE],
            'not found' => [Config::FALLBACK_NOT_FOUND],
            'url'       => [Config::FALLBACK_URL],
        ];
    }

    public function testTheAllowedSetIsTheSelectsOwn(): void
    {
        $this->assertSame(
            [Config::FALLBACK_HOME, Config::FALLBACK_GONE, Config::FALLBACK_NOT_FOUND, Config::FALLBACK_URL],
            $this->backend()->allowed()
        );
    }

    /**
     * @dataProvider refusedValues
     * @param string $value
     */
    #[DataProvider('refusedValues')]
    public function testAnythingElseIsRefused(string $value): void
    {
        $backend = $this->backend();
        $backend->setValue($value);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage(
            'If the Category Is Not Available: choose one of Home page, "410 Gone" page,'
            . ' Standard "404 Not Found" page, Custom URL.'
        );

        $backend->beforeSave();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function refusedValues(): array
    {
        return [
            'unknown'   => ['sideways'],
            'empty'     => [''],
            'case'      => ['HOME'],
            'a code'    => ['301'],
        ];
    }

    /**
     * @return Fallback
     */
    private function backend(): Fallback
    {
        $context = $this->createStub(Context::class);
        $context->method('getEventDispatcher')->willReturn($this->createStub(ManagerInterface::class));

        return new Fallback(
            $context,
            $this->createStub(Registry::class),
            $this->createStub(ScopeConfigInterface::class),
            $this->createStub(TypeListInterface::class),
            new FallbackSource()
        );
    }
}
