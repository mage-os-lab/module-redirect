<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Target;

use MageOS\Redirect\Model\Automatic\StoreRootCategory;
use MageOS\Redirect\Model\ResourceModel\Redirect\Lookup;
use MageOS\Redirect\Model\Target\Resolver;
use MageOS\Redirect\Model\Target\UnresolvableTargetException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A matched rule's target becomes a location (PLAN-I §6.4 step 6): captures go in encoded per path
 * segment, entities resolve per store view, and a target that can't be resolved says why.
 */
class ResolverTest extends TestCase
{
    /**
     * @dataProvider substitutions
     * @param string $target
     * @param string[] $captures
     * @param string $location
     */
    #[DataProvider('substitutions')]
    public function testCapturesAreSubstitutedEncodedPerSegment(string $target, array $captures, string $location): void
    {
        $resolver = new Resolver($this->createStub(Lookup::class), $this->createStub(StoreRootCategory::class));

        $this->assertSame($location, $resolver->resolve($this->rule(targetPath: $target), $captures, 1));
    }

    /**
     * @return array<string, array{0: string, 1: string[], 2: string}>
     */
    public static function substitutions(): array
    {
        return [
            'no captures'                 => ['new-page', [], 'new-page'],
            'one capture'                 => ['new-cat/$1', ['shoes'], 'new-cat/shoes'],
            'slashes kept'                => ['new-cat/$1', ['shoes/red'], 'new-cat/shoes/red'],
            'in any order'                => ['$2/$1', ['a', 'b'], 'b/a'],
            'used twice'                  => ['$1-$1', ['a'], 'a-a'],
            'space encoded'               => ['new/$1', ['a b'], 'new/a%20b'],
            'unicode encoded'             => ['new/$1', ['café'], 'new/caf%C3%A9'],
            'scheme colon encoded'        => ['$1', ['https://evil.example'], 'https%3A//evil.example'],
            'query characters encoded'    => ['new/$1', ['a?b=1&c#d'], 'new/a%3Fb%3D1%26c%23d'],
            'backslash and at encoded'    => ['new/$1', ['\\evil@x'], 'new/%5Cevil%40x'],
            'CR and LF encoded'           => ['new/$1', ["a\r\nb"], 'new/a%0D%0Ab'],
            'a digit after $n is literal' => ['p$12', ['x'], 'px2'],
            '$0 is not a capture'         => ['p$0', ['x'], 'p$0'],
            'absolute target'             => ['https://example.com/$1', ['a b'], 'https://example.com/a%20b'],
        ];
    }

    public function testEncodeCapture(): void
    {
        $resolver = new Resolver($this->createStub(Lookup::class), $this->createStub(StoreRootCategory::class));

        $this->assertSame('a%20b/c%3Ad', $resolver->encodeCapture('a b/c:d'));
        $this->assertSame('', $resolver->encodeCapture(''));
    }

    public function testACaptureThePatternDoesNotHaveIsInvalid(): void
    {
        $resolver = new Resolver($this->createStub(Lookup::class), $this->createStub(StoreRootCategory::class));

        try {
            $resolver->resolve($this->rule(targetPath: 'new/$3'), ['a', 'b'], 1);
            $this->fail('A missing capture must not resolve.');
        } catch (UnresolvableTargetException $exception) {
            $this->assertSame(UnresolvableTargetException::INVALID, $exception->getReason());
            $this->assertStringContainsString('rule 9', $exception->getMessage());
            $this->assertStringContainsString('$3', $exception->getMessage());
            $this->assertStringContainsString('2 capture(s)', $exception->getMessage());
        }
    }

    /**
     * @dataProvider emptyTargets
     * @param string|null $target
     */
    #[DataProvider('emptyTargets')]
    public function testAUrlTargetWithoutAUrlIsInvalid(?string $target): void
    {
        $resolver = new Resolver($this->createStub(Lookup::class), $this->createStub(StoreRootCategory::class));

        try {
            $resolver->resolve($this->rule(targetPath: $target), [], 1);
            $this->fail('An empty target must not resolve.');
        } catch (UnresolvableTargetException $exception) {
            $this->assertSame(UnresolvableTargetException::INVALID, $exception->getReason());
            $this->assertStringContainsString('rule 9 has no target URL', $exception->getMessage());
        }
    }

    /**
     * @return array<string, array{0: string|null}>
     */
    public static function emptyTargets(): array
    {
        return ['null' => [null], 'empty' => [''], 'blank' => ['  ']];
    }

    public function testTheHomePageIsASlash(): void
    {
        $resolver = new Resolver($this->createStub(Lookup::class), $this->createStub(StoreRootCategory::class));

        $this->assertSame('/', $resolver->resolve($this->rule(targetPath: '/'), [], 1));
    }

    public function testAnUnknownTargetTypeIsInvalid(): void
    {
        $resolver = new Resolver($this->createStub(Lookup::class), $this->createStub(StoreRootCategory::class));

        try {
            $resolver->resolve($this->rule(targetType: 'blog_post'), [], 1);
            $this->fail('An unknown type must not resolve.');
        } catch (UnresolvableTargetException $exception) {
            $this->assertSame(UnresolvableTargetException::INVALID, $exception->getReason());
            $this->assertStringContainsString('"blog_post"', $exception->getMessage());
        }
    }

    /**
     * @dataProvider entityTypes
     * @param string $type
     */
    #[DataProvider('entityTypes')]
    public function testAnEntityResolvesToItsPathInTheStoreView(string $type): void
    {
        $lookup = $this->createMock(Lookup::class);
        $lookup->expects($this->once())->method('findEntityPath')->with($type, 42, 3)->willReturn('the-entity.html');

        $location = (new Resolver($lookup, $this->createStub(StoreRootCategory::class)))->resolve(
            $this->rule($type, null, 42),
            ['ignored'],
            3
        );

        $this->assertSame('the-entity.html', $location);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function entityTypes(): array
    {
        return ['product' => ['product'], 'category' => ['category'], 'CMS page' => ['cms_page']];
    }

    public function testAnEntityThatCantBeReachedMakesTheRuleNotMatch(): void
    {
        $lookup = $this->createStub(Lookup::class);
        $lookup->method('findEntityPath')->willReturn(null);

        try {
            (new Resolver($lookup, $this->createStub(StoreRootCategory::class)))->resolve(
                $this->rule('cms_page', null, 42),
                [],
                3
            );
            $this->fail('An unreachable entity must not resolve.');
        } catch (UnresolvableTargetException $exception) {
            $this->assertSame(UnresolvableTargetException::ENTITY_UNAVAILABLE, $exception->getReason());
            $this->assertStringContainsString('rule 9 skipped in store view 3', $exception->getMessage());
            $this->assertStringContainsString('cms page 42', $exception->getMessage());
        }
    }

    public function testTheUnreachableEntityMessageIsExact(): void
    {
        $lookup = $this->createStub(Lookup::class);
        $lookup->method('findEntityPath')->willReturn(null);

        try {
            (new Resolver($lookup, $this->createStub(StoreRootCategory::class)))
                ->resolve($this->rule('cms_page', null, 42), [], 3);
            $this->fail('An unreachable entity must not resolve.');
        } catch (UnresolvableTargetException $exception) {
            $this->assertSame(
                'Redirect rule 9 skipped in store view 3: its target cms page 42 is missing, switched off,'
                . ' or has no URL in that store view. The next matching rule answers instead.',
                $exception->getMessage()
            );
        }
    }

    public function testCapturesAreNumberedFromOneWhateverKeysTheyArrivedWith(): void
    {
        $resolver = new Resolver($this->createStub(Lookup::class), $this->createStub(StoreRootCategory::class));

        $this->assertSame('x', $resolver->resolve($this->rule(targetPath: '$1'), [2 => 'x'], 1));
    }

    /**
     * @dataProvider categoryZeroStores
     * @param int|null $resolvedRoot What StoreRootCategory makes of category 0 in the store view
     * @param string $reason
     */
    #[DataProvider('categoryZeroStores')]
    public function testCategoryZeroHasNoPageInAnyStoreViewAndTheReasonSaysWhy(?int $resolvedRoot, string $reason): void
    {
        $lookup = $this->createMock(Lookup::class);
        $lookup->expects($this->never())->method('findEntityPath');
        $root = $this->createMock(StoreRootCategory::class);
        $root->expects($this->once())->method('resolveTarget')->with(0, 3)->willReturn($resolvedRoot);

        try {
            (new Resolver($lookup, $root))->resolve($this->rule('category', null, 0), [], 3);
            $this->fail('Category 0 must not resolve to a page.');
        } catch (UnresolvableTargetException $exception) {
            $this->assertSame(UnresolvableTargetException::ROOT_CATEGORY, $exception->getReason());
            $this->assertSame(
                'Redirect rule 9 skipped in store view 3: its target is the installation root category (0), '
                . $reason . ' The next matching rule answers instead.',
                $exception->getMessage()
            );
        }
    }

    /**
     * @return array<string, array{0: int|null, 1: string}>
     */
    public static function categoryZeroStores(): array
    {
        return [
            'a store whose root is 0'       => [1, 'which has no page to send a visitor to.'],
            'a store with a root of its own' => [
                null,
                'which applies only in stores whose root category is 0, and this store view\'s store has a root'
                . ' category of its own.',
            ],
        ];
    }

    public function testOnlyACategoryTargetIsTheInstallationRoot(): void
    {
        $lookup = $this->createStub(Lookup::class);
        $lookup->method('findEntityPath')->willReturn(null);

        try {
            (new Resolver($lookup, $this->createStub(StoreRootCategory::class)))
                ->resolve($this->rule('product', null, 0), [], 3);
            $this->fail('An unreachable entity must not resolve.');
        } catch (UnresolvableTargetException $exception) {
            $this->assertSame(UnresolvableTargetException::ENTITY_UNAVAILABLE, $exception->getReason());
        }
    }

    public function testAnEntityTargetWithoutAnIdIsNotLookedUp(): void
    {
        $lookup = $this->createMock(Lookup::class);
        $lookup->expects($this->never())->method('findEntityPath');

        try {
            (new Resolver($lookup, $this->createStub(StoreRootCategory::class)))
                ->resolve($this->rule('product', null), [], 3);
            $this->fail('An entity target without an ID must not resolve.');
        } catch (UnresolvableTargetException $exception) {
            $this->assertSame(UnresolvableTargetException::ENTITY_UNAVAILABLE, $exception->getReason());
            $this->assertStringContainsString('product (none set)', $exception->getMessage());
        }
    }

    /**
     * A rule row, rule 9.
     *
     * @param string $targetType
     * @param string|null $targetPath
     * @param int|null $targetEntityId
     * @return mixed[]
     * @phpstan-return array{
     *     redirect_id: int,
     *     request_path: string,
     *     target_type: string,
     *     target_path: string|null,
     *     target_entity_id: int|null,
     *     redirect_type: int,
     *     source: string,
     *     sort_order: int,
     *     store_id: int
     * }
     */
    private function rule(string $targetType = 'url', ?string $targetPath = 'new', ?int $targetEntityId = null): array
    {
        return [
            'redirect_id'      => 9,
            'request_path'     => 'old/*',
            'target_type'      => $targetType,
            'target_path'      => $targetPath,
            'target_entity_id' => $targetEntityId,
            'redirect_type'    => 301,
            'source'           => 'manual',
            'sort_order'       => 0,
            'store_id'         => 1,
        ];
    }
}
