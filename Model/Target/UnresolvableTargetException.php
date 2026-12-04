<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Target;

/**
 * A rule's target can't be turned into a location in a store view, so the rule doesn't match there.
 *
 * Thrown by Resolver and caught by the matcher, which then skips the rule as if it were absent and
 * lets the next rule in precedence order answer (PLAN-I §6.4 step 6). The reason is a code the
 * matcher's trace reports; the message is the sentence the log gets.
 */
class UnresolvableTargetException extends \RuntimeException
{
    /**
     * The product, category or CMS page is missing, switched off, or has no URL in the store view.
     */
    public const ENTITY_UNAVAILABLE = 'entity_unavailable';

    /**
     * The target itself is unusable: no URL, an unknown type, or a `$n` the pattern has no capture
     * for. Only a rule written past the validator can be like this.
     */
    public const INVALID = 'target_invalid';

    /**
     * The target is category 0, the installation root: it has no page in any store view, and applies
     * only where the store's root category is 0 (an automatic rule treats it as an unavailable
     * category; a manual rule is skipped).
     */
    public const ROOT_CATEGORY = 'root_category';

    /**
     * @param string $reason ENTITY_UNAVAILABLE, INVALID or ROOT_CATEGORY
     * @param string $message
     */
    public function __construct(
        private readonly string $reason,
        string $message
    ) {
        parent::__construct($message);
    }

    /**
     * Why the target couldn't be resolved: ENTITY_UNAVAILABLE, INVALID or ROOT_CATEGORY.
     *
     * @return string
     */
    public function getReason(): string
    {
        return $this->reason;
    }
}
