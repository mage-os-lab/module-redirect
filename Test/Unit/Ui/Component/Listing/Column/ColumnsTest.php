<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Ui\Component\Listing\Column;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Ui\Component\Listing\Column\RedirectActions;
use MageOS\Redirect\Ui\Component\Listing\Column\StoreViews;
use MageOS\Redirect\Ui\Component\Listing\Column\Target;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The grid's computed cells are plain text (the grid prints them with a text binding), say what a
 * rule does, and offer only the actions the admin may use.
 */
class ColumnsTest extends TestCase
{
    /**
     * @dataProvider targets
     * @param array<string, mixed> $row
     * @param string $expected
     */
    #[DataProvider('targets')]
    public function testTheTargetCellSaysWhereTheRuleGoes(array $row, string $expected): void
    {
        $column = new Target(
            $this->createStub(ContextInterface::class),
            $this->createStub(UiComponentFactory::class),
            [],
            ['name' => 'target_path']
        );

        $out = $column->prepareDataSource(['data' => ['items' => [$row]]]);

        $this->assertSame($expected, $out['data']['items'][0]['target_path']);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function targets(): array
    {
        return [
            'url'      => [['target_type' => 'url', 'target_path' => 'new/$1', 'redirect_type' => 301], 'new/$1'],
            'markup'   => [['target_type' => 'url', 'target_path' => '<b>x</b>', 'redirect_type' => 301], '<b>x</b>'],
            'product'  => [['target_type' => 'product', 'target_entity_id' => '15', 'redirect_type' => 301],
                'Product ID 15'],
            'category' => [['target_type' => 'category', 'target_entity_id' => 4, 'redirect_type' => 302],
                'Category ID 4'],
            'cms'      => [['target_type' => 'cms_page', 'target_entity_id' => 2, 'redirect_type' => 301],
                'CMS page ID 2'],
            'gone'     => [['target_type' => 'url', 'target_path' => null, 'redirect_type' => 410],
                '(none: 410 Gone)'],
        ];
    }

    public function testTheStoreCellNamesTheStoreViewsInPlainText(): void
    {
        $french = $this->createStub(StoreInterface::class);
        $french->method('getName')->willReturn('French <b>');
        $manager = $this->createStub(StoreManagerInterface::class);
        $manager->method('getStores')->willReturn([2 => $french]);
        $column = new StoreViews(
            $this->createStub(ContextInterface::class),
            $this->createStub(UiComponentFactory::class),
            $manager,
            [],
            ['name' => 'store_id']
        );

        $items = $column->prepareDataSource(['data' => ['items' => [
            ['store_ids' => [0]],
            ['store_ids' => [2, 9]],
            ['store_ids' => []],
        ]]])['data']['items'];

        $this->assertSame('All Store Views', $items[0]['store_id']);
        $this->assertSame('French <b>, #9', $items[1]['store_id']);
        $this->assertSame('', $items[2]['store_id']);
    }

    /**
     * @dataProvider grants
     * @param bool $mayDelete
     */
    #[DataProvider('grants')]
    public function testDeleteIsOfferedOnlyWithTheDeleteGrantAndAlwaysByPost(bool $mayDelete): void
    {
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(
            static fn (string $resource): bool => $mayDelete && $resource === 'MageOS_Redirect::redirect_delete'
        );
        $urls = $this->createStub(UrlInterface::class);
        $urls->method('getUrl')->willReturnCallback(
            static fn (string $path, array $params): string => $path . '?id=' . $params['redirect_id']
        );
        $column = new RedirectActions(
            $this->createStub(ContextInterface::class),
            $this->createStub(UiComponentFactory::class),
            $urls,
            $authorization,
            [],
            ['name' => 'actions']
        );

        $items = $column->prepareDataSource(['data' => ['items' => [['redirect_id' => '6'], ['x' => 1]]]])
            ['data']['items'];

        $this->assertSame('mageos_redirect/redirect/edit?id=6', $items[0]['actions']['edit']['href']);
        $this->assertSame($mayDelete, isset($items[0]['actions']['delete']));
        if ($mayDelete) {
            $this->assertTrue($items[0]['actions']['delete']['post']);
        }
        $this->assertArrayNotHasKey('actions', $items[1], 'A row with no ID gets no actions.');
    }

    public function testTheActionsCellIsExactForARuleTheAdminMayEditAndDelete(): void
    {
        $authorization = $this->createMock(AuthorizationInterface::class);
        $authorization->expects($this->once())->method('isAllowed')
            ->with('MageOS_Redirect::redirect_delete')->willReturn(true);
        $urls = $this->createStub(UrlInterface::class);
        $urls->method('getUrl')->willReturnCallback(
            static fn (string $path, array $params): string => $path . '?id=' . $params['redirect_id']
        );
        $column = new RedirectActions(
            $this->createStub(ContextInterface::class),
            $this->createStub(UiComponentFactory::class),
            $urls,
            $authorization,
            [],
            ['name' => 'actions']
        );

        $items = $column->prepareDataSource(['data' => ['items' => [
            ['redirect_id' => '6', 'comment' => 'kept'],
            ['redirect_id' => '0'],
            ['redirect_id' => 7],
        ]]])['data']['items'];

        $this->assertSame(
            [
                'redirect_id' => '6',
                'comment'     => 'kept',
                'actions'     => [
                    'edit'   => ['href' => 'mageos_redirect/redirect/edit?id=6', 'label' => 'Edit'],
                    'delete' => [
                        'href'    => 'mageos_redirect/redirect/delete?id=6',
                        'label'   => 'Delete',
                        'confirm' => [
                            'title'   => 'Delete redirect',
                            'message' => 'Are you sure you want to delete this redirect?',
                        ],
                        'post'    => true,
                    ],
                ],
            ],
            $items[0]
        );
        $this->assertSame(['redirect_id' => '0'], $items[1], 'An ID of 0 is no rule.');
        $this->assertSame('mageos_redirect/redirect/edit?id=7', $items[2]['actions']['edit']['href']);
    }

    public function testADataSourceWithoutItemsIsReturnedUntouchedByEveryColumn(): void
    {
        $source  = ['data' => ['totalRecords' => 0], 'other' => 1];
        $context = $this->createStub(ContextInterface::class);
        $factory = $this->createStub(UiComponentFactory::class);
        $columns = [
            new Target($context, $factory, [], ['name' => 'x']),
            new StoreViews($context, $factory, $this->createStub(StoreManagerInterface::class), [], ['name' => 'x']),
            new RedirectActions(
                $context,
                $factory,
                $this->createStub(UrlInterface::class),
                $this->createStub(AuthorizationInterface::class),
                [],
                ['name' => 'x']
            ),
        ];

        foreach ($columns as $column) {
            $this->assertSame($source, $column->prepareDataSource($source));
        }
    }

    public function testTheColumnsKeepWhateverElseTheDataSourceCarries(): void
    {
        $context = $this->createStub(ContextInterface::class);
        $factory = $this->createStub(UiComponentFactory::class);
        $urls    = $this->createStub(UrlInterface::class);
        $manager = $this->createStub(StoreManagerInterface::class);
        $manager->method('getStores')->willReturn([]);
        $authorization = $this->createStub(AuthorizationInterface::class);
        $columns       = [
            new Target($context, $factory, [], ['name' => 'c']),
            new StoreViews($context, $factory, $manager, [], ['name' => 'c']),
            new RedirectActions($context, $factory, $urls, $authorization, [], ['name' => 'c']),
        ];

        foreach ($columns as $column) {
            $source = ['data' => ['items' => []], 'config' => ['a' => 1], 'more' => 2];

            $this->assertSame($source, $column->prepareDataSource($source));
        }
    }

    public function testTheRuleIdIsGivenToTheUrlBuilderAsANumber(): void
    {
        $given = [];
        $urls  = $this->createStub(UrlInterface::class);
        $urls->method('getUrl')->willReturnCallback(
            static function (string $path, array $params) use (&$given): string {
                $given[] = $params;

                return $path;
            }
        );
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturn(true);
        $column = new RedirectActions(
            $this->createStub(ContextInterface::class),
            $this->createStub(UiComponentFactory::class),
            $urls,
            $authorization,
            [],
            ['name' => 'actions']
        );

        $column->prepareDataSource(['data' => ['items' => [['redirect_id' => '6']]]]);

        $this->assertSame([['redirect_id' => 6], ['redirect_id' => 6]], $given);
    }

    public function testTheTargetCellReadsIdsAsNumbersAndPathsAsText(): void
    {
        $column = new Target(
            $this->createStub(ContextInterface::class),
            $this->createStub(UiComponentFactory::class),
            [],
            ['name' => 'target']
        );

        $items = $column->prepareDataSource(['data' => ['items' => [
            ['target_type' => 'product', 'target_entity_id' => 'abc'],
            ['target_type' => 'cms_page', 'target_entity_id' => 'abc'],
            ['target_type' => 'category'],
            ['target_type' => 'cms_page'],
            ['target_type' => 'url', 'target_path' => 123],
        ]]])['data']['items'];

        $this->assertSame(
            ['Product ID 0', 'CMS page ID 0', 'Category ID 0', 'CMS page ID 0', '123'],
            array_column($items, 'target')
        );
    }

    public function testAStoreIdsCellThatIsASingleIdIsReadAsOneStoreView(): void
    {
        $german = $this->createStub(StoreInterface::class);
        $german->method('getName')->willReturn('German');
        $manager = $this->createStub(StoreManagerInterface::class);
        $manager->method('getStores')->willReturn([3 => $german]);
        $column = new StoreViews(
            $this->createStub(ContextInterface::class),
            $this->createStub(UiComponentFactory::class),
            $manager,
            [],
            ['name' => 'stores']
        );

        $items = $column->prepareDataSource(['data' => ['items' => [['store_ids' => 3]]]])['data']['items'];

        $this->assertSame('German', $items[0]['stores']);
    }

    public function testTheTargetCellOfARowWithoutTargetFieldsIsEmptyAndAStringTypeOf410IsGone(): void
    {
        $column = new Target(
            $this->createStub(ContextInterface::class),
            $this->createStub(UiComponentFactory::class),
            [],
            ['name' => 'target']
        );

        $items = $column->prepareDataSource(['data' => ['items' => [
            [],
            ['target_type' => 'product'],
            ['target_type' => 'category', 'target_entity_id' => 'abc'],
            ['redirect_type' => '410', 'target_path' => 'ignored'],
            ['redirect_type' => '409', 'target_path' => 'kept'],
        ]]])['data']['items'];

        $this->assertSame('', $items[0]['target']);
        $this->assertSame('Product ID 0', $items[1]['target']);
        $this->assertSame('Category ID 0', $items[2]['target']);
        $this->assertSame('(none: 410 Gone)', $items[3]['target']);
        $this->assertSame('kept', $items[4]['target']);
    }

    public function testTheStoreCellAsksForEveryStoreViewIncludingTheAdminOneAndReadsIdsAsNumbers(): void
    {
        $german = $this->createStub(StoreInterface::class);
        $german->method('getName')->willReturn('German');
        $manager = $this->createMock(StoreManagerInterface::class);
        $manager->expects($this->once())->method('getStores')->with(true)->willReturn([3 => $german]);
        $column = new StoreViews(
            $this->createStub(ContextInterface::class),
            $this->createStub(UiComponentFactory::class),
            $manager,
            [],
            ['name' => 'stores']
        );

        $items = $column->prepareDataSource(['data' => ['items' => [
            ['store_ids' => ['3', '0']],
            ['id' => 1],
        ]]])['data']['items'];

        $this->assertSame(['store_ids' => ['3', '0'], 'stores' => 'German, All Store Views'], $items[0]);
        $this->assertSame(['id' => 1, 'stores' => ''], $items[1]);
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function grants(): array
    {
        return ['with the delete grant' => [true], 'without' => [false]];
    }
}
