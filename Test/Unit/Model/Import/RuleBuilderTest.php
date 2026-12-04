<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Import;

use MageOS\Redirect\Model\Import\Row;
use MageOS\Redirect\Model\Import\RuleBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The one mapping of a row onto a rule, and the test of whether a stored rule already equals a row
 * (so an unchanged re-import writes nothing).
 *
 * The factory behind build() is generated, so it is tested apart (RuleBuilderFactoryTest); apply()
 * and differs() don't use it, and the builder is made without its constructor.
 */
class RuleBuilderTest extends TestCase
{
    use BuildsRules;

    public function testApplyPutsEveryFieldOfTheRowOnTheRule(): void
    {
        $rule = $this->newRule(['redirect_id' => 9, 'hits' => 4]);

        $this->builder()->apply($rule, $this->row());

        $this->assertSame('Old/Page', $rule->getRequestPath());
        $this->assertSame('product', $rule->getTargetType());
        $this->assertNull($rule->getTargetPath());
        $this->assertSame(42, $rule->getTargetEntityId());
        $this->assertSame(302, $rule->getRedirectType());
        $this->assertTrue($rule->getNotFoundOnly());
        $this->assertFalse($rule->getIsActive());
        $this->assertSame('2030-01-01 00:00:00', $rule->getExpiresAt());
        $this->assertSame('auto', $rule->getSource());
        $this->assertSame('note', $rule->getComment());
        $this->assertSame(7, $rule->getSortOrder());
        $this->assertSame([1, 2], $rule->getStoreIds());
        $this->assertSame(9, $rule->getRedirectId(), 'The rule keeps its ID.');
        $this->assertSame(4, $rule->getHits(), 'The rule keeps its hits.');
    }

    public function testARuleEqualToTheRowDoesNotDiffer(): void
    {
        $rule = $this->newRule();
        $this->builder()->apply($rule, $this->row());
        $rule->setRequestPath('Old/Page');
        $rule->setStoreIds([2, 1]);

        $this->assertFalse($this->builder()->differs($rule, $this->row()));
    }

    /**
     * @dataProvider changes
     * @param string $method
     * @param mixed $value
     */
    #[DataProvider('changes')]
    public function testAnyFieldThatChangedMakesTheRuleDiffer(string $method, mixed $value): void
    {
        $rule = $this->newRule();
        $this->builder()->apply($rule, $this->row());
        $rule->setRequestPath('Old/Page');
        $rule->$method($value);

        $this->assertTrue($this->builder()->differs($rule, $this->row()));
    }

    /**
     * @return array<string, array{0: string, 1: mixed}>
     */
    public static function changes(): array
    {
        return [
            'path'        => ['setRequestPath', 'old/page'],
            'target type' => ['setTargetType', 'url'],
            'target path' => ['setTargetPath', 'x'],
            'entity'      => ['setTargetEntityId', 43],
            'type'        => ['setRedirectType', 301],
            'not found'   => ['setNotFoundOnly', false],
            'active'      => ['setIsActive', true],
            'expiry'      => ['setExpiresAt', null],
            'source'      => ['setSource', 'manual'],
            'comment'     => ['setComment', null],
            'priority'    => ['setSortOrder', 0],
            'stores'      => ['setStoreIds', [1]],
        ];
    }

    /**
     * @return Row
     */
    private function row(): Row
    {
        return new Row(
            0,
            'Old/Page',
            'Old/Page',
            [1, 2],
            'auto',
            'product',
            null,
            42,
            302,
            true,
            false,
            '2030-01-01 00:00:00',
            'note',
            7
        );
    }

    /**
     * @return RuleBuilder
     */
    private function builder(): RuleBuilder
    {
        return (new \ReflectionClass(RuleBuilder::class))->newInstanceWithoutConstructor();
    }
}
