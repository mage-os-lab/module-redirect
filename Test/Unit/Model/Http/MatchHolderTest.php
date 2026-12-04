<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Http;

use MageOS\Redirect\Api\Data\MatchResultInterface;
use MageOS\Redirect\Model\Http\MatchHolder;
use PHPUnit\Framework\TestCase;

/**
 * The holder is the only way an answer reaches the redirect controller, so it must give an answer
 * to one controller once and never carry it into another request (AC-20).
 */
class MatchHolderTest extends TestCase
{
    public function testAnEmptyHolderGivesNothing(): void
    {
        $this->assertNull((new MatchHolder())->take());
    }

    public function testTheHeldAnswerIsTakenOnce(): void
    {
        $holder = new MatchHolder();
        $result = $this->createStub(MatchResultInterface::class);
        $holder->hold($result);

        $this->assertSame($result, $holder->take());
        $this->assertNull($holder->take(), 'A second take() would serve the answer twice.');
    }

    public function testALaterAnswerReplacesAnEarlierOne(): void
    {
        $holder = new MatchHolder();
        $later  = $this->createStub(MatchResultInterface::class);
        $holder->hold($this->createStub(MatchResultInterface::class));
        $holder->hold($later);

        $this->assertSame($later, $holder->take());
    }

    public function testResetStateForgetsTheAnswer(): void
    {
        $holder = new MatchHolder();
        $holder->hold($this->createStub(MatchResultInterface::class));

        $holder->_resetState();

        $this->assertNull($holder->take());
    }
}
