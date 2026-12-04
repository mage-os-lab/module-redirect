<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model;

use Magento\Framework\ObjectManager\ResetAfterRequestInterface;
use MageOS\Redirect\Api\Data\MatchResultInterface;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Model\Automatic\Fallback;
use MageOS\Redirect\Model\Automatic\ProductRedirect;
use MageOS\Redirect\Model\Log\Throttle;
use MageOS\Redirect\Model\Redirect\PathNormaliser;
use MageOS\Redirect\Model\Redirect\Pattern;
use MageOS\Redirect\Model\Redirect\PatternIndex;
use MageOS\Redirect\Model\ResourceModel\Redirect\Lookup;
use MageOS\Redirect\Model\Target\QueryMerger;
use MageOS\Redirect\Model\Target\Resolver;
use MageOS\Redirect\Model\Target\SafeLocation;
use MageOS\Redirect\Model\Target\UnresolvableTargetException;

/**
 * The redirect matcher (PLAN-I §6.4): decides whether a request path is redirected, and where.
 *
 * In order:
 * 1. The store view's off switch: off, nothing matches and nothing is read. Likewise a request
 *    longer than MAX_REQUEST_LENGTH bytes (path plus query), in both stages, with a throttled warning.
 * 2. The stage: always-apply rules, or not-found-only rules.
 * 3. The request's candidates: the path as requested and decoded, each with the sorted query too.
 * 4. Exact rules, in one indexed query — only when the store view has any. Best first:
 *    query-specific, then made for the store view, then for all store views, then the lower
 *    priority number (`sort_order`), then the lowest ID. Case follows the database collation
 *    (insensitive) unless the store view matches case-sensitively, which adds a byte-exact check.
 * 5. Patterns, only when no exact rule answered: from the cached index, best first (longest
 *    literal prefix, fewest `*`, store view before all store views, lower priority number, lowest ID).
 * 6. The target: `$n` replaced, or the entity's URL in the store view. A target that can't be
 *    resolved makes the rule not match, and the next rule in order answers. A manual rule holding
 *    303 (written into the database by hand) skips this step: it answers with the home page.
 * 7. The open-redirect guard; a refused location also makes the rule not match.
 * 8. The request's query string carried over, if the store view keeps it.
 * 9. 301, 302, 303, 307 or 308 with the location; 410 with none.
 * In the not-found stage, when no rule answered: the automatic product redirect.
 *
 * Costs, with the rule cache warm: 0 queries when the switch is off or the store view has no
 * active rule for the stage; 1 for an exact match; 1 for a pattern match (the exact lookup, and
 * none when the store view has only patterns); an entity target adds 1.
 *
 * match() remembers each answer for the rest of the request (a router can run several times in
 * one request); _resetState() forgets them. decide() is the same work with every step recorded,
 * for Explain; it remembers nothing.
 *
 * @phpstan-import-type RuleRow from Lookup
 * @phpstan-import-type PatternRule from PatternIndex
 * @phpstan-import-type Index from PatternIndex
 * @phpstan-type Considered array{
 *     redirect_id: int,
 *     request_path: string,
 *     kind: string,
 *     store_id: int,
 *     sort_order: int,
 *     captures: list<string>,
 *     outcome: string,
 *     detail: string
 * }
 * @phpstan-type Decision array{
 *     stage: string,
 *     store_id: int,
 *     path: string,
 *     query: string,
 *     status: string,
 *     has_rules: bool,
 *     case_sensitive: bool,
 *     candidates: list<string>,
 *     considered: list<Considered>,
 *     automatic_asked: bool,
 *     result: MatchResultInterface|null
 * }
 */
class Matcher implements RedirectMatcherInterface, ResetAfterRequestInterface
{
    /**
     * Decision status: an answer was found.
     */
    public const STATUS_MATCHED = 'matched';

    /**
     * Decision status: redirects are switched off in the store view.
     */
    public const STATUS_DISABLED = 'disabled';

    /**
     * Decision status: the request is longer than MAX_REQUEST_LENGTH, so no rule was looked at.
     */
    public const STATUS_TOO_LONG = 'too_long';

    /**
     * The longest request, in bytes, that is matched.
     *
     * The length of the path without its leading slashes plus, when there is a query, one byte for
     * the `?` and the query's length: `strlen($path) - strspn($path, '/') + ($query !== '' ? 1 +
     * strlen($query) : 0)`, both raw and undecoded. Leading slashes don't count because the callers
     * differ there: the storefront passes its path info with its leading `/`, Test a URL and GraphQL
     * strip it, and all of them must meet the same limit. A request of exactly this length is matched;
     * one byte more matches no rule, in either stage, the automatic product redirect included. No
     * rule's path comes near it, and a single request must not make the matcher normalise, decode
     * and test patterns against arbitrary megabytes.
     */
    public const MAX_REQUEST_LENGTH = 8192;

    /**
     * Decision status: nothing answered.
     */
    public const STATUS_NO_MATCH = 'no_match';

    /**
     * A considered rule's kind.
     */
    public const KIND_EXACT    = 'exact';
    public const KIND_WILDCARD = 'wildcard';

    /**
     * A considered rule's outcome: it answered.
     */
    public const OUTCOME_MATCHED = 'matched';

    /**
     * A considered rule's outcome: case-sensitive matching is on and the rule's path differs in case.
     */
    public const OUTCOME_CASE_MISMATCH = 'case_mismatch';

    /**
     * A considered rule's outcome: its product, category or CMS page can't be reached in the store
     * view.
     */
    public const OUTCOME_ENTITY_UNAVAILABLE = UnresolvableTargetException::ENTITY_UNAVAILABLE;

    /**
     * A considered rule's outcome: its target or status code is unusable.
     */
    public const OUTCOME_TARGET_INVALID = UnresolvableTargetException::INVALID;

    /**
     * A considered rule's outcome: its category target is 0, the installation root, which has no page.
     */
    public const OUTCOME_ROOT_CATEGORY = UnresolvableTargetException::ROOT_CATEGORY;

    /**
     * A considered rule's outcome: the open-redirect guard refused its location.
     */
    public const OUTCOME_UNSAFE_TARGET = 'unsafe_target';

    /**
     * Answers given in this request, by stage, store view, path and query.
     *
     * @var array<string, MatchResultInterface|null>
     */
    private array $answers = [];

    /**
     * @param Config $config
     * @param PathNormaliser $normaliser
     * @param Lookup $lookup
     * @param PatternIndex $patternIndex
     * @param Pattern $pattern
     * @param Resolver $resolver
     * @param SafeLocation $safeLocation
     * @param QueryMerger $queryMerger
     * @param ProductRedirect $productRedirect
     * @param Throttle $throttle
     * @param Fallback $fallback What an automatic rule answers when its category is unavailable
     */
    public function __construct(
        private readonly Config $config,
        private readonly PathNormaliser $normaliser,
        private readonly Lookup $lookup,
        private readonly PatternIndex $patternIndex,
        private readonly Pattern $pattern,
        private readonly Resolver $resolver,
        private readonly SafeLocation $safeLocation,
        private readonly QueryMerger $queryMerger,
        private readonly ProductRedirect $productRedirect,
        private readonly Throttle $throttle,
        private readonly Fallback $fallback
    ) {
    }

    /**
     * @inheritDoc
     */
    public function match(string $path, string $query, int $storeId, string $stage): ?MatchResultInterface
    {
        $key = $stage . "\0" . $storeId . "\0" . $path . "\0" . $query;
        if (!\array_key_exists($key, $this->answers)) {
            $this->answers[$key] = $this->decide($path, $query, $storeId, $stage)['result'];
        }

        return $this->answers[$key];
    }

    /**
     * What match() decides, with every step recorded.
     *
     * The record holds the candidates looked up, each rule that matched the path and what became of
     * it, and the answer. For Explain (the `redirect:test` command and the admin's Test a URL page), so they describe
     * the storefront's own decision rather than one worked out again. Not part of the module's API:
     * it is this class's, and doesn't pass through a replacement of RedirectMatcherInterface.
     *
     * @param string $path As match()
     * @param string $query As match()
     * @param int $storeId
     * @param string $stage RedirectMatcherInterface::STAGE_ALWAYS or STAGE_NOT_FOUND
     * @throws \InvalidArgumentException An unknown stage
     * @return mixed[]
     * @phpstan-return Decision
     */
    public function decide(string $path, string $query, int $storeId, string $stage): array
    {
        if ($stage !== self::STAGE_ALWAYS && $stage !== self::STAGE_NOT_FOUND) {
            throw new \InvalidArgumentException(\sprintf('Unknown redirect stage "%s".', $stage));
        }
        $query    = ltrim($query, '?');
        $decision = [
            'stage'           => $stage,
            'store_id'        => $storeId,
            'path'            => $path,
            'query'           => $query,
            'status'          => self::STATUS_NO_MATCH,
            'has_rules'       => false,
            'case_sensitive'  => false,
            'candidates'      => [],
            'considered'      => [],
            'automatic_asked' => false,
            'result'          => null,
        ];
        if (!$this->config->isEnabled($storeId)) {
            $decision['status'] = self::STATUS_DISABLED;

            return $decision;
        }
        $length = \strlen($path) - strspn($path, '/') + ($query !== '' ? 1 + \strlen($query) : 0);
        if ($length > self::MAX_REQUEST_LENGTH) {
            $decision['status'] = self::STATUS_TOO_LONG;
            $this->throttle->warning(
                'too_long',
                \sprintf(
                    'MageOS_Redirect: a request of %d bytes (path and query string) is longer than the %d bytes'
                    . ' that are matched, so it was matched against no rule.',
                    $length,
                    self::MAX_REQUEST_LENGTH
                ),
                ['store_id' => $storeId, 'length' => $length, 'stage' => $stage]
            );

            return $decision;
        }

        $caseSensitive  = $this->config->isCaseSensitive($storeId);
        $candidates     = array_values($this->normaliser->requestCandidates($path, $query));
        $decodedPath    = $this->normaliser->decodedPath($path);
        $index          = $this->patternIndex->get($storeId, $stage, $caseSensitive);
        $considered     = [];
        $request        = [
            'store_id'       => $storeId,
            'stage'          => $stage,
            'path'           => $path,
            'query'          => $query,
            'case_sensitive' => $caseSensitive,
        ];

        $result = null;
        if ($this->patternIndex->hasExactRules($index)) {
            $result = $this->matchExact($candidates, $request, $considered);
        }
        if ($result === null) {
            $result = $this->matchPatterns($index, $decodedPath, $request, $considered);
        }
        if ($result === null && $stage === self::STAGE_NOT_FOUND) {
            $decision['automatic_asked'] = true;
            $result = $this->automaticAnswer($decodedPath, $request);
        }

        $decision['status']         = $result === null ? self::STATUS_NO_MATCH : self::STATUS_MATCHED;
        $decision['has_rules']      = $this->patternIndex->hasRules($index);
        $decision['case_sensitive'] = $caseSensitive;
        $decision['candidates']     = $candidates;
        $decision['considered']     = $considered;
        $decision['result']         = $result;

        return $decision;
    }

    /**
     * Forget this request's answers, so the next request asks again.
     *
     * @return void
     */
    public function _resetState(): void // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- framework interface
    {
        $this->answers = [];
    }

    /**
     * Step 4: the best exact rule that answers, or null.
     *
     * @param string[] $candidates
     * @param mixed[] $request
     * @param mixed[] $considered
     * @phpstan-param list<string> $candidates
     * @phpstan-param array{store_id: int, stage: string, path: string, query: string, case_sensitive: bool} $request
     * @phpstan-param list<Considered> $considered
     * @return MatchResultInterface|null
     */
    private function matchExact(array $candidates, array $request, array &$considered): ?MatchResultInterface
    {
        $rows = $this->lookup->findExact(
            $candidates,
            $request['store_id'],
            $request['stage'] === self::STAGE_NOT_FOUND
        );
        $seen = [];
        foreach ($this->rankExact($rows) as $row) {
            // A rule linked to the store view and to all store views comes back twice; the
            // ranking put the store view's row first.
            if (isset($seen[$row['redirect_id']])) {
                continue;
            }
            $seen[$row['redirect_id']] = true;

            if ($request['case_sensitive'] && !\in_array($row['request_path'], $candidates, true)) {
                $considered[] = $this->considered($row, self::KIND_EXACT, [], self::OUTCOME_CASE_MISMATCH, \sprintf(
                    'Redirect rule %d (%s) differs in case from the request, and matching is case-sensitive.',
                    $row['redirect_id'],
                    $row['request_path']
                ));
                continue;
            }
            $result = $this->answer($row, self::KIND_EXACT, [], $request, $considered);
            if ($result !== null) {
                return $result;
            }
        }

        return null;
    }

    /**
     * Step 5: the best pattern that matches and answers, or null.
     *
     * @param mixed[] $index
     * @param string $decodedPath
     * @param mixed[] $request
     * @param mixed[] $considered
     * @phpstan-param Index $index
     * @phpstan-param array{store_id: int, stage: string, path: string, query: string, case_sensitive: bool} $request
     * @phpstan-param list<Considered> $considered
     * @return MatchResultInterface|null
     */
    private function matchPatterns(
        array $index,
        string $decodedPath,
        array $request,
        array &$considered
    ): ?MatchResultInterface {
        if ($index['patterns'] === []) {
            return null;
        }
        $sortedQuery = $this->normaliser->sortQuery($request['query']);
        // A subject that isn't valid UTF-8 matches no pattern (the text can't be cut into characters);
        // that is logged at most once an hour, as the request is likely a probe.
        $validPath  = mb_check_encoding($decodedPath, 'UTF-8');
        $validQuery = mb_check_encoding($sortedQuery, 'UTF-8');
        if (!$validPath || !$validQuery) {
            $this->throttle->warning(
                'invalid_utf8',
                'A request path or query string that is not valid UTF-8 was matched against no wildcard rule.',
                ['store_id' => $request['store_id'], 'path' => substr(rawurlencode($decodedPath), 0, 200)]
            );
        }
        if (!$validPath) {
            return null;
        }
        foreach ($this->patternIndex->candidates($index, $decodedPath, $request['case_sensitive']) as $pattern) {
            if ($pattern['query'] && ($sortedQuery === '' || !$validQuery)) {
                continue;
            }
            $subject  = $pattern['query'] ? $decodedPath . '?' . $sortedQuery : $decodedPath;
            $captures = $this->pattern->captures($pattern['regex'], $subject);
            if ($captures === null) {
                continue;
            }
            $result = $this->answer($this->ruleOf($pattern), self::KIND_WILDCARD, $captures, $request, $considered);
            if ($result !== null) {
                return $result;
            }
        }

        return null;
    }

    /**
     * Steps 6 to 9 for a rule whose path matched: its answer, or null when it doesn't match after all.
     *
     * Null for an unusable target or a refused location, logged at most once an hour per rule.
     *
     * @param mixed[] $rule
     * @param string $kind
     * @param string[] $captures
     * @param mixed[] $request
     * @param mixed[] $considered
     * @phpstan-param RuleRow $rule
     * @phpstan-param list<string> $captures
     * @phpstan-param array{store_id: int, stage: string, path: string, query: string, case_sensitive: bool} $request
     * @phpstan-param list<Considered> $considered
     * @return MatchResultInterface|null
     */
    private function answer(
        array $rule,
        string $kind,
        array $captures,
        array $request,
        array &$considered
    ): ?MatchResultInterface {
        $storeId   = $request['store_id'];
        $automatic = $rule['source'] === RedirectInterface::SOURCE_AUTO;
        $type      = $rule['redirect_type'];

        if ($type === MatchResult::GONE) {
            $considered[] = $this->considered($rule, $kind, $captures, self::OUTCOME_MATCHED, '');

            return new MatchResult($rule['redirect_id'], $request['stage'], $type, null, $automatic);
        }
        if ($type === MatchResult::SEE_OTHER) {
            return $this->seeOtherAnswer($rule, $kind, $captures, $request, $considered);
        }
        if (!\in_array($type, MatchResult::REDIRECT_CODES, true)) {
            $this->skip($considered, $rule, $kind, $captures, self::OUTCOME_TARGET_INVALID, \sprintf(
                'Redirect rule %d has the status code %d, which is not 301, 302, 307, 308 or 410.',
                $rule['redirect_id'],
                $type
            ));

            return null;
        }

        try {
            $location = $this->resolver->resolve($rule, $captures, $storeId);
        } catch (UnresolvableTargetException $exception) {
            if ($automatic && \in_array(
                $exception->getReason(),
                [self::OUTCOME_ENTITY_UNAVAILABLE, self::OUTCOME_ROOT_CATEGORY],
                true
            )) {
                return $this->fallbackAnswer(
                    $rule,
                    $kind,
                    $captures,
                    $request,
                    $considered,
                    $exception->getReason(),
                    $exception->getMessage()
                );
            }
            $this->skip($considered, $rule, $kind, $captures, $exception->getReason(), $exception->getMessage());

            return null;
        }

        // An entity target's location comes from a url_rewrite request path: its template is "/", so an
        // absolute or protocol-relative path is refused rather than sent.
        $written = $rule['target_type'] === RedirectInterface::TARGET_TYPE_URL ? (string) $rule['target_path'] : '/';
        $secured = $this->safeLocation->secure($location, $storeId, $written);
        if ($secured === null) {
            $this->skip($considered, $rule, $kind, $captures, self::OUTCOME_UNSAFE_TARGET, \sprintf(
                'Redirect rule %d skipped in store view %d: the open-redirect guard refused its location'
                . ' (a scheme other than http or https, another host than the target names, a user name in the'
                . ' URL, or a control character). The next matching rule answers instead.',
                $rule['redirect_id'],
                $storeId
            ), ['location' => $location]);

            return null;
        }
        if ($request['query'] !== '' && $this->config->isQueryKept($storeId)) {
            $secured = $this->queryMerger->merge($secured, $request['query']);
        }
        if ($this->redirectsToItself($secured, $request)) {
            $this->skipLoop($considered, $rule, $kind, $captures);

            return null;
        }
        $considered[] = $this->considered($rule, $kind, $captures, self::OUTCOME_MATCHED, '');

        return new MatchResult($rule['redirect_id'], $request['stage'], $type, $secured, $automatic);
    }

    /**
     * Whether a rule's final location is the URL that was requested.
     *
     * The one guard against a redirect loop that the rule's own fields can't show: a query-specific rule
     * (`?utm_source=x`) sent to `/` with the query kept, or a 303 on the home page, carries the request's
     * query over and lands on the request. Compared after the query merge, on the path and the sorted
     * query as the matcher already compares them (trimmed or decoded path; letter case as the store view
     * is set to match it).
     *
     * @param string $location The absolute location after the query merge
     * @param mixed[] $request
     * @phpstan-param array{store_id: int, stage: string, path: string, query: string, case_sensitive: bool} $request
     * @return bool
     */
    private function redirectsToItself(string $location, array $request): bool
    {
        $relative = $this->safeLocation->relativeToBase($location, $request['store_id']);
        if ($relative === null) {
            return false;
        }
        [$targetPath, $targetQuery] = array_pad(explode('?', $relative, 2), 2, '');
        $target  = $this->urlForms($targetPath, $targetQuery, $request['case_sensitive']);
        $current = $this->urlForms($request['path'], $request['query'], $request['case_sensitive']);

        return array_intersect($target, $current) !== [];
    }

    /**
     * The forms a path and its whole query can be compared in: trimmed and decoded, query sorted.
     *
     * @param string $path
     * @param string $query Without `?`
     * @param bool $caseSensitive
     * @return string[]
     */
    private function urlForms(string $path, string $query, bool $caseSensitive): array
    {
        $forms = $this->normaliser->requestCandidates($path, $query);
        // With a query, requestCandidates() lists the path-only forms first and the with-query forms after.
        if ($this->normaliser->sortQuery($query) !== '') {
            $forms = \array_slice($forms, intdiv(\count($forms), 2));
        }

        return $caseSensitive ? $forms : array_map('mb_strtolower', $forms);
    }

    /**
     * Record a rule skipped because its location would be the requested URL, and log it (throttled).
     *
     * @param mixed[] $considered
     * @param mixed[] $rule
     * @param string $kind
     * @param string[] $captures
     * @phpstan-param RuleRow $rule
     * @phpstan-param list<string> $captures
     * @phpstan-param list<Considered> $considered
     * @return void
     */
    private function skipLoop(array &$considered, array $rule, string $kind, array $captures): void
    {
        $this->skip($considered, $rule, $kind, $captures, self::OUTCOME_TARGET_INVALID, \sprintf(
            'Redirect rule %d would redirect a URL to itself (its location, with the query string carried over,'
            . ' is the requested URL), so it is skipped. The next matching rule answers instead.',
            $rule['redirect_id']
        ));
    }

    /**
     * A rule holding the status code 303: the store's home page if manual, no match if automatic.
     *
     * 303 is not offered anywhere: the validator refuses it on every save path, and only an admin writing
     * it into a manual rule's row can have one. Such a rule answers 303 with the store's home page,
     * whatever its target, so its target is never read. The location is the relative template `/`
     * through the same guard the automatic home fallback uses. An automatic rule holding 303 is as
     * invalid as one holding any other unknown code: nothing in the module writes it.
     *
     * @param mixed[] $rule
     * @param string $kind
     * @param string[] $captures
     * @param mixed[] $request
     * @param mixed[] $considered
     * @phpstan-param RuleRow $rule
     * @phpstan-param list<string> $captures
     * @phpstan-param array{store_id: int, stage: string, path: string, query: string, case_sensitive: bool} $request
     * @phpstan-param list<Considered> $considered
     * @return MatchResultInterface|null
     */
    private function seeOtherAnswer(
        array $rule,
        string $kind,
        array $captures,
        array $request,
        array &$considered
    ): ?MatchResultInterface {
        $storeId = $request['store_id'];
        if ($rule['source'] === RedirectInterface::SOURCE_AUTO) {
            $this->skip($considered, $rule, $kind, $captures, self::OUTCOME_TARGET_INVALID, \sprintf(
                'Automatic redirect rule %d has the status code 303, which only a manual rule may hold.',
                $rule['redirect_id']
            ));

            return null;
        }

        $secured = $this->safeLocation->secure('/', $storeId, '/');
        if ($secured === null) {
            $this->skip($considered, $rule, $kind, $captures, self::OUTCOME_UNSAFE_TARGET, \sprintf(
                'Redirect rule %d skipped in store view %d: the open-redirect guard refused the store\'s home page.'
                . ' The next matching rule answers instead.',
                $rule['redirect_id'],
                $storeId
            ));

            return null;
        }
        if ($request['query'] !== '' && $this->config->isQueryKept($storeId)) {
            $secured = $this->queryMerger->merge($secured, $request['query']);
        }
        if ($this->redirectsToItself($secured, $request)) {
            $this->skipLoop($considered, $rule, $kind, $captures);

            return null;
        }
        $considered[] = $this->considered($rule, $kind, $captures, self::OUTCOME_MATCHED, '');

        return new MatchResult($rule['redirect_id'], $request['stage'], MatchResult::SEE_OTHER, $secured, false);
    }

    /**
     * Steps 7 and 8 for the automatic product redirect, which has no rule to go through answer().
     *
     * Its location passes the open-redirect guard like a rule's: one the guard refuses is no match,
     * logged at most once an hour, so the request falls through to Magento's own 404. So is one that
     * would redirect the URL to itself, as a rule's would be (a custom fallback URL set to the
     * product's own URL does). A 410 has no location and passes through.
     *
     * @param string $decodedPath
     * @param mixed[] $request
     * @phpstan-param array{store_id: int, stage: string, path: string, query: string, case_sensitive: bool} $request
     * @return MatchResultInterface|null
     */
    private function automaticAnswer(string $decodedPath, array $request): ?MatchResultInterface
    {
        $storeId = $request['store_id'];
        $answer  = $this->guardAutomatic(
            $this->productRedirect->resolve($decodedPath, $storeId),
            $request['query'],
            $storeId
        );
        if ($this->loopsBack($answer, $request)) {
            $this->throttle->warning(
                'automatic_loop',
                \sprintf(
                    'The automatic product redirect for store view %d was skipped: its location, with the query'
                    . ' string carried over, is the requested URL, so it would redirect the URL to itself.'
                    . ' Magento\'s own not-found page answers instead.',
                    $storeId
                ),
                ['store_id' => $storeId, 'outcome' => self::OUTCOME_TARGET_INVALID]
            );

            return null;
        }

        return $answer;
    }

    /**
     * Whether an automatic answer would redirect the URL to itself.
     *
     * A rule's own answer is checked in answer() and seeOtherAnswer(). An automatic answer (the product
     * redirect, an automatic rule's fallback) is built outside them, so it is checked here, after the
     * query is carried over, as a rule's is.
     *
     * @param MatchResultInterface|null $answer
     * @param mixed[] $request
     * @phpstan-param array{store_id: int, stage: string, path: string, query: string, case_sensitive: bool} $request
     * @return bool
     */
    private function loopsBack(?MatchResultInterface $answer, array $request): bool
    {
        $location = $answer?->getLocation();

        return $location !== null && $this->redirectsToItself($location, $request);
    }

    /**
     * An automatic rule whose category is gone or inactive answers with the store view's fallback
     * (PLAN-I §6.8), not by being skipped as a manual rule would.
     *
     * The rule is recorded as unavailable and logged at most once an hour, as a skipped rule is; the
     * fallback's answer is guarded like any automatic answer. A plain-404 fallback answers nothing,
     * so the next rule in order answers, as for a manual rule. So does a fallback that would redirect
     * the URL to itself (a custom fallback URL that is the rule's own path): the rule is recorded and
     * logged as skipped for that reason instead.
     *
     * @param mixed[] $rule
     * @param string $kind
     * @param string[] $captures
     * @param mixed[] $request
     * @param mixed[] $considered
     * @param string $reason The resolver's reason (ENTITY_UNAVAILABLE or ROOT_CATEGORY), recorded as the skip's outcome
     * @param string $message The resolver's message, shown for a ROOT_CATEGORY skip, not the generic text
     * @phpstan-param RuleRow $rule
     * @phpstan-param list<string> $captures
     * @phpstan-param array{store_id: int, stage: string, path: string, query: string, case_sensitive: bool} $request
     * @phpstan-param list<Considered> $considered
     * @return MatchResultInterface|null
     */
    private function fallbackAnswer(
        array $rule,
        string $kind,
        array $captures,
        array $request,
        array &$considered,
        string $reason = self::OUTCOME_ENTITY_UNAVAILABLE,
        string $message = ''
    ): ?MatchResultInterface {
        $storeId = $request['store_id'];
        $answer  = $this->guardAutomatic(
            $this->fallback->answer($storeId, $rule['redirect_id'], $rule['redirect_type']),
            $request['query'],
            $storeId
        );
        if ($this->loopsBack($answer, $request)) {
            $this->skip($considered, $rule, $kind, $captures, self::OUTCOME_TARGET_INVALID, \sprintf(
                'Automatic redirect rule %d would answer with the store view\'s fallback ("%s"), which would'
                . ' redirect a URL to itself (its location, with the query string carried over, is the requested'
                . ' URL), so the rule is skipped. The next matching rule answers instead.',
                $rule['redirect_id'],
                $this->fallbackName($storeId)
            ));

            return null;
        }
        if ($rule['target_type'] === RedirectInterface::TARGET_TYPE_CATEGORY
            && $this->fallback->isStoreRoot((int) $rule['target_entity_id'], $storeId)
        ) {
            // Expected, not a fault: a product with no reachable category (every import delete)
            // targets the root category, which has no page, so the fallback is the normal answer.
            $considered[] = $this->considered(
                $rule,
                $kind,
                $captures,
                self::OUTCOME_ENTITY_UNAVAILABLE,
                \sprintf(
                    'Automatic redirect rule %d targets the store view\'s root category, which has no page,'
                    . ' so the store view\'s fallback ("%s") answers.',
                    $rule['redirect_id'],
                    $this->fallbackName($storeId)
                )
            );
        } else {
            $detail = $reason === self::OUTCOME_ROOT_CATEGORY && $message !== ''
                ? \sprintf(
                    'Automatic redirect rule %d: %s (the store view\'s fallback ("%s") answers.)',
                    $rule['redirect_id'],
                    $message,
                    $this->fallbackName($storeId)
                )
                : \sprintf(
                    'Automatic redirect rule %d: its category is missing, switched off, or has no URL in store view %d,'
                    . ' so the store view\'s fallback ("%s") answers.',
                    $rule['redirect_id'],
                    $storeId,
                    $this->fallbackName($storeId)
                );
            $this->skip($considered, $rule, $kind, $captures, $reason, $detail);
        }

        return $answer;
    }

    /**
     * The name of the store view's fallback, for a log line.
     *
     * @param int $storeId
     * @return string
     */
    private function fallbackName(int $storeId): string
    {
        return $this->config->getFallback($storeId);
    }

    /**
     * Steps 7 and 8 for an automatic answer: the open-redirect guard, then the request's query.
     *
     * @param MatchResultInterface|null $answer
     * @param string $query The request's query string, without `?`
     * @param int $storeId
     * @return MatchResultInterface|null
     */
    private function guardAutomatic(?MatchResultInterface $answer, string $query, int $storeId): ?MatchResultInterface
    {
        $location = $answer?->getLocation();
        if ($answer === null || $location === null) {
            return $answer;
        }

        // A location derived from the store's own data (a product's URL, the home page) must be
        // relative to the store, so "/" is its template and an absolute or protocol-relative one is
        // refused. Only the configured custom fallback URL may be absolute: the template is itself.
        $configured = $this->config->getFallback($storeId) === Config::FALLBACK_URL
            && $location === $this->config->getFallbackUrl($storeId);
        $secured    = $this->safeLocation->secure($location, $storeId, $configured ? null : '/');
        if ($secured === null) {
            $this->throttle->warning(
                'automatic_unsafe_target',
                \sprintf(
                    'The automatic product redirect for store view %d was skipped: the open-redirect guard refused'
                    . ' its location (a scheme other than http or https, another host than the one it names, a'
                    . ' user name in the URL, or a control character).',
                    $storeId
                ),
                ['store_id' => $storeId, 'location' => $location, 'outcome' => self::OUTCOME_UNSAFE_TARGET]
            );

            return null;
        }
        if ($secured !== $location) {
            $answer = new MatchResult(
                $answer->getRedirectId(),
                $answer->getStage(),
                $answer->getStatusCode(),
                $secured,
                $answer->isAutomatic()
            );
        }

        return $this->keepQuery($answer, $query, $storeId);
    }

    /**
     * Step 8 for the automatic product redirect, which has no rule to go through answer().
     *
     * The request's query is merged into its location when the store view keeps it, the target's own
     * parameters winning. A 410 (no location), no answer, an empty query or the setting off pass
     * through unchanged.
     *
     * @param MatchResultInterface|null $result
     * @param string $query The request's query string, without `?`
     * @param int $storeId
     * @return MatchResultInterface|null
     */
    private function keepQuery(?MatchResultInterface $result, string $query, int $storeId): ?MatchResultInterface
    {
        $location = $result?->getLocation();
        if ($result === null || $location === null || $query === '' || !$this->config->isQueryKept($storeId)) {
            return $result;
        }

        return new MatchResult(
            $result->getRedirectId(),
            $result->getStage(),
            $result->getStatusCode(),
            $this->queryMerger->merge($location, $query),
            $result->isAutomatic()
        );
    }

    /**
     * Record a rule that matched the path but doesn't answer, and log why.
     *
     * @param mixed[] $considered
     * @param mixed[] $rule
     * @param string $kind
     * @param string[] $captures
     * @param string $outcome
     * @param string $detail
     * @param mixed[] $context
     * @phpstan-param list<Considered> $considered
     * @phpstan-param RuleRow $rule
     * @phpstan-param list<string> $captures
     * @return void
     */
    private function skip(
        array &$considered,
        array $rule,
        string $kind,
        array $captures,
        string $outcome,
        string $detail,
        array $context = []
    ): void {
        $considered[] = $this->considered($rule, $kind, $captures, $outcome, $detail);
        $this->throttle->warning($rule['redirect_id'], $detail, $context + [
            'store_id'     => $rule['store_id'],
            'request_path' => $rule['request_path'],
            'outcome'      => $outcome,
        ]);
    }

    /**
     * One entry of a decision's `considered` list.
     *
     * @param mixed[] $rule
     * @param string $kind
     * @param string[] $captures
     * @param string $outcome
     * @param string $detail
     * @phpstan-param RuleRow $rule
     * @phpstan-param list<string> $captures
     * @return mixed[]
     * @phpstan-return Considered
     */
    private function considered(array $rule, string $kind, array $captures, string $outcome, string $detail): array
    {
        return [
            'redirect_id'  => $rule['redirect_id'],
            'request_path' => $rule['request_path'],
            'kind'         => $kind,
            'store_id'     => $rule['store_id'],
            'sort_order'   => $rule['sort_order'],
            'captures'     => $captures,
            'outcome'      => $outcome,
            'detail'       => $detail,
        ];
    }

    /**
     * Exact rules in precedence order (§6.4 step 4).
     *
     * Query-specific first, then made for the store view before all store views, then the lower
     * priority number, then the lowest ID. Specificity decides first; the priority only separates
     * rules that tie on it, so an automatic rule at a more specific rung still beats a manual one.
     *
     * @param mixed[] $rows
     * @phpstan-param list<RuleRow> $rows
     * @return mixed[]
     * @phpstan-return list<RuleRow>
     */
    private function rankExact(array $rows): array
    {
        $keyed = [];
        foreach ($rows as $row) {
            $keyed[] = [
                'row' => $row,
                'key' => [
                    $this->pattern->hasQuery($row['request_path']) ? 0 : 1,
                    $row['store_id'] === 0 ? 1 : 0,
                    $row['sort_order'],
                    $row['redirect_id'],
                ],
            ];
        }
        usort($keyed, static fn (array $a, array $b): int => $a['key'] <=> $b['key']);

        return array_column($keyed, 'row');
    }

    /**
     * The rule fields of a compiled pattern.
     *
     * @param mixed[] $pattern
     * @phpstan-param PatternRule $pattern
     * @return mixed[]
     * @phpstan-return RuleRow
     */
    private function ruleOf(array $pattern): array
    {
        return [
            'redirect_id'      => $pattern['redirect_id'],
            'request_path'     => $pattern['request_path'],
            'target_type'      => $pattern['target_type'],
            'target_path'      => $pattern['target_path'],
            'target_entity_id' => $pattern['target_entity_id'],
            'redirect_type'    => $pattern['redirect_type'],
            'source'           => $pattern['source'],
            'sort_order'       => $pattern['sort_order'],
            'store_id'         => $pattern['store_id'],
        ];
    }
}
