<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Ui\TestUrl;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Model\Explain;
use MageOS\Redirect\Ui\TestUrl\Inspector;
use MageOS\Redirect\Ui\TestUrl\Narrator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Input is checked before the matcher is asked, and the matcher is asked for the real store view.
 */
class InspectorTest extends TestCase
{
    public function testItExplainsTheTrimmedUrlInTheStoreViewAndWordsTheAnswer(): void
    {
        $explanation = ['marker' => true];
        $explain     = $this->createMock(Explain::class);
        $explain->expects($this->once())->method('explain')->with('/old', 3)->willReturn($explanation);
        $narrator = $this->createMock(Narrator::class);
        $narrator->expects($this->once())->method('narrate')->with($explanation, 'French')
            ->willReturn(['conclusion' => 'ok']);
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn('3');
        $store->method('getName')->willReturn('French');
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturnCallback(
            static fn (int $storeId): Store => $storeId === 3 ? $store : throw new NoSuchEntityException()
        );

        $report = (new Inspector($explain, $narrator, $storeManager))->inspect("  /old\n", 3);

        $this->assertSame(['conclusion' => 'ok'], $report);
    }

    public function testTheFirstRealStoreViewIsAcceptedAndEachRefusalHasItsOwnWords(): void
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn('1');
        $store->method('getName')->willReturn('Default');
        $explain = $this->createStub(Explain::class);
        $explain->method('explain')->willReturn([]);
        $manager = $this->createStub(StoreManagerInterface::class);
        $manager->method('getStore')->willReturnCallback(
            static fn (int $storeId): Store => $storeId === 1 ? $store : throw new NoSuchEntityException()
        );
        $inspector = new Inspector($explain, $this->createStub(Narrator::class), $manager);

        $this->assertSame([], $inspector->inspect('/a', 1));

        $messages = [];
        foreach ([['', 1], ['/a', 0], ['/a', 5]] as [$url, $storeId]) {
            try {
                $inspector->inspect($url, $storeId);
                $this->fail('Accepted.');
            } catch (LocalizedException $e) {
                $messages[] = $e->getMessage();
            }
        }
        $this->assertSame(
            ['Enter the address or path to test.', 'Choose a store.', 'The chosen store does not exist.'],
            $messages
        );
    }

    /**
     * @dataProvider refusals
     * @param string $url
     * @param int $storeId
     * @param bool $storeExists
     */
    #[DataProvider('refusals')]
    public function testBadInputIsRefusedBeforeAnythingIsMatched(string $url, int $storeId, bool $storeExists): void
    {
        $explain = $this->createMock(Explain::class);
        $explain->expects($this->never())->method('explain');
        $storeManager = $this->createStub(StoreManagerInterface::class);
        if ($storeExists) {
            $storeManager->method('getStore')->willReturn($this->createStub(Store::class));
        } else {
            $storeManager->method('getStore')->willThrowException(new NoSuchEntityException());
        }

        $this->expectException(LocalizedException::class);

        (new Inspector($explain, new Narrator(), $storeManager))->inspect($url, $storeId);
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: bool}>
     */
    public static function refusals(): array
    {
        return [
            'empty URL'           => ['', 1, true],
            'blank URL'           => [" \t ", 1, true],
            'the admin pseudo store' => ['/old', 0, true],
            'unknown store'       => ['/old', 99, false],
        ];
    }
}
