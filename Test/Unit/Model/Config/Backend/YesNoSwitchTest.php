<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Config\Backend;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use MageOS\Redirect\Model\Config\Backend\YesNoSwitch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A Yes/No setting is saved as exactly 0 or 1; the select's empty option, and anything typed to
 * `config:set`, is refused.
 */
class YesNoSwitchTest extends TestCase
{
    /**
     * @dataProvider accepted
     * @param string $value
     * @param string $stored
     */
    #[DataProvider('accepted')]
    public function testZeroAndOneAreAcceptedAndStoredTrimmed(string $value, string $stored): void
    {
        $backend = $this->backend();
        $backend->setValue($value);

        $backend->beforeSave();

        $this->assertSame($stored, $backend->getValue());
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function accepted(): array
    {
        return ['no' => ['0', '0'], 'yes' => ['1', '1'], 'padded' => [' 1 ', '1']];
    }

    /**
     * @dataProvider refused
     * @param string $value
     */
    #[DataProvider('refused')]
    public function testAnythingElseIsRefusedNamingTheSetting(string $value): void
    {
        $backend = $this->backend();
        $backend->setValue($value);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Enable Redirects: choose Yes or No.');

        $backend->beforeSave();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function refused(): array
    {
        return [
            'the empty option' => [''],
            'two'              => ['2'],
            'text'             => ['yes'],
            'a decimal'        => ['1.0'],
            'a negative'       => ['-1'],
        ];
    }

    /**
     * @return YesNoSwitch
     */
    private function backend(): YesNoSwitch
    {
        $context = $this->createStub(Context::class);
        $context->method('getEventDispatcher')->willReturn($this->createStub(ManagerInterface::class));

        return new YesNoSwitch(
            $context,
            $this->createStub(Registry::class),
            $this->createStub(ScopeConfigInterface::class),
            $this->createStub(TypeListInterface::class),
            null,
            null,
            ['field_config' => ['label' => 'Enable Redirects'], 'path' => 'mageos_redirect/general/enabled']
        );
    }
}
