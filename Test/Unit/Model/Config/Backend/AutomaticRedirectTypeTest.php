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
use MageOS\Redirect\Model\Config\Backend\AutomaticRedirectType;
use MageOS\Redirect\Model\Config\Source\AutomaticRedirectType as TypeSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `automatic/redirect_type`: exactly the select's status codes.
 */
class AutomaticRedirectTypeTest extends TestCase
{
    /**
     * Every option the select offers is accepted, so the form can always be saved.
     */
    public function testEveryOptionTheSelectOffersIsAccepted(): void
    {
        foreach ((new TypeSource())->toOptionArray() as $option) {
            $backend = $this->backend();
            $backend->setValue((string) $option['value']);

            $backend->beforeSave();

            $this->assertSame((string) $option['value'], $backend->getValue());
        }
        $this->assertSame(Config::AUTOMATIC_REDIRECT_TYPES, array_column((new TypeSource())->toOptionArray(), 'value'));
    }

    public function testAValueIsStoredTrimmed(): void
    {
        $backend = $this->backend();
        $backend->setValue(' 302 ');

        $backend->beforeSave();

        $this->assertSame('302', $backend->getValue());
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
            'Redirect Type: choose one of 301 Moved Permanently, 302 Found (temporary), 307 Temporary Redirect,'
            . ' 308 Permanent Redirect.'
        );

        $backend->beforeSave();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function refusedValues(): array
    {
        return [
            'gone is a fallback'  => ['410'],
            'not a redirect'      => ['303'],
            'unknown'             => ['999'],
            'empty'               => [''],
            'text'                => ['abc'],
            'leading zero'        => ['0301'],
            'a fraction'          => ['301.0'],
        ];
    }

    /**
     * @return AutomaticRedirectType
     */
    private function backend(): AutomaticRedirectType
    {
        $context = $this->createStub(Context::class);
        $context->method('getEventDispatcher')->willReturn($this->createStub(ManagerInterface::class));

        return new AutomaticRedirectType(
            $context,
            $this->createStub(Registry::class),
            $this->createStub(ScopeConfigInterface::class),
            $this->createStub(TypeListInterface::class),
            new TypeSource()
        );
    }
}
