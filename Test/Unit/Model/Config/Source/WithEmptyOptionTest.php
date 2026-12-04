<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;
use MageOS\Redirect\Model\Config\Source\AutomaticRedirectType;
use MageOS\Redirect\Model\Config\Source\Fallback;
use MageOS\Redirect\Model\Config\Source\WithEmptyOption;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The settings page's selects: an empty option first, then exactly the source's own options.
 */
class WithEmptyOptionTest extends TestCase
{
    /**
     * @dataProvider sources
     * @param OptionSourceInterface $source
     */
    #[DataProvider('sources')]
    public function testTheEmptyOptionComesFirstAndTheSourcesOptionsFollowUnchanged(OptionSourceInterface $source): void
    {
        $options = (new WithEmptyOption($source))->toOptionArray();

        $this->assertSame('', $options[0]['value']);
        $this->assertSame('-- Please Select --', $options[0]['label']);
        $this->assertSame($source->toOptionArray(), \array_slice($options, 1));
    }

    /**
     * @return array<string, array{0: OptionSourceInterface}>
     */
    public static function sources(): array
    {
        return [
            'automatic redirect type' => [new AutomaticRedirectType()],
            'fallback'                => [new Fallback()],
            'yes/no'                  => [new class () implements OptionSourceInterface {
                /**
                 * @inheritDoc
                 * @return array<int, array{value: int, label: string}>
                 */
                public function toOptionArray(): array
                {
                    return [['value' => 1, 'label' => 'Yes'], ['value' => 0, 'label' => 'No']];
                }
            }],
        ];
    }
}
