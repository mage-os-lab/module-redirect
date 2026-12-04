<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Import;

use Magento\Framework\Phrase;

/**
 * What an import will do, worked out before anything is written: the problems found, or the rules to
 * delete, update and create.
 *
 * A plan with problems is never executed.
 */
class Plan
{
    /**
     * @param Phrase[][] $errors Row key => problems
     * @param int[] $deleteIds Rules to delete
     * @param Row[] $updates Rule ID => the row to apply to it
     * @param Row[] $creates Rows that make new rules, in file order
     */
    public function __construct(
        public readonly array $errors = [],
        public readonly array $deleteIds = [],
        public readonly array $updates = [],
        public readonly array $creates = []
    ) {
    }

    /**
     * Whether the file may be written.
     *
     * @return bool
     */
    public function isValid(): bool
    {
        return $this->errors === [];
    }
}
