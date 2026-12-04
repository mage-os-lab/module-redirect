<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Import;

use MageOS\Redirect\Model\Import\Behavior;
use PHPUnit\Framework\TestCase;

/**
 * The behaviours offered in the import form: core's three codes, each with a note for this entity only.
 */
class BehaviorTest extends TestCase
{
    public function testTheThreeCoreBehaviourCodesAreOffered(): void
    {
        $this->assertSame(['append', 'replace', 'delete'], array_keys((new Behavior())->toArray()));
        $this->assertSame('mageos_redirect', (new Behavior())->getCode());
    }

    public function testTheBehavioursAndTheirNotesAreWordedExactly(): void
    {
        $behavior = new Behavior();

        $this->assertSame(
            ['append' => 'Add/Update', 'replace' => 'Replace', 'delete' => 'Delete'],
            array_map('strval', $behavior->toArray())
        );
        $this->assertSame(
            [
                'append'  => 'A row updates the rule with the same request path, source and stores, or creates a new'
                    . ' one. Other rules are left alone. A row that clashes with a different rule is refused.',
                'replace' => 'As Add/Update, and then every rule the file does not list is deleted, for each source'
                    . ' (manual or automatic) that the file contains. Export first if you want a copy of what is'
                    . ' there now.',
                'delete'  => 'Each row deletes the rule with the same request path, source and stores. Only those'
                    . ' three columns are read. A row that matches no rule is refused.',
            ],
            array_map('strval', $behavior->getNotes('mageos_redirect'))
        );
    }

    public function testEachBehaviourHasANoteForThisEntityAndNoneForAnother(): void
    {
        $behavior = new Behavior();

        $this->assertSame(['append', 'replace', 'delete'], array_keys($behavior->getNotes('mageos_redirect')));
        $this->assertSame([], $behavior->getNotes('catalog_product'));
    }
}
