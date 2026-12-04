<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model;

use Magento\Framework\Api\AttributeValueFactory;
use Magento\Framework\Api\ExtensionAttributesFactory;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Model\Redirect;
use MageOS\Redirect\Model\ResourceModel\Redirect as RedirectResource;
use PHPUnit\Framework\TestCase;

/**
 * The rule model: typed accessors over its data, the column defaults a new rule reads as, and the
 * event names the change event hangs off.
 */
class RedirectTest extends TestCase
{
    public function testItTakesItsIdFieldFromItsResourceModel(): void
    {
        $this->assertSame('redirect_id', $this->redirect()->getIdFieldName());
    }

    /**
     * B3's observer listens on mageos_redirect_save_commit_after and _delete_commit_after and reads
     * the rule under "redirect" (PLAN-I §6.13); another prefix or key and no change is ever reported.
     */
    public function testSavesAndDeletesAreAnnouncedAsMageosRedirectEventsCarryingTheRule(): void
    {
        $redirect  = $this->redirect();
        $eventData = new \ReflectionMethod($redirect, '_getEventData');

        $this->assertSame('mageos_redirect', $redirect->getEventPrefix());
        $this->assertSame($redirect, $eventData->invoke($redirect)['redirect']);
    }

    public function testItIsSavedThroughItsResourceModel(): void
    {
        // A resource passed in wins in getResourceName(); the name the model registers for the
        // object manager to build one from, when none is passed, is what _construct() set.
        $name = new \ReflectionProperty(Redirect::class, '_resourceName');

        $this->assertSame(RedirectResource::class, $name->getValue($this->redirect()));
    }

    /**
     * A column read back as a number (a driver that doesn't stringify) is still the text the
     * interface promises.
     */
    public function testTextFieldsHeldAsOtherTypesAreReadBackAsText(): void
    {
        $redirect = $this->redirect([
            RedirectInterface::TARGET_TYPE => 7,
            RedirectInterface::TARGET_PATH => 404,
            RedirectInterface::EXPIRES_AT  => 20261231,
            RedirectInterface::SOURCE      => 1,
            RedirectInterface::COMMENT     => 123,
            RedirectInterface::LAST_HIT_AT => 1794000000,
            RedirectInterface::CREATED_AT  => 1794000001,
            RedirectInterface::UPDATED_AT  => 1794000002,
        ]);

        $this->assertSame('7', $redirect->getTargetType());
        $this->assertSame('404', $redirect->getTargetPath());
        $this->assertSame('20261231', $redirect->getExpiresAt());
        $this->assertSame('1', $redirect->getSource());
        $this->assertSame('123', $redirect->getComment());
        $this->assertSame('1794000000', $redirect->getLastHitAt());
        $this->assertSame('1794000001', $redirect->getCreatedAt());
        $this->assertSame('1794000002', $redirect->getUpdatedAt());
    }

    public function testStoreIdsAreStoredAsAListWhateverKeysTheyArrivedWith(): void
    {
        $redirect = $this->redirect();
        $redirect->setStoreIds([3 => 1, 7 => 2]);

        $this->assertSame([1, 2], $redirect->getData(RedirectInterface::STORE_IDS));
    }

    public function testANewRuleReadsAsTheColumnDefaults(): void
    {
        $redirect = $this->redirect();

        $this->assertNull($redirect->getRedirectId());
        $this->assertSame('', $redirect->getRequestPath());
        $this->assertSame(RedirectInterface::TARGET_TYPE_URL, $redirect->getTargetType());
        $this->assertNull($redirect->getTargetPath());
        $this->assertNull($redirect->getTargetEntityId());
        $this->assertSame(301, $redirect->getRedirectType());
        $this->assertFalse($redirect->getNotFoundOnly());
        $this->assertTrue($redirect->getIsActive());
        $this->assertNull($redirect->getExpiresAt());
        $this->assertSame(RedirectInterface::SOURCE_MANUAL, $redirect->getSource());
        $this->assertNull($redirect->getComment());
        $this->assertSame(0, $redirect->getSortOrder());
        $this->assertSame([], $redirect->getStoreIds());
        $this->assertSame(0, $redirect->getHits());
        $this->assertNull($redirect->getLastHitAt());
        $this->assertNull($redirect->getCreatedAt());
        $this->assertNull($redirect->getUpdatedAt());
    }

    public function testStoredValuesAreReadBackTyped(): void
    {
        // As a resource or collection load leaves them: every column a string.
        $redirect = $this->redirect([
            RedirectInterface::REDIRECT_ID      => '7',
            RedirectInterface::TARGET_ENTITY_ID => '42',
            RedirectInterface::REDIRECT_TYPE    => '308',
            RedirectInterface::NOT_FOUND_ONLY   => '1',
            RedirectInterface::IS_ACTIVE        => '0',
            RedirectInterface::STORE_IDS        => ['0', '2'],
            RedirectInterface::HITS             => '15',
            RedirectInterface::SORT_ORDER       => '10',
        ]);

        $this->assertSame(10, $redirect->getSortOrder());
        $this->assertSame(7, $redirect->getRedirectId());
        $this->assertSame(42, $redirect->getTargetEntityId());
        $this->assertSame(308, $redirect->getRedirectType());
        $this->assertTrue($redirect->getNotFoundOnly());
        $this->assertFalse($redirect->getIsActive());
        $this->assertSame([0, 2], $redirect->getStoreIds());
        $this->assertSame(15, $redirect->getHits());
    }

    public function testTheSettersStoreTheirValueAndReturnTheModel(): void
    {
        $redirect = $this->redirect();

        $this->assertSame($redirect, $redirect->setRedirectId(3));
        $this->assertSame($redirect, $redirect->setRequestPath('old-page.html'));
        $this->assertSame($redirect, $redirect->setTargetType(RedirectInterface::TARGET_TYPE_CATEGORY));
        $this->assertSame($redirect, $redirect->setTargetPath('new-page.html'));
        $this->assertSame($redirect, $redirect->setTargetEntityId(12));
        $this->assertSame($redirect, $redirect->setRedirectType(302));
        $this->assertSame($redirect, $redirect->setNotFoundOnly(true));
        $this->assertSame($redirect, $redirect->setIsActive(false));
        $this->assertSame($redirect, $redirect->setExpiresAt('2030-01-01 00:00:00'));
        $this->assertSame($redirect, $redirect->setSource(RedirectInterface::SOURCE_AUTO));
        $this->assertSame($redirect, $redirect->setComment('Spring sale moved'));
        $this->assertSame($redirect, $redirect->setSortOrder(4));
        $this->assertSame($redirect, $redirect->setStoreIds([1, 2]));
        $this->assertSame($redirect, $redirect->setHits(9));
        $this->assertSame($redirect, $redirect->setLastHitAt('2026-11-01 10:00:00'));
        $this->assertSame($redirect, $redirect->setCreatedAt('2026-10-01 09:00:00'));
        $this->assertSame($redirect, $redirect->setUpdatedAt('2026-10-02 09:00:00'));

        $this->assertSame(3, $redirect->getRedirectId());
        $this->assertSame('old-page.html', $redirect->getRequestPath());
        $this->assertSame(RedirectInterface::TARGET_TYPE_CATEGORY, $redirect->getTargetType());
        $this->assertSame('new-page.html', $redirect->getTargetPath());
        $this->assertSame(12, $redirect->getTargetEntityId());
        $this->assertSame(302, $redirect->getRedirectType());
        $this->assertTrue($redirect->getNotFoundOnly());
        $this->assertFalse($redirect->getIsActive());
        $this->assertSame('2030-01-01 00:00:00', $redirect->getExpiresAt());
        $this->assertSame(RedirectInterface::SOURCE_AUTO, $redirect->getSource());
        $this->assertSame('Spring sale moved', $redirect->getComment());
        $this->assertSame(4, $redirect->getSortOrder());
        $this->assertSame([1, 2], $redirect->getStoreIds());
        $this->assertSame(9, $redirect->getHits());
        $this->assertSame('2026-11-01 10:00:00', $redirect->getLastHitAt());
        $this->assertSame('2026-10-01 09:00:00', $redirect->getCreatedAt());
        $this->assertSame('2026-10-02 09:00:00', $redirect->getUpdatedAt());
    }

    public function testFlagsAreStoredAsOneOrZeroAsTheColumnsHoldThem(): void
    {
        $redirect = $this->redirect();

        $redirect->setNotFoundOnly(true)->setIsActive(true);
        $this->assertSame(1, $redirect->getData(RedirectInterface::NOT_FOUND_ONLY));
        $this->assertSame(1, $redirect->getData(RedirectInterface::IS_ACTIVE));

        $redirect->setNotFoundOnly(false)->setIsActive(false);
        $this->assertSame(0, $redirect->getData(RedirectInterface::NOT_FOUND_ONLY));
        $this->assertSame(0, $redirect->getData(RedirectInterface::IS_ACTIVE));
    }

    public function testStoreIdsAreStoredAsIntegers(): void
    {
        $redirect = $this->redirect();
        /** @var mixed[] $posted As a form posts them: strings. */
        $posted = ['1', '3'];
        $redirect->setStoreIds($posted);

        $this->assertSame([1, 3], $redirect->getData(RedirectInterface::STORE_IDS));
    }

    public function testACommaSeparatedStoreListIsReadAsStoreIds(): void
    {
        $this->assertSame([0, 4], $this->redirect([RedirectInterface::STORE_IDS => '0,4'])->getStoreIds());
    }

    /**
     * Read as 0, a stray value would put the rule in every store view.
     */
    public function testAStoreValueThatIsNotANumberIsLeftOutRatherThanReadAsAllStoreViews(): void
    {
        $this->assertSame([], $this->redirect([RedirectInterface::STORE_IDS => ''])->getStoreIds());
        $this->assertSame([2], $this->redirect([RedirectInterface::STORE_IDS => ['', 'x', '2']])->getStoreIds());
    }

    public function testEmptyStringsReadAsNull(): void
    {
        // What a cleared admin form field, or an empty CSV cell, leaves behind.
        $redirect = $this->redirect([
            RedirectInterface::REDIRECT_ID      => '',
            RedirectInterface::TARGET_ENTITY_ID => '',
            RedirectInterface::EXPIRES_AT       => '',
            RedirectInterface::LAST_HIT_AT      => '',
            RedirectInterface::CREATED_AT       => '',
            RedirectInterface::UPDATED_AT       => '',
        ]);

        $this->assertNull($redirect->getRedirectId());
        $this->assertNull($redirect->getTargetEntityId());
        $this->assertNull($redirect->getExpiresAt());
        $this->assertNull($redirect->getLastHitAt());
        $this->assertNull($redirect->getCreatedAt());
        $this->assertNull($redirect->getUpdatedAt());
    }

    public function testNullClearsTheNullableFields(): void
    {
        $redirect = $this->redirect([
            RedirectInterface::TARGET_PATH => 'a',
            RedirectInterface::COMMENT     => 'b',
            RedirectInterface::EXPIRES_AT  => '2030-01-01 00:00:00',
        ]);

        $redirect->setTargetPath(null)->setComment(null)->setExpiresAt(null)->setRedirectId(null);

        $this->assertNull($redirect->getTargetPath());
        $this->assertNull($redirect->getComment());
        $this->assertNull($redirect->getExpiresAt());
        $this->assertNull($redirect->getRedirectId());
    }

    /**
     * A rule model over the given data, built through its constructor.
     *
     * The resource model is passed in: without one, AbstractModel::_init() resolves it through the
     * global object manager, which a unit test does not have.
     *
     * @param array<string, mixed> $data
     * @return Redirect
     */
    private function redirect(array $data = []): Redirect
    {
        $resource = $this->createStub(RedirectResource::class);
        $resource->method('getIdFieldName')->willReturn('redirect_id');

        return new Redirect(
            $this->createStub(Context::class),
            $this->createStub(Registry::class),
            $this->createStub(ExtensionAttributesFactory::class),
            $this->createStub(AttributeValueFactory::class),
            $resource,
            null,
            $data
        );
    }
}
