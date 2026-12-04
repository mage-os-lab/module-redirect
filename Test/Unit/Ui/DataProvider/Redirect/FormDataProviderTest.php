<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Ui\DataProvider\Redirect;

use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\DataObject;
use MageOS\Redirect\Controller\Adminhtml\Redirect\Save;
use MageOS\Redirect\Model\Redirect\StoredFlags;
use MageOS\Redirect\Model\ResourceModel\Redirect\Collection;
use MageOS\Redirect\Model\ResourceModel\Redirect\CollectionFactory;
use MageOS\Redirect\Ui\DataProvider\Redirect\FormDataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The form is filled from the stored rule, with its entity target in the field of its type, or from
 * what a refused save posted.
 *
 * @group magento-generated
 */
#[Group('magento-generated')]
class FormDataProviderTest extends TestCase
{
    public function testAnEntityTargetIsPutInTheFieldOfItsType(): void
    {
        $provider = $this->provider([
            $this->item(['redirect_id' => 3, 'target_type' => 'category', 'target_entity_id' => 12]),
            $this->item(['redirect_id' => 4, 'target_type' => 'product', 'target_entity_id' => 99]),
            $this->item(['redirect_id' => 5, 'target_type' => 'url', 'target_path' => 'new']),
        ]);

        $data = $provider->getData();

        $this->assertSame('12', $data[3]['target_category_id']);
        $this->assertArrayNotHasKey('target_product_id', $data[3]);
        $this->assertSame('99', $data[4]['target_product_id']);
        $this->assertSame('new', $data[5]['target_path']);
        $this->assertArrayNotHasKey('target_category_id', $data[5]);
    }

    public function testWhatARefusedSavePostedReplacesTheStoredRuleOnce(): void
    {
        $persistor = $this->createMock(DataPersistorInterface::class);
        $persistor->method('get')->with(Save::PERSISTOR_KEY)
            ->willReturn(['redirect_id' => '3', 'request_path' => 'typed']);
        $persistor->expects($this->once())->method('clear')->with(Save::PERSISTOR_KEY);
        $provider = $this->provider([$this->item(['redirect_id' => 3, 'request_path' => 'stored'])], $persistor);

        $data = $provider->getData();

        $this->assertSame('typed', $data[3]['request_path']);
        $this->assertSame($data, $provider->getData(), 'Read once, kept for the request.');
    }

    public function testARefusedNewRuleIsKeyedForTheEmptyForm(): void
    {
        $persistor = $this->createStub(DataPersistorInterface::class);
        $persistor->method('get')->willReturn(['request_path' => 'typed']);

        $data = $this->provider([], $persistor)->getData();

        $this->assertSame('typed', $data['']['request_path']);
    }

    /**
     * A loaded rule, as the collection hands it over.
     *
     * @param array<string, mixed> $data
     * @return DataObject
     */
    private function item(array $data): DataObject
    {
        return new DataObject($data);
    }

    /**
     * @param DataObject[] $items
     * @param DataPersistorInterface|null $persistor
     * @return FormDataProvider
     */
    private function provider(
        array $items,
        ?DataPersistorInterface $persistor = null,
        string $redirectId = ''
    ): FormDataProvider {
        $collection = $this->createStub(Collection::class);
        $collection->method('getItems')->willReturn($items);
        $factory = $this->createStub(CollectionFactory::class);
        $factory->method('create')->willReturn($collection);
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturn($redirectId);

        return new FormDataProvider(
            'mageos_redirect_form_data_source',
            'redirect_id',
            'redirect_id',
            $factory,
            $persistor ?? $this->createStub(DataPersistorInterface::class),
            $request,
            new StoredFlags()
        );
    }

    public function testNoConfirmationIsOfferedForValidFlagsOrANewRule(): void
    {
        $valid = $this->provider(
            [$this->item(['redirect_id' => 3, 'is_active' => '1', 'not_found_only' => '0'])],
            null,
            '3'
        );
        $new   = $this->provider([$this->item(['redirect_id' => 3, 'is_active' => '2'])], null, '');

        $this->assertArrayNotHasKey('main', $valid->getMeta());
        $this->assertArrayNotHasKey('main', $new->getMeta());
    }

    public function testAStoredFlagThatIsNeitherZeroNorOneShowsTheNoticeAndTheConfirmation(): void
    {
        $provider = $this->provider(
            [$this->item(['redirect_id' => 3, 'is_active' => '2', 'not_found_only' => 0])],
            null,
            '3'
        );

        $config = $provider->getMeta()['main']['children']['flags_confirmed']['arguments']['data']['config'];

        $this->assertTrue($config['visible']);
        $this->assertSame(
            '"Active" holds 2, which isn\'t on or off. Set it as intended and confirm below.',
            $config['notice']
        );
    }

    public function testBothFlagsAreNamedWhenBothAreInvalid(): void
    {
        $provider = $this->provider(
            [$this->item(['redirect_id' => 3, 'is_active' => 'x', 'not_found_only' => '5'])],
            null,
            '3'
        );

        $config = $provider->getMeta()['main']['children']['flags_confirmed']['arguments']['data']['config'];

        $this->assertSame(
            '"Active" holds x, which isn\'t on or off. "Only When Not Found" holds 5, which isn\'t on or off.'
            . ' Set them as intended and confirm below.',
            $config['notice']
        );
    }
}
