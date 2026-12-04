<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Target;

use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Model\Automatic\StoreRootCategory;
use MageOS\Redirect\Model\ResourceModel\Redirect\Lookup;

/**
 * Turns a matched rule's target into a location for one store view (PLAN-I §6.4 step 6).
 *
 * - A URL or path target has its `$1…$n` replaced by the pattern's captures. Each capture is
 *   re-encoded one path segment at a time, so a `/` in it stays a separator but nothing else it
 *   holds — `:`, `?`, `#`, `&`, `\`, `@`, a control character — can change what the target means.
 *   That is what keeps a capture out of the scheme, the host and the query.
 * - A product, category or CMS page target becomes that entity's own URL in the store view. One
 *   that is missing, switched off, or has no URL there makes the rule not match: the matcher skips
 *   it and the next rule in precedence order answers.
 * - Category 0, the installation root, has no page in any store view: it resolves (to the tree root)
 *   only in store views whose store has no root category of its own, and doesn't apply anywhere
 *   else. Either way it makes the rule not match, with a reason that says which.
 *
 * The location is not yet safe to send: SafeLocation decides that.
 *
 * @phpstan-import-type RuleRow from Lookup
 */
class Resolver
{
    /**
     * @param Lookup $lookup
     * @param StoreRootCategory $storeRootCategory Says whether category 0 applies in a store view
     */
    public function __construct(
        private readonly Lookup $lookup,
        private readonly StoreRootCategory $storeRootCategory
    ) {
    }

    /**
     * The location a rule sends a request to in a store view.
     *
     * A path relative to the store view's base URL, or an absolute URL.
     *
     * @param mixed[] $rule
     * @param string[] $captures The pattern's captures, in order; [] for an exact rule
     * @param int $storeId
     * @phpstan-param RuleRow $rule
     * @throws UnresolvableTargetException The rule doesn't match in this store view
     * @return string
     */
    public function resolve(array $rule, array $captures, int $storeId): string
    {
        return match ($rule['target_type']) {
            RedirectInterface::TARGET_TYPE_URL => $this->substitute($rule, array_values($captures)),
            RedirectInterface::TARGET_TYPE_PRODUCT,
            RedirectInterface::TARGET_TYPE_CATEGORY,
            RedirectInterface::TARGET_TYPE_CMS_PAGE => $this->entityPath($rule, $storeId),
            default => throw new UnresolvableTargetException(
                UnresolvableTargetException::INVALID,
                \sprintf(
                    'Redirect rule %d has the unknown target type "%s".',
                    $rule['redirect_id'],
                    $rule['target_type']
                )
            ),
        };
    }

    /**
     * Encode a capture for use in a target: each path segment percent-encoded, `/` kept.
     *
     * @param string $capture Decoded, as matched
     * @return string
     */
    public function encodeCapture(string $capture): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $capture)));
    }

    /**
     * A URL or path target with its `$n` replaced.
     *
     * @param mixed[] $rule
     * @param string[] $captures
     * @phpstan-param RuleRow $rule
     * @phpstan-param list<string> $captures
     * @throws UnresolvableTargetException
     * @return string
     */
    private function substitute(array $rule, array $captures): string
    {
        $target = (string) $rule['target_path'];
        if (trim($target) === '') {
            throw new UnresolvableTargetException(
                UnresolvableTargetException::INVALID,
                \sprintf('Redirect rule %d has no target URL; the home page is written "/".', $rule['redirect_id'])
            );
        }

        return (string) preg_replace_callback(
            '/\$([1-9])/',
            function (array $reference) use ($rule, $captures): string {
                $number = (int) $reference[1];
                if (!isset($captures[$number - 1])) {
                    throw new UnresolvableTargetException(
                        UnresolvableTargetException::INVALID,
                        \sprintf(
                            'Redirect rule %d sends to $%d, but its request path has %d capture(s).',
                            $rule['redirect_id'],
                            $number,
                            \count($captures)
                        )
                    );
                }

                return $this->encodeCapture($captures[$number - 1]);
            },
            $target
        );
    }

    /**
     * An entity target's storefront path in the store view.
     *
     * @param mixed[] $rule
     * @param int $storeId
     * @phpstan-param RuleRow $rule
     * @throws UnresolvableTargetException
     * @return string
     */
    private function entityPath(array $rule, int $storeId): string
    {
        $entityId = $rule['target_entity_id'];
        if ($entityId === 0 && $rule['target_type'] === RedirectInterface::TARGET_TYPE_CATEGORY) {
            throw $this->rootCategory($rule, $storeId);
        }
        $path = $entityId === null ? null
            : $this->lookup->findEntityPath($rule['target_type'], $entityId, $storeId);
        if ($path === null) {
            throw new UnresolvableTargetException(
                UnresolvableTargetException::ENTITY_UNAVAILABLE,
                \sprintf(
                    'Redirect rule %d skipped in store view %d: its target %s %s is missing, switched off,'
                    . ' or has no URL in that store view. The next matching rule answers instead.',
                    $rule['redirect_id'],
                    $storeId,
                    str_replace('_', ' ', $rule['target_type']),
                    $entityId === null ? '(none set)' : (string) $entityId
                )
            );
        }

        return $path;
    }

    /**
     * Why a rule aimed at category 0 doesn't match in a store view.
     *
     * @param mixed[] $rule
     * @param int $storeId
     * @phpstan-param RuleRow $rule
     * @return UnresolvableTargetException
     */
    private function rootCategory(array $rule, int $storeId): UnresolvableTargetException
    {
        $appliesHere = $this->storeRootCategory->resolveTarget(0, $storeId) !== null;

        return new UnresolvableTargetException(
            UnresolvableTargetException::ROOT_CATEGORY,
            \sprintf(
                'Redirect rule %d skipped in store view %d: its target is the installation root category (0), %s'
                . ' The next matching rule answers instead.',
                $rule['redirect_id'],
                $storeId,
                $appliesHere
                    ? 'which has no page to send a visitor to.'
                    : 'which applies only in stores whose root category is 0, and this store view\'s store has'
                        . ' a root category of its own.'
            )
        );
    }
}
