<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Controller\Adminhtml\Redirect;

use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Message\ManagerInterface;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Api\Data\RedirectInterfaceFactory;
use MageOS\Redirect\Api\RedirectRepositoryInterface;
use MageOS\Redirect\Controller\Adminhtml\Redirect\Save;
use MageOS\Redirect\Model\Config\Source\RedirectType;
use MageOS\Redirect\Model\Config\Source\TargetType;
use MageOS\Redirect\Model\Redirect as RedirectModel;
use MageOS\Redirect\Model\Redirect\StoredFlags;
use MageOS\Redirect\Test\Unit\Controller\Adminhtml\BuildsActionContext;
use MageOS\Redirect\Ui\Message\ErrorList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Save turns posted text into the Data interface's types and hands the rule to the repository,
 * which validates; it adds no validation, shows every problem the Validator reports, and never
 * turns a value it can't convert into a harmless default.
 *
 * It doubles Api\Data\RedirectInterfaceFactory, which Magento generates, so the test is in the
 * magento-generated group.
 *
 * @group magento-generated
 */
#[Group('magento-generated')]
class SaveTest extends TestCase
{
    use BuildsActionContext;

    public function testAValidPostIsSavedAndGoesBackToTheGrid(): void
    {
        $redirect = $this->createMock(RedirectInterface::class);
        $redirect->expects($this->once())->method('setRequestPath')->with('old');
        $redirect->expects($this->once())->method('setTargetType')->with('url');
        $redirect->expects($this->once())->method('setTargetPath')->with('new');
        $redirect->expects($this->once())->method('setTargetEntityId')->with(null);
        $redirect->expects($this->once())->method('setRedirectType')->with(302);
        $redirect->expects($this->once())->method('setNotFoundOnly')->with(true);
        $redirect->expects($this->once())->method('setIsActive')->with(false);
        $redirect->expects($this->once())->method('setStoreIds')->with([0, 2]);
        $redirect->expects($this->once())->method('setComment')->with(null);
        $repository = $this->createMock(RedirectRepositoryInterface::class);
        $repository->expects($this->once())->method('save')->with($redirect)->willReturn($redirect);
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($this->once())->method('addSuccessMessage');
        $messages->expects($this->never())->method('addErrorMessage');
        $persistor = $this->createMock(DataPersistorInterface::class);
        $persistor->expects($this->once())->method('clear')->with(Save::PERSISTOR_KEY);
        $result = $this->redirectMock();
        $result->expects($this->once())->method('setPath')->with('*/*/');

        $this->controller($this->post([
            'request_path'   => 'old',
            'target_type'    => 'url',
            'target_path'    => 'new',
            'redirect_type'  => '302',
            'not_found_only' => '1',
            'is_active'      => '0',
            'store_ids'      => ['0', '2'],
            'comment'        => '  ',
        ]), $messages, $result, $repository, $this->factoryOf($redirect), $persistor)->execute();
    }

    public function testAnExistingRuleIsLoadedNotCreated(): void
    {
        $redirect   = $this->createStub(RedirectInterface::class);
        $repository = $this->createMock(RedirectRepositoryInterface::class);
        $repository->expects($this->once())->method('getById')->with(7)->willReturn($redirect);
        $repository->expects($this->once())->method('save')->willReturn($redirect);
        $factory = $this->createMock(RedirectInterfaceFactory::class);
        $factory->expects($this->never())->method('create');

        $this->controller(
            $this->post(['redirect_id' => '7', 'request_path' => 'old', 'target_type' => 'url']),
            $this->createStub(ManagerInterface::class),
            $this->redirectResult(),
            $repository,
            $factory,
            $this->createStub(DataPersistorInterface::class)
        )->execute();
    }

    public function testEveryProblemTheValidatorReportsIsShownAndWhatWasTypedIsKept(): void
    {
        $exception = new InputException();
        $exception->addError(__('"request_path" is required.'));
        $exception->addError(__('"store_ids" is required.'));
        $repository = $this->createStub(RedirectRepositoryInterface::class);
        $repository->method('save')->willThrowException($exception);
        $shown    = [];
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($this->never())->method('addSuccessMessage');
        $messages->method('addErrorMessage')->willReturnCallback(
            function (string $message) use (&$shown, $messages): ManagerInterface {
                $shown[] = $message;

                return $messages;
            }
        );
        $persistor = $this->createMock(DataPersistorInterface::class);
        $persistor->expects($this->once())->method('set')->with(Save::PERSISTOR_KEY, ['request_path' => '']);
        $result = $this->redirectMock();
        $result->expects($this->once())->method('setPath')->with('*/*/edit', []);

        $this->controller(
            $this->post(['request_path' => '']),
            $messages,
            $result,
            $repository,
            $this->factoryOf($this->createStub(RedirectInterface::class)),
            $persistor
        )->execute();

        // The admin reads the form's labels, not the Validator's field codes.
        $this->assertSame(['"Request Path" is required.', '"Store" is required.'], $shown);
    }

    public function testARuleDeletedWhileTheFormWasOpenGoesBackToTheGridWithAnError(): void
    {
        $repository = $this->createStub(RedirectRepositoryInterface::class);
        $repository->method('getById')->willThrowException(new NoSuchEntityException());
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($this->once())->method('addErrorMessage');
        $result = $this->redirectMock();
        $result->expects($this->once())->method('setPath')->with('*/*/');

        $this->controller(
            $this->post(['redirect_id' => '9', 'request_path' => 'old']),
            $messages,
            $result,
            $repository,
            $this->factoryOf($this->createStub(RedirectInterface::class)),
            $this->createStub(DataPersistorInterface::class)
        )->execute();
    }

    public function testAnEmptyPostSavesNothing(): void
    {
        $repository = $this->createMock(RedirectRepositoryInterface::class);
        $repository->expects($this->never())->method('save');
        $result = $this->redirectMock();
        $result->expects($this->once())->method('setPath')->with('*/*/');

        $this->controller(
            $this->post([]),
            $this->createStub(ManagerInterface::class),
            $result,
            $repository,
            $this->factoryOf($this->createStub(RedirectInterface::class)),
            $this->createStub(DataPersistorInterface::class)
        )->execute();
    }

    public function testSaveAndContinueReturnsToTheForm(): void
    {
        $saved = $this->createStub(RedirectInterface::class);
        $saved->method('getRedirectId')->willReturn(12);
        $repository = $this->createStub(RedirectRepositoryInterface::class);
        $repository->method('save')->willReturn($saved);
        $request = $this->post(['request_path' => 'old']);
        $request->method('getParam')->willReturnCallback(
            static fn (string $name): ?string => $name === 'back' ? 'edit' : null
        );
        $result = $this->redirectMock();
        $result->expects($this->once())->method('setPath')->with('*/*/edit', ['redirect_id' => 12]);

        $this->controller(
            $request,
            $this->createStub(ManagerInterface::class),
            $result,
            $repository,
            $this->factoryOf($this->createStub(RedirectInterface::class)),
            $this->createStub(DataPersistorInterface::class)
        )->execute();
    }

    /**
     * @dataProvider expiries
     * @param string $posted
     * @param string|null $expected
     */
    #[DataProvider('expiries')]
    public function testTheExpiryIsConvertedToUtcOrPassedOnUntouched(string $posted, ?string $expected): void
    {
        $redirect = $this->createMock(RedirectInterface::class);
        $redirect->expects($this->once())->method('setExpiresAt')->with($expected);

        $this->saveWith(['request_path' => 'old', 'expires_at' => $posted], $redirect);
    }

    /**
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function expiries(): array
    {
        return [
            'empty is never'          => ['', null],
            'blank is never'          => ['   ', null],
            'the date field (ISO)'    => ['2031-03-04T10:30:00.000Z', '2031-03-04 10:30:00'],
            'an offset is converted'  => ['2031-03-04T10:30:00+02:00', '2031-03-04 08:30:00'],
            'the stored format'       => ['2031-03-04 10:30:00', '2031-03-04 10:30:00'],
            'no seconds'              => ['2031-03-04 10:30', '2031-03-04 10:30:00'],
            'relative text is no date' => ['tomorrow', 'tomorrow'],
            'nonsense is passed on'   => ['not a date', 'not a date'],
        ];
    }

    /**
     * @dataProvider storeIdPosts
     * @param mixed $posted
     * @param int[] $expected
     */
    #[DataProvider('storeIdPosts')]
    public function testAStoreViewThatIsNotANumberIsNeverReadAsAllStoreViews(mixed $posted, array $expected): void
    {
        $redirect = $this->createMock(RedirectInterface::class);
        $redirect->expects($this->once())->method('setStoreIds')->with($expected);

        $this->saveWith(['request_path' => 'old', 'store_ids' => $posted], $redirect);
    }

    /**
     * @return array<string, array{0: mixed, 1: int[]}>
     */
    public static function storeIdPosts(): array
    {
        return [
            'all'                => [['0'], [0]],
            'two'                => [['1', '3'], [1, 3]],
            'a code, not an ID'  => [['default'], [-1]],
            'empty string'       => [[''], [-1]],
            'none posted'        => [[], []],
            'a scalar'           => ['2', [2]],
        ];
    }

    /**
     * @dataProvider entityPosts
     * @param array<string, string> $post
     * @param int|null $expected
     */
    #[DataProvider('entityPosts')]
    public function testOnlyTheChosenTargetTypesFieldIsStored(array $post, ?int $expected): void
    {
        $redirect = $this->createMock(RedirectInterface::class);
        $redirect->expects($this->once())->method('setTargetEntityId')->with($expected);

        $this->saveWith(['request_path' => 'old'] + $post, $redirect);
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: int|null}>
     */
    public static function entityPosts(): array
    {
        return [
            'product'              => [['target_type' => 'product', 'target_product_id' => '15'], 15],
            'category'             => [['target_type' => 'category', 'target_category_id' => '4'], 4],
            'cms page'             => [['target_type' => 'cms_page', 'target_cms_page_id' => '2'], 2],
            'stale other fields'   => [['target_type' => 'product', 'target_product_id' => '15',
                'target_category_id' => '4'], 15],
            'scripted post'        => [['target_type' => 'category', 'target_entity_id' => '8'], 8],
            'nothing chosen'       => [['target_type' => 'product', 'target_product_id' => ''], null],
            'not a number'         => [['target_type' => 'product', 'target_product_id' => 'abc'], 0],
            'a url has no entity'  => [['target_type' => 'url', 'target_product_id' => '15'], null],
        ];
    }

    public function testARuleHoldingAHandWritten303IsRefusedWhenNoTypeIsPostedAndTheTypesAreNamedByLabel(): void
    {
        $stored = $this->createStub(RedirectInterface::class);
        $stored->method('getRedirectId')->willReturn(7);
        $stored->method('getRedirectType')->willReturn(303);
        $repository = $this->createMock(RedirectRepositoryInterface::class);
        $repository->method('getById')->with(7)->willReturn($stored);
        $repository->expects($this->never())->method('save');
        $shown    = [];
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($this->never())->method('addSuccessMessage');
        $messages->method('addErrorMessage')->willReturnCallback(
            function (string $message) use (&$shown, $messages): ManagerInterface {
                $shown[] = $message;

                return $messages;
            }
        );
        $post      = ['redirect_id' => '7', 'request_path' => 'old'];
        $persistor = $this->createMock(DataPersistorInterface::class);
        $persistor->expects($this->once())->method('set')->with(Save::PERSISTOR_KEY, $post);
        $result = $this->redirectMock();
        $result->expects($this->once())->method('setPath')->with('*/*/edit', ['redirect_id' => 7]);

        $this->controller(
            $this->post($post),
            $messages,
            $result,
            $repository,
            $this->factoryOf($this->createStub(RedirectInterface::class)),
            $persistor
        )->execute();

        $this->assertSame(
            ['This rule holds a hand-written redirect type, 303, which cannot be saved from here. Choose one of'
                . ' the Redirect Types the form offers: 301 Moved Permanently, 302 Found (temporary), 307'
                . ' Temporary Redirect, 308 Permanent Redirect, 410 Gone (show the not-found page).'],
            $shown
        );
    }

    /**
     * @param array<string, mixed> $stored The rule's raw stored fields
     * @return RedirectModel
     */
    private function storedModel(array $stored): RedirectModel
    {
        $rule = $this->createStub(RedirectModel::class);
        $rule->method('getRedirectId')->willReturn(7);
        $rule->method('getRedirectType')->willReturn(301);
        $rule->method('getData')->willReturn($stored);

        return $rule;
    }

    public function testARuleHoldingAnInvalidStoredFlagIsRefusedWithoutTheConfirmation(): void
    {
        $repository = $this->createMock(RedirectRepositoryInterface::class);
        $repository->method('getById')->willReturn($this->storedModel(['is_active' => '2', 'not_found_only' => '0']));
        $repository->expects($this->never())->method('save');
        $shown    = [];
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($this->once())->method('addErrorMessage')->willReturnCallback(
            function (string $message) use (&$shown, $messages): ManagerInterface {
                $shown[] = $message;

                return $messages;
            }
        );

        $this->controller(
            $this->post(['redirect_id' => '7', 'request_path' => 'old', 'target_type' => 'url', 'is_active' => '1']),
            $messages,
            $this->redirectResult(),
            $repository,
            $this->factoryOf($this->createStub(RedirectInterface::class)),
            $this->createStub(DataPersistorInterface::class)
        )->execute();

        $this->assertSame(
            ['This rule holds a stored value that isn\'t on or off: "Active" (2). Set the toggles as intended,'
                . ' tick the confirmation box, and save again.'],
            $shown
        );
    }

    public function testARuleHoldingAnInvalidStoredFlagIsSavedWithTheConfirmationAndTheToggleAsPosted(): void
    {
        $stored = $this->storedModel(['is_active' => '2', 'not_found_only' => '1']);
        $repository = $this->createMock(RedirectRepositoryInterface::class);
        $repository->method('getById')->willReturn($stored);
        $repository->expects($this->once())->method('save')->with($stored)->willReturn($stored);

        $this->controller(
            $this->post([
                'redirect_id' => '7', 'request_path' => 'old', 'target_type' => 'url', 'redirect_type' => '301',
                'is_active' => '0', 'not_found_only' => '1', 'flags_confirmed' => '1',
            ]),
            $this->createStub(ManagerInterface::class),
            $this->redirectResult(),
            $repository,
            $this->factoryOf($this->createStub(RedirectInterface::class)),
            $this->createStub(DataPersistorInterface::class)
        )->execute();
    }

    public function testValidStoredFlagsAndNewRulesNeedNoConfirmation(): void
    {
        $repository = $this->createMock(RedirectRepositoryInterface::class);
        $repository->method('getById')->willReturn($this->storedModel(['is_active' => '1', 'not_found_only' => '0']));
        $repository->expects($this->once())->method('save')->willReturnArgument(0);

        $this->controller(
            $this->post([
                'redirect_id' => '7', 'request_path' => 'old', 'target_type' => 'url', 'redirect_type' => '301',
            ]),
            $this->createStub(ManagerInterface::class),
            $this->redirectResult(),
            $repository,
            $this->factoryOf($this->createStub(RedirectInterface::class)),
            $this->createStub(DataPersistorInterface::class)
        )->execute();
    }

    public function testAnEmptyTargetTypeIsRefusedNamingTheTypesOnOffer(): void
    {
        $repository = $this->createMock(RedirectRepositoryInterface::class);
        $repository->expects($this->never())->method('save');
        $shown    = [];
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($this->once())->method('addErrorMessage')->willReturnCallback(
            function (string $message) use (&$shown, $messages): ManagerInterface {
                $shown[] = $message;

                return $messages;
            }
        );

        $this->controller(
            $this->post(['request_path' => 'old', 'target_type' => '']),
            $messages,
            $this->redirectResult(),
            $repository,
            $this->factoryOf($this->createStub(RedirectInterface::class)),
            $this->createStub(DataPersistorInterface::class)
        )->execute();

        $this->assertSame(
            ['Choose where the rule redirects to: one of URL or path, Product, Category, CMS page.'],
            $shown
        );
    }

    public function testARuleHoldingA303IsSavedOnceATypeIsChosen(): void
    {
        $stored = $this->createMock(RedirectInterface::class);
        $stored->method('getRedirectId')->willReturn(7);
        $stored->method('getRedirectType')->willReturn(303);
        $stored->expects($this->once())->method('setRedirectType')->with(302);
        $repository = $this->createMock(RedirectRepositoryInterface::class);
        $repository->method('getById')->willReturn($stored);
        $repository->expects($this->once())->method('save')->with($stored)->willReturn($stored);

        $this->controller(
            $this->post([
                'redirect_id' => '7', 'request_path' => 'old', 'target_type' => 'url', 'redirect_type' => '302',
            ]),
            $this->createStub(ManagerInterface::class),
            $this->redirectResult(),
            $repository,
            $this->factoryOf($this->createStub(RedirectInterface::class)),
            $this->createStub(DataPersistorInterface::class)
        )->execute();
    }

    public function testAnOrdinaryRuleWithNoTypePostedIsLeftToTheValidator(): void
    {
        $stored = $this->createStub(RedirectInterface::class);
        $stored->method('getRedirectId')->willReturn(7);
        $stored->method('getRedirectType')->willReturn(301);
        $repository = $this->createMock(RedirectRepositoryInterface::class);
        $repository->method('getById')->willReturn($stored);
        $repository->expects($this->once())->method('save')->willReturn($stored);

        $this->controller(
            $this->post(['redirect_id' => '7', 'request_path' => 'old', 'target_type' => 'url']),
            $this->createStub(ManagerInterface::class),
            $this->redirectResult(),
            $repository,
            $this->factoryOf($this->createStub(RedirectInterface::class)),
            $this->createStub(DataPersistorInterface::class)
        )->execute();
    }

    /**
     * @dataProvider priorities
     * @param array<string, string> $post
     * @param int|null $expected Null when the priority is left as it is
     */
    #[DataProvider('priorities')]
    public function testThePriorityIsAWholeNumberOrSomethingTheValidatorRefuses(array $post, ?int $expected): void
    {
        $redirect = $this->createMock(RedirectInterface::class);
        if ($expected === null) {
            $redirect->expects($this->never())->method('setSortOrder');
        } else {
            $redirect->expects($this->once())->method('setSortOrder')->with($expected);
        }

        $this->saveWith(['request_path' => 'old'] + $post, $redirect);
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: int|null}>
     */
    public static function priorities(): array
    {
        return [
            'a number'             => [['sort_order' => '7'], 7],
            'zero is a priority'   => [['sort_order' => '0'], 0],
            'padded'               => [['sort_order' => ' 3 '], 3],
            'not posted'           => [[], null],
            'left empty'           => [['sort_order' => ''], null],
            'text is never zero'   => [['sort_order' => 'high'], -1],
            'a decimal'            => [['sort_order' => '1.5'], -1],
            'negative'             => [['sort_order' => '-2'], -1],
        ];
    }

    public function testTheTargetPathOfAnEntityRuleIsNotStored(): void
    {
        $redirect = $this->createMock(RedirectInterface::class);
        $redirect->expects($this->once())->method('setTargetPath')->with(null);

        $this->saveWith(
            ['request_path' => 'old', 'target_type' => 'category', 'target_path' => 'stale',
                'target_category_id' => '3'],
            $redirect
        );
    }

    /**
     * Run Save with these posted fields against this rule object.
     *
     * @param array<string, mixed> $post
     * @param RedirectInterface $redirect
     */
    private function saveWith(array $post, RedirectInterface $redirect): void
    {
        $repository = $this->createStub(RedirectRepositoryInterface::class);
        $repository->method('save')->willReturn($redirect);
        $this->controller(
            $this->post($post),
            $this->createStub(ManagerInterface::class),
            $this->redirectResult(),
            $repository,
            $this->factoryOf($redirect),
            $this->createStub(DataPersistorInterface::class)
        )->execute();
    }

    /**
     * @param array<string, mixed> $post
     * @return Http&\PHPUnit\Framework\MockObject\Stub
     */
    private function post(array $post): Http
    {
        $request = $this->createStub(Http::class);
        $request->method('getPostValue')->willReturn($post);

        return $request;
    }

    /**
     * @param RedirectInterface $redirect
     * @return RedirectInterfaceFactory
     */
    private function factoryOf(RedirectInterface $redirect): RedirectInterfaceFactory
    {
        $factory = $this->createStub(RedirectInterfaceFactory::class);
        $factory->method('create')->willReturn($redirect);

        return $factory;
    }

    /**
     * @param Http $request
     * @param ManagerInterface $messages
     * @param \Magento\Backend\Model\View\Result\Redirect $result
     * @param RedirectRepositoryInterface $repository
     * @param RedirectInterfaceFactory $factory
     * @param DataPersistorInterface $persistor
     * @return Save
     */
    private function controller(
        Http $request,
        ManagerInterface $messages,
        \Magento\Backend\Model\View\Result\Redirect $result,
        RedirectRepositoryInterface $repository,
        RedirectInterfaceFactory $factory,
        DataPersistorInterface $persistor
    ): Save {
        return new Save(
            $this->actionContext($request, $messages, $result),
            $repository,
            $factory,
            $persistor,
            new ErrorList(),
            new RedirectType(),
            new StoredFlags(),
            new TargetType()
        );
    }
}
