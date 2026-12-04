<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Config\Source;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Data\OptionSourceInterface;
use Magento\Store\Api\Data\GroupInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Model\Config;
use MageOS\Redirect\Model\Config\Source\AutomaticRedirectType;
use MageOS\Redirect\Model\Config\Source\Fallback;
use MageOS\Redirect\Model\Config\Source\RedirectType;
use MageOS\Redirect\Model\Config\Source\Source;
use MageOS\Redirect\Model\Config\Source\Stage;
use MageOS\Redirect\Model\Config\Source\StoreView;
use MageOS\Redirect\Model\Config\Source\TargetType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The selects offer exactly the values the code accepts, in the order that keeps a saved form from
 * changing what the code was already doing (an unknown stored value shows as the first option).
 */
class OptionSourcesTest extends TestCase
{
    /**
     * @dataProvider sources
     * @param OptionSourceInterface $source
     * @param mixed[] $values
     */
    #[DataProvider('sources')]
    public function testTheValuesAreExactlyTheAcceptedOnes(OptionSourceInterface $source, array $values): void
    {
        $options = $source->toOptionArray();

        $this->assertSame($values, array_column($options, 'value'));
        foreach ($options as $option) {
            $this->assertNotSame('', (string) $option['label']);
            $this->assertNotSame((string) $option['value'], (string) $option['label'], 'A label, not a code.');
        }
    }

    /**
     * @return array<string, array{0: OptionSourceInterface, 1: mixed[]}>
     */
    public static function sources(): array
    {
        return [
            'redirect type'           => [new RedirectType(), RedirectInterface::REDIRECT_TYPES],
            'automatic redirect type' => [new AutomaticRedirectType(), Config::AUTOMATIC_REDIRECT_TYPES],
            'fallback'                => [
                new Fallback(),
                [Config::FALLBACK_HOME, Config::FALLBACK_GONE, Config::FALLBACK_NOT_FOUND, Config::FALLBACK_URL],
            ],
            'target type'             => [
                new TargetType(),
                ['url', 'product', 'category', 'cms_page'],
            ],
            'stage'                   => [new Stage(), [0, 1]],
            'source'                  => [new Source(), ['manual', 'auto']],
        ];
    }

    /**
     * @dataProvider labels
     * @param OptionSourceInterface $source
     * @param string[] $labels
     */
    #[DataProvider('labels')]
    public function testTheLabelsAreExactPlainStrings(OptionSourceInterface $source, array $labels): void
    {
        $this->assertSame($labels, array_column($source->toOptionArray(), 'label'));
    }

    /**
     * @return array<string, array{0: OptionSourceInterface, 1: string[]}>
     */
    public static function labels(): array
    {
        return [
            'redirect type' => [
                new RedirectType(),
                [
                    '301 Moved Permanently',
                    '302 Found (temporary)',
                    '307 Temporary Redirect',
                    '308 Permanent Redirect',
                    '410 Gone (show the not-found page)',
                ],
            ],
            'automatic redirect type' => [
                new AutomaticRedirectType(),
                ['301 Moved Permanently', '302 Found (temporary)', '307 Temporary Redirect', '308 Permanent Redirect'],
            ],
            'fallback' => [
                new Fallback(),
                ['Home page', '"410 Gone" page', 'Standard "404 Not Found" page', 'Custom URL'],
            ],
            'target type' => [new TargetType(), ['URL or path', 'Product', 'Category', 'CMS page']],
            'stage'       => [new Stage(), ['Always', 'Only when not found']],
            'source'      => [new Source(), ['Manual', 'Automatic']],
        ];
    }

    public function testEveryStoreViewIsListedAndTheGroupIsLookedUpByItsIdAsAString(): void
    {
        $website = $this->createStub(WebsiteInterface::class);
        $website->method('getName')->willReturn('W');
        $group = $this->createStub(GroupInterface::class);
        $group->method('getName')->willReturn('G');
        $stores = [];
        foreach ([2 => 'French', 3 => 'German'] as $id => $name) {
            $store = $this->createStub(StoreInterface::class);
            $store->method('getId')->willReturn((string) $id);
            $store->method('getName')->willReturn($name);
            $store->method('getWebsiteId')->willReturn('1');
            $store->method('getStoreGroupId')->willReturn(7);
            $stores[$id] = $store;
        }
        $manager = $this->createMock(StoreManagerInterface::class);
        $manager->method('getStores')->willReturn($stores);
        $manager->method('getWebsite')->willReturn($website);
        $manager->expects($this->exactly(2))->method('getGroup')->with($this->identicalTo('7'))->willReturn($group);

        $this->assertSame(
            [['value' => 2, 'label' => 'W › G › French'], ['value' => 3, 'label' => 'W › G › German']],
            (new StoreView($manager))->toOptionArray()
        );
    }

    public function testTheFirstOptionIsWhatTheCodeReadsAnUnknownStoredValueAs(): void
    {
        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturn('not-a-known-value');
        $config = new Config($scopeConfig, $this->createStub(\MageOS\Redirect\Model\Log\Throttle::class));

        $this->assertSame($config->getFallback(1), (new Fallback())->toOptionArray()[0]['value']);
        // An unset type reads as the default, which is the select's first option; an invalid stored
        // one is ignored (null), so there is no code to match.
        $unset = new Config(
            $this->createStub(ScopeConfigInterface::class),
            $this->createStub(\MageOS\Redirect\Model\Log\Throttle::class)
        );
        $this->assertSame(
            $unset->getAutomaticRedirectType(1),
            (new AutomaticRedirectType())->toOptionArray()[0]['value']
        );
    }

    public function testStoreViewsAreListedWithTheirWebsiteAndGroupAndNeverTheAdminStore(): void
    {
        $website = $this->createStub(WebsiteInterface::class);
        $website->method('getName')->willReturn('Main Website');
        $group = $this->createStub(GroupInterface::class);
        $group->method('getName')->willReturn('Main Store');
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn('2');
        $store->method('getName')->willReturn('French');
        $store->method('getWebsiteId')->willReturn(1);
        $store->method('getStoreGroupId')->willReturn(1);
        $manager = $this->createMock(StoreManagerInterface::class);
        $manager->expects($this->once())->method('getStores')->with()->willReturn([2 => $store]);
        $manager->method('getWebsite')->willReturn($website);
        $manager->method('getGroup')->willReturn($group);

        $this->assertSame(
            [['value' => 2, 'label' => 'Main Website › Main Store › French']],
            (new StoreView($manager))->toOptionArray()
        );
    }
}
