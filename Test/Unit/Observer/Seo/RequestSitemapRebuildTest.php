<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Observer\Seo;

use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use MageOS\Redirect\Model\RulesChange;
use MageOS\Redirect\Observer\Seo\RequestSitemapRebuild;
use MageOS\Seo\Api\Sitemap\RebuildRequesterInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Seo's sitemaps are rebuilt once per event, and only when the set of redirected live URLs changed.
 *
 * @phpstan-import-type RuleState from RulesChange
 */
class RequestSitemapRebuildTest extends TestCase
{
    public function testAnAlwaysApplyChangeRequestsOneRebuildOfEveryType(): void
    {
        $requester = $this->createMock(RebuildRequesterInterface::class);
        $requester->expects($this->once())->method('request')->with(RebuildRequesterInterface::ALL_TYPES);

        $change = new RulesChange([
            $this->entry(1, null, $this->state('a')),
            $this->entry(2, null, $this->state('b')),
        ]);
        (new RequestSitemapRebuild($requester, $this->createStub(LoggerInterface::class)))
            ->execute($this->observer($change));
    }

    public function testATargetOnlyChangeRequestsNothing(): void
    {
        $requester = $this->createMock(RebuildRequesterInterface::class);
        $requester->expects($this->never())->method('request');

        $change = new RulesChange([$this->entry(1, $this->state('a'), $this->state('a'))]);
        (new RequestSitemapRebuild($requester, $this->createStub(LoggerInterface::class)))
            ->execute($this->observer($change));
    }

    public function testANotFoundOnlyRuleRequestsNothing(): void
    {
        $requester = $this->createMock(RebuildRequesterInterface::class);
        $requester->expects($this->never())->method('request');

        $change = new RulesChange([$this->entry(1, null, $this->state('a', notFoundOnly: true))]);
        (new RequestSitemapRebuild($requester, $this->createStub(LoggerInterface::class)))
            ->execute($this->observer($change));
    }

    public function testAnEventWithoutAChangeFailsLoudly(): void
    {
        $this->expectException(\LogicException::class);

        (new RequestSitemapRebuild(
            $this->createStub(RebuildRequesterInterface::class),
            $this->createStub(LoggerInterface::class)
        ))->execute(new Observer(['event' => new Event([])]));
    }

    public function testAFailedRequestIsLoggedAndNotRethrown(): void
    {
        $failure   = new \RuntimeException('queue down');
        $requester = $this->createStub(RebuildRequesterInterface::class);
        $requester->method('request')->willThrowException($failure);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            $this->identicalTo(
                'MageOS_Redirect: MageOS_Seo could not be asked to rebuild its sitemaps: queue down'
                . ' The rules are saved; the sitemaps will not reflect them until their next scheduled generation.'
            ),
            ['exception' => $failure]
        );

        $change = new RulesChange([$this->entry(1, null, $this->state('a'))]);
        (new RequestSitemapRebuild($requester, $logger))->execute($this->observer($change));
    }

    /**
     * @param RulesChange $change
     * @return Observer
     */
    private function observer(RulesChange $change): Observer
    {
        return new Observer(['event' => new Event([RulesChange::EVENT_KEY => $change])]);
    }

    /**
     * @param int $id
     * @param mixed[]|null $before
     * @param mixed[]|null $after
     * @phpstan-param RuleState|null $before
     * @phpstan-param RuleState|null $after
     * @return mixed[]
     * @phpstan-return array{redirect_id: int, before: RuleState|null, after: RuleState|null}
     */
    private function entry(int $id, ?array $before, ?array $after): array
    {
        return ['redirect_id' => $id, 'before' => $before, 'after' => $after];
    }

    /**
     * @param string $path
     * @param bool $notFoundOnly
     * @return mixed[]
     * @phpstan-return RuleState
     */
    private function state(string $path, bool $notFoundOnly = false): array
    {
        return [
            'request_path'   => $path,
            'store_ids'      => [0],
            'is_wildcard'    => false,
            'literal_prefix' => '',
            'not_found_only' => $notFoundOnly,
            'is_active'      => true,
        ];
    }
}
