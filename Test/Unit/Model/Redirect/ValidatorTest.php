<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Redirect;

use Magento\Framework\Api\AttributeValueFactory;
use Magento\Framework\Api\ExtensionAttributesFactory;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Phrase;
use Magento\Framework\Registry;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Model\Automatic\StoreRootCategory;
use MageOS\Redirect\Model\Redirect;
use MageOS\Redirect\Model\Redirect\PathNormaliser;
use MageOS\Redirect\Model\Redirect\Validator;
use MageOS\Redirect\Model\ResourceModel\Redirect as RedirectResource;
use MageOS\Redirect\Model\Target\UrlParts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every limit of PLAN-I §6.4 and AC-12, each refused with a message naming its field, and the
 * target checks that keep a rule from ever sending a visitor off the store or into a loop.
 *
 * The real PathNormaliser is used: the validator's job is to judge a path in its stored form, so
 * what it is given and what is stored must be the same function.
 */
class ValidatorTest extends TestCase
{
    /**
     * "Now" for every test: 2026-11-06 12:00:00 UTC.
     */
    private const NOW = 1793966400;

    public function testAValidRuleHasNoErrors(): void
    {
        $validator = $this->validator();

        $this->assertSame([], $validator->getErrors($this->rule()));
        $validator->validate($this->rule());
    }

    /**
     * @dataProvider validRules
     * @param array<string, mixed> $fields
     */
    #[DataProvider('validRules')]
    public function testTheseRulesAreAllowed(array $fields): void
    {
        $this->assertSame([], $this->messages($this->rule($fields)));
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function validRules(): array
    {
        $notFound = [RedirectInterface::NOT_FOUND_ONLY => 1];

        return [
            'five wildcards'                      => [[
                RedirectInterface::REQUEST_PATH => 'a/*/b/*/c/*/d/*/e/*',
                RedirectInterface::TARGET_PATH  => 'x/$1/$2/$3/$4/$5',
            ]],
            'slashes around the path'             => [[RedirectInterface::REQUEST_PATH => '/old-page.html/']],
            'a path of 255 characters'            => [[RedirectInterface::REQUEST_PATH => str_repeat('a', 255)]],
            'a bare * on a not-found-only rule'   => [$notFound + [RedirectInterface::REQUEST_PATH => '*']],
            'a capture in an absolute URL\'s path' => [[
                RedirectInterface::REQUEST_PATH => 'blog/*',
                RedirectInterface::TARGET_PATH  => 'https://blog.example.com/posts/$1?from=$1',
            ]],
            'an http URL'                         => [[RedirectInterface::TARGET_PATH => 'http://example.com']],
            'an absolute URL with a port'         => [[
                RedirectInterface::TARGET_PATH => 'https://partner.example:8443/x',
            ]],
            'an @ in an absolute URL\'s path'      => [[
                RedirectInterface::TARGET_PATH => 'https://partner.example/@me',
            ]],
            'a comment of 65535 bytes'            => [[RedirectInterface::COMMENT => str_repeat('a', 65535)]],
            'a 410 with no target'                => [[
                RedirectInterface::REDIRECT_TYPE => 410,
                RedirectInterface::TARGET_PATH   => null,
            ]],
            'a 410 on an entity type with no ID'  => [[
                RedirectInterface::REDIRECT_TYPE => 410,
                RedirectInterface::TARGET_TYPE   => RedirectInterface::TARGET_TYPE_PRODUCT,
            ]],
            'a product target'                    => [[
                RedirectInterface::TARGET_TYPE      => RedirectInterface::TARGET_TYPE_PRODUCT,
                RedirectInterface::TARGET_PATH      => null,
                RedirectInterface::TARGET_ENTITY_ID => 5,
            ]],
            'captures swapped are not a loop'     => [[
                RedirectInterface::REQUEST_PATH => 'a/*/b/*',
                RedirectInterface::TARGET_PATH  => 'a/$2/b/$1',
            ]],
            'the same path on another host'       => [[
                RedirectInterface::REQUEST_PATH => 'old',
                RedirectInterface::TARGET_PATH  => 'https://other.example.com/old',
            ]],
            'all store views'                     => [[RedirectInterface::STORE_IDS => [0]]],
            'an expiry a second from now'         => [[RedirectInterface::EXPIRES_AT => '2026-11-06 12:00:01']],
            'an automatic rule that is not-found-only' => [[
                RedirectInterface::SOURCE         => RedirectInterface::SOURCE_AUTO,
                RedirectInterface::NOT_FOUND_ONLY => 1,
            ]],
            'a colon later in a relative target'  => [[
                RedirectInterface::REQUEST_PATH => 'a/*',
                RedirectInterface::TARGET_PATH  => 'b/$1:c',
            ]],
            'a path of 255 multibyte characters'  => [[RedirectInterface::REQUEST_PATH => str_repeat('é', 255)]],
            'a target of exactly 1024 characters' => [[RedirectInterface::TARGET_PATH => str_repeat('a', 1024)]],
            'a target of 1024 multibyte characters' => [[RedirectInterface::TARGET_PATH => str_repeat('é', 1024)]],
            'entity ID 1'                         => [[
                RedirectInterface::TARGET_TYPE      => RedirectInterface::TARGET_TYPE_PRODUCT,
                RedirectInterface::TARGET_PATH      => null,
                RedirectInterface::TARGET_ENTITY_ID => 1,
            ]],
            'a 410 whose target is its own path'  => [[
                RedirectInterface::REQUEST_PATH  => 'old',
                RedirectInterface::TARGET_PATH   => 'old',
                RedirectInterface::REDIRECT_TYPE => 410,
            ]],
            'an upper-case scheme'                => [[RedirectInterface::TARGET_PATH => 'HTTPS://partner.example/x']],
            'letters whose bytes include C1 values' => [[
                RedirectInterface::REQUEST_PATH => 'ā/old',
                RedirectInterface::TARGET_PATH  => 'ā/new',
            ]],
        ];
    }

    /**
     * @dataProvider refusedRules
     * @param array<string, mixed> $fields
     * @param string $field The field the message must name
     * @param string $says Text the message must contain
     */
    #[DataProvider('refusedRules')]
    public function testARuleBreakingALimitIsRefusedNamingTheField(array $fields, string $field, string $says): void
    {
        $messages = $this->messages($this->rule($fields));

        $this->assertCount(1, $messages, implode("\n", $messages));
        $this->assertStringContainsString('"' . $field . '"', $messages[0]);
        $this->assertStringContainsString($says, $messages[0]);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: string}>
     */
    public static function refusedRules(): array
    {
        $path    = RedirectInterface::REQUEST_PATH;
        $target  = RedirectInterface::TARGET_PATH;
        $control = 'control character';
        $loop    = 'redirect to itself';

        return [
            'an empty path'                     => [[$path => ''], $path, 'is required'],
            'a path that is only slashes'         => [[$path => ' / '], $path, 'is required'],
            'a path of 256 characters'            => [[$path => str_repeat('a', 256)], $path, '256 characters'],
            'six wildcards'                       => [[$path => 'a*b*c*d*e*f*g'], $path, '6 "*"'],
            'a bare * on an always-apply rule'    => [[$path => '*'], $path, 'matches every URL'],
            'a bare * once slashes are trimmed'   => [[$path => '/*/'], $path, 'matches every URL'],
            'a line break in the path'            => [[$path => "old\npage"], $path, 'control character'],
            'a NUL in the path'                   => [[$path => "old\0page"], $path, 'control character'],
            'a path that is not UTF-8'            => [[$path => "old\xFFpage"], $path, 'UTF-8'],
            'an unknown target type'              => [['target_type' => 'page'], 'target_type', 'page'],
            'a URL rule without a target'         => [[$target => null], $target, 'is required'],
            'a URL rule with a blank target'      => [[$target => '  '], $target, 'is required'],
            'a category rule without an ID'       => [
                [RedirectInterface::TARGET_TYPE => RedirectInterface::TARGET_TYPE_CATEGORY],
                'target_entity_id',
                'category',
            ],
            'a CMS page rule with ID 0'           => [
                [
                    RedirectInterface::TARGET_TYPE      => RedirectInterface::TARGET_TYPE_CMS_PAGE,
                    RedirectInterface::TARGET_ENTITY_ID => 0,
                ],
                'target_entity_id',
                'cms_page',
            ],
            'a capture with no wildcard'          => [[$target => 'new/$1'], $target, '$1'],
            'a capture beyond the wildcards'      => [[$path => 'a/*/b/*', $target => 'x/$3'], $target, '$3'],
            'capture $0'                          => [[$path => 'a/*', $target => 'x/$0'], $target, '$0'],
            'a javascript: target'                => [[$target => 'javascript:alert(1)'], $target, '"javascript:"'],
            'a data: target'                      => [[$target => 'data:text/html,hi'], $target, '"data:"'],
            'an ftp URL'                          => [[$target => 'ftp://example.com/file'], $target, '"ftp:"'],
            'an http URL without a host'          => [[$target => 'http:///path'], $target, 'no host'],
            'a scheme and nothing else'           => [[$target => 'https:'], $target, 'no host'],
            'a capture in the host'               => [
                [$path => 'go/*', $target => 'https://$1.example.com/'],
                $target,
                'in its host',
            ],
            'a capture as the scheme'             => [
                [$path => 'go/*', $target => '$1:alert(1)'],
                $target,
                'in its scheme',
            ],
            'a capture inside the scheme'         => [
                [$path => 'go/*', $target => 'http$1://evil.example.com/'],
                $target,
                'in its scheme',
            ],
            'CR LF in the target'                 => [[$target => "new\r\nSet-Cookie: x=1"], $target, $control],
            'a target that is not UTF-8'          => [[$target => "new\xC3"], $target, 'UTF-8'],
            'a script target with a leading space' => [[$target => ' javascript:alert(1)'], $target, 'white space'],
            'a path target with a trailing space' => [[$target => 'new-page.html '], $target, 'white space'],
            'a user name in the host'             => [
                [$target => 'https://user@partner.example/'],
                $target,
                'user name, a password or a backslash',
            ],
            'a user name and password'            => [
                [$target => 'https://user:secret@partner.example/'],
                $target,
                'user name, a password or a backslash',
            ],
            'a backslash and an @ in the host'    => [
                [$target => 'https://a.example\\@b.example/'],
                $target,
                'user name, a password or a backslash',
            ],
            'a backslash ending the host'         => [
                [$target => 'https://a.example\\.b.example/'],
                $target,
                'user name, a password or a backslash',
            ],
            'a comment that is not UTF-8'         => [[RedirectInterface::COMMENT => "note\xC3"], 'comment', 'UTF-8'],
            'a comment of 65536 bytes'            => [
                [RedirectInterface::COMMENT => str_repeat('a', 65536)],
                'comment',
                '65536 bytes',
            ],
            'a comment of 65536 bytes in few characters' => [
                [RedirectInterface::COMMENT => str_repeat('é', 32768)],
                'comment',
                '65536 bytes',
            ],
            'a target of 1025 characters'         => [[$target => str_repeat('a', 1025)], $target, '1025 characters'],
            'a target that is the path'           => [[$path => 'old', $target => 'old'], $target, $loop],
            'a target that is the path in slashes' => [[$path => 'old', $target => '/old/'], $target, $loop],
            'a pattern that puts its capture back' => [[$path => 'old/*', $target => 'old/$1'], $target, $loop],
            'a path of 256 multibyte characters'  => [[$path => str_repeat('é', 256)], $path, '256 characters'],
            'a target of 1025 multibyte characters' => [
                [$target => str_repeat('é', 1025)],
                $target,
                '1025 characters',
            ],
            'a no-break space ending the target'  => [[$target => "new-page.html\u{00A0}"], $target, 'white space'],
            'an em space ending the target'       => [[$target => "new-page.html\u{2003}"], $target, 'white space'],
            'a mailto: target with a capture after the colon' => [
                [$path => 'go/*', $target => 'mailto:$1'],
                $target,
                '"mailto:" scheme',
            ],
            'a NEL in the target'                 => [[$target => "new\u{0085}page"], $target, $control],
            'an unknown status code'              => [['redirect_type' => 303], 'redirect_type', '303'],
            'an unknown source'                   => [['source' => 'import'], 'source', 'import'],
            'an automatic rule that applies ahead of Magento' => [
                ['source' => 'auto', 'not_found_only' => 0],
                'not_found_only',
                'automatic rules apply only',
            ],
            'no store views'                      => [['store_ids' => []], 'store_ids', 'use [0]'],
            'a store view that does not exist'    => [['store_ids' => [1, 99]], 'store_ids', '99'],
            'an expiry without a time'            => [['expires_at' => '2030-01-01'], 'expires_at', 'format'],
            'an expiry in ISO 8601 form'          => [
                [RedirectInterface::EXPIRES_AT => '2030-01-01T00:00:00Z'],
                'expires_at',
                'format',
            ],
            'an expiry on a day that is not'      => [
                [RedirectInterface::EXPIRES_AT => '2030-02-30 00:00:00'],
                'expires_at',
                'format',
            ],
            'an expiry in the past'               => [
                [RedirectInterface::EXPIRES_AT => '2026-11-05 12:00:00'],
                'expires_at',
                'not in the future',
            ],
            'an expiry of right now'              => [
                [RedirectInterface::EXPIRES_AT => '2026-11-06 12:00:00'],
                'expires_at',
                'not in the future',
            ],
        ];
    }

    public function testEveryProblemIsReportedAtOnce(): void
    {
        $rule = $this->rule([
            RedirectInterface::REQUEST_PATH  => '',
            RedirectInterface::REDIRECT_TYPE => 999,
            RedirectInterface::STORE_IDS     => [],
        ]);

        try {
            $this->validator()->validate($rule);
            $this->fail('The rule was not refused.');
        } catch (InputException $e) {
            $messages = array_map(
                static fn (LocalizedException $error): string => $error->getMessage(),
                $e->getErrors()
            );
            $this->assertCount(3, $messages);
            $this->assertStringContainsString('"request_path"', $messages[0]);
            $this->assertStringContainsString('"redirect_type"', $messages[1]);
            $this->assertStringContainsString('"store_ids"', $messages[2]);
        }
    }

    /**
     * Switching an expired rule off isn't renewing it (PLAN-I §6.11, Mark 2026-11-13): when the only
     * change from the stored rule is is_active 1 to 0, the past-date check is skipped.
     */
    public function testSwitchingAnExpiredRuleOffIsAllowed(): void
    {
        $expired = [RedirectInterface::EXPIRES_AT => '2026-11-05 12:00:00'];
        $stored  = $this->rule($expired + [RedirectInterface::IS_ACTIVE => 1]);
        $switch  = $this->rule($expired + [RedirectInterface::IS_ACTIVE => 0]);

        $this->assertSame([], $this->validator()->getErrors($switch, $stored));
        $this->validator()->validate($switch, $stored);
    }

    public function testTheSameSaveWithoutTheStoredRuleStillRefusesThePastDate(): void
    {
        $switch = $this->rule([
            RedirectInterface::EXPIRES_AT => '2026-11-05 12:00:00',
            RedirectInterface::IS_ACTIVE  => 0,
        ]);

        $this->assertCount(1, $this->messages($switch));
        $this->assertStringContainsString('not in the future', $this->messages($switch)[0]);
    }

    /**
     * Every other way an expired rule is saved is still refused: it stays active, it was already
     * off, or anything but the switch changes with it.
     *
     * @dataProvider savesOfExpiredRulesThatAreNotSwitchOffs
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $saved
     */
    #[DataProvider('savesOfExpiredRulesThatAreNotSwitchOffs')]
    public function testAnyOtherSaveOfAnExpiredRuleIsStillRefused(array $stored, array $saved): void
    {
        $expired = [RedirectInterface::EXPIRES_AT => '2026-11-05 12:00:00'];

        $messages = array_map(
            static fn (Phrase $error): string => $error->render(),
            $this->validator()->getErrors($this->rule($saved + $expired), $this->rule($stored + $expired))
        );

        $this->assertCount(1, $messages, implode("\n", $messages));
        $this->assertStringContainsString('not in the future', $messages[0]);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>}>
     */
    public static function savesOfExpiredRulesThatAreNotSwitchOffs(): array
    {
        $active   = [RedirectInterface::IS_ACTIVE => 1];
        $inactive = [RedirectInterface::IS_ACTIVE => 0];

        return [
            'left active'                        => [$active, $active],
            'switched on'                        => [$inactive, $active],
            'already off, sent back unchanged'   => [$inactive, $inactive],
            'switched off with a new target'     => [
                $active,
                $inactive + [RedirectInterface::TARGET_PATH => 'another-page.html'],
            ],
            'switched off with a new path'       => [
                $active,
                $inactive + [RedirectInterface::REQUEST_PATH => 'older-page.html'],
            ],
            'switched off with another status'   => [$active, $inactive + [RedirectInterface::REDIRECT_TYPE => 302]],
            'switched off with another stage'    => [$active, $inactive + [RedirectInterface::NOT_FOUND_ONLY => 1]],
            'switched off with another store'    => [$active, $inactive + [RedirectInterface::STORE_IDS => [1, 2]]],
            'switched off with a new comment'    => [$active, $inactive + [RedirectInterface::COMMENT => 'retired']],
            'switched off with another expiry'   => [
                $active,
                $inactive + [RedirectInterface::EXPIRES_AT => '2026-11-04 12:00:00'],
            ],
        ];
    }

    /**
     * Switching off skips only the date: a rule that is otherwise invalid is still refused.
     */
    public function testSwitchingOffDoesNotExcuseAnyOtherProblem(): void
    {
        $expired = [RedirectInterface::EXPIRES_AT => '2026-11-05 12:00:00'];
        $stored  = $this->rule($expired + [RedirectInterface::IS_ACTIVE => 1, RedirectInterface::REDIRECT_TYPE => 999]);
        $switch  = $this->rule($expired + [RedirectInterface::IS_ACTIVE => 0, RedirectInterface::REDIRECT_TYPE => 999]);

        $messages = array_map(
            static fn (Phrase $error): string => $error->render(),
            $this->validator()->getErrors($switch, $stored)
        );

        $this->assertCount(1, $messages);
        $this->assertStringContainsString('"redirect_type"', $messages[0]);
    }

    /**
     * Admins and REST clients read these: the words are behaviour.
     *
     * @dataProvider exactMessages
     * @param array<string, mixed> $fields
     * @param string[] $messages
     */
    #[DataProvider('exactMessages')]
    public function testTheMessagesAreExact(array $fields, array $messages): void
    {
        $this->assertSame($messages, $this->messages($this->rule($fields)));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string[]}>
     */
    public static function exactMessages(): array
    {
        $path   = RedirectInterface::REQUEST_PATH;
        $target = RedirectInterface::TARGET_PATH;
        $kept   = ' captures may be used in the path and query only, so where the rule sends visitors stays fixed.';

        return [
            'no path' => [
                [$path => ''],
                ['"request_path" is required: the path to redirect, relative to the store\'s base URL, such as '
                    . 'old-page.html.'],
            ],
            'a bare * on an always-apply rule' => [
                [$path => '*'],
                ['"request_path" "*" on its own matches every URL, so it is allowed only on a rule that applies '
                    . 'when a page is not found ("not_found_only").'],
            ],
            'a capture in the scheme' => [
                [$path => 'go/*', $target => '$1:alert(1)'],
                ['"target_path" has a capture ($1 to $5) in its scheme;' . $kept],
            ],
            'a capture in the host' => [
                [$path => 'go/*', $target => 'https://$1.example.com/'],
                ['"target_path" has a capture ($1 to $5) in its host;' . $kept],
            ],
            'a user name in the host' => [
                [$target => 'https://user@partner.example/'],
                ['"target_path" "https://user@partner.example/" has a user name, a password or a backslash in its '
                    . 'host part, which is not allowed in a redirect target.'],
            ],
            'a mailto: target' => [
                [$path => 'go/*', $target => 'mailto:$1'],
                ['"target_path" uses the "mailto:" scheme; a target is a path, or an http or https URL.'],
            ],
            'no store views' => [
                [RedirectInterface::STORE_IDS => []],
                ['"store_ids" is required: list the store IDs the rule applies to, or use [0] for all stores.'],
            ],
            'one unknown store view named twice' => [
                [RedirectInterface::STORE_IDS => [1, 99, 99]],
                ['"store_ids" holds 99, which is not a store ID.'],
            ],
            'two unknown store views' => [
                [RedirectInterface::STORE_IDS => [99, 98, 99]],
                ['"store_ids" holds 99, 98, which is not a store ID.'],
            ],
            'an expiry in the past' => [
                [RedirectInterface::EXPIRES_AT => '2026-11-05 12:00:00'],
                ['"expires_at" is not in the future. Set a later time, or leave it empty for a rule that never '
                    . 'expires.'],
            ],
            'a path with two problems' => [
                [$path => "a\nb*c*d*e*f*g*h"],
                [
                    '"request_path" contains a control character, such as a line break or a tab.',
                    '"request_path" has 6 "*" wildcards; the most a rule may have is 5.',
                ],
            ],
            'a target with two problems' => [
                [$target => " new-page\n"],
                [
                    '"target_path" has a space or other white space at its start or end; remove it.',
                    '"target_path" contains a control character, such as a line break or a tab.',
                ],
            ],
            'captures reported once each, lowest first' => [
                [$target => 'x/$3/$2/$3/$0'],
                [
                    '"target_path" uses $0; captures are numbered from $1.',
                    '"target_path" uses $2, but "request_path" has only 0 "*" to capture from.',
                    '"target_path" uses $3, but "request_path" has only 0 "*" to capture from.',
                ],
            ],
        ];
    }

    /**
     * A rule's own change is judged apart from the order it lists its store views in.
     *
     * @dataProvider storeOrders
     * @param int[] $stored
     * @param int[] $saved
     */
    #[DataProvider('storeOrders')]
    public function testSwitchingOffIsRecognisedWhateverOrderTheStoreViewsAreListedIn(array $stored, array $saved): void
    {
        $expired = [RedirectInterface::EXPIRES_AT => '2026-11-05 12:00:00'];

        $errors = $this->validator()->getErrors(
            $this->rule($expired + [RedirectInterface::IS_ACTIVE => 0, RedirectInterface::STORE_IDS => $saved]),
            $this->rule($expired + [RedirectInterface::IS_ACTIVE => 1, RedirectInterface::STORE_IDS => $stored])
        );

        $this->assertSame([], $errors);
    }

    /**
     * @return array<string, array{0: int[], 1: int[]}>
     */
    public static function storeOrders(): array
    {
        return [
            'stored sorted, saved not' => [[1, 2], [2, 1]],
            'saved sorted, stored not' => [[2, 1], [1, 2]],
        ];
    }

    /**
     * @dataProvider allowedPriorities
     * @param int $sortOrder
     */
    #[DataProvider('allowedPriorities')]
    public function testAPriorityIsAWholeNumberFromZeroUp(int $sortOrder): void
    {
        $this->assertSame([], $this->messages($this->rule([RedirectInterface::SORT_ORDER => $sortOrder])));
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function allowedPriorities(): array
    {
        return ['zero' => [0], 'ten' => [10], 'the column\'s largest' => [Validator::MAX_SORT_ORDER]];
    }

    /**
     * @dataProvider refusedPriorities
     * @param int $sortOrder
     */
    #[DataProvider('refusedPriorities')]
    public function testAPriorityBelowZeroOrPastTheColumnIsRefused(int $sortOrder): void
    {
        $this->assertSame(
            [\sprintf(
                '"Priority" %d is not allowed: use a whole number, 0 or more. The lower number wins'
                . ' when two rules are equally specific.',
                $sortOrder
            )],
            $this->messages($this->rule([RedirectInterface::SORT_ORDER => $sortOrder]))
        );
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function refusedPriorities(): array
    {
        return ['negative' => [-1], 'past the column' => [Validator::MAX_SORT_ORDER + 1]];
    }

    /**
     * @dataProvider notWholeNumbers
     * @param mixed $held What a loosely typed caller left in the rule
     * @param string $shown
     */
    #[DataProvider('notWholeNumbers')]
    public function testAPriorityThatIsNotAWholeNumberIsRefusedNotCoercedToOne(mixed $held, string $shown): void
    {
        $rule = $this->rule();
        $rule->setData(RedirectInterface::SORT_ORDER, $held);

        $this->assertSame(
            ['"Priority" ' . $shown . ' is not allowed: use a whole number, 0 or more. The lower'
                . ' number wins when two rules are equally specific.'],
            $this->messages($rule)
        );
    }

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function notWholeNumbers(): array
    {
        return [
            'a decimal string' => ['1.5', '1.5'],
            'text'             => ['abc', 'abc'],
            'a float'          => [2.5, '2.5'],
            'a negative string' => ['-3', '-3'],
            'a trailing newline' => ["3\n", "3\n"],
        ];
    }

    /**
     * @dataProvider wholeNumbersAsHeld
     * @param mixed $held
     */
    #[DataProvider('wholeNumbersAsHeld')]
    public function testAWholeNumberHeldAsTextOrNothingIsAllowed(mixed $held): void
    {
        $rule = $this->rule();
        $rule->setData(RedirectInterface::SORT_ORDER, $held);

        $this->assertSame([], $this->messages($rule));
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function wholeNumbersAsHeld(): array
    {
        return ['a numeric string, as a load leaves it' => ['12'], 'null' => [null], 'an empty string' => ['']];
    }

    public function testA303IsStillRefusedOnEverySavePath(): void
    {
        $this->assertSame(
            ['"redirect_type" 303 is not one of: 301, 302, 307, 308, 410.'],
            $this->messages($this->rule([RedirectInterface::REDIRECT_TYPE => 303]))
        );
    }

    public function testAnUnsetPriorityIsTheDefaultZeroAndAllowed(): void
    {
        $this->assertSame(0, $this->rule()->getSortOrder());
        $this->assertSame([], $this->messages($this->rule()));
    }

    /**
     * @dataProvider categoryZeroAllowed
     * @param int[] $storeIds
     */
    #[DataProvider('categoryZeroAllowed')]
    public function testCategoryZeroIsAllowedWhereItCanApply(array $storeIds): void
    {
        $this->assertSame([], $this->messages($this->categoryZero($storeIds)));
    }

    /**
     * @return array<string, array{0: int[]}>
     */
    public static function categoryZeroAllowed(): array
    {
        return [
            'all store views'                      => [[0]],
            'a store view whose store has root 0'  => [[1]],
            'one store with root 0 among others'   => [[2, 1]],
        ];
    }

    public function testCategoryZeroIsRefusedForStoreViewsWhoseStoresHaveARealRoot(): void
    {
        $this->assertSame(
            ['"target_entity_id" is 0, the installation root category, which applies only in stores whose root'
                . ' category is 0; every store this rule is limited to has a root category of its own. Choose a'
                . ' category, or apply the rule to all stores.'],
            $this->messages($this->categoryZero([2]))
        );
    }

    public function testCategoryZeroOnAGoneRuleIsNeverLookedAt(): void
    {
        $rule = $this->categoryZero([2]);
        $rule->setRedirectType(410);

        $this->assertSame([], $this->messages($rule));
    }

    /**
     * @dataProvider entityTypesWithoutAnId
     * @param string $targetType
     * @param int|null $entityId
     */
    #[DataProvider('entityTypesWithoutAnId')]
    public function testOnlyACategoryMayHaveIdZero(string $targetType, ?int $entityId): void
    {
        $rule = $this->rule([
            RedirectInterface::TARGET_TYPE      => $targetType,
            RedirectInterface::TARGET_PATH      => null,
            RedirectInterface::TARGET_ENTITY_ID => $entityId,
            RedirectInterface::STORE_IDS        => [0],
        ]);

        $this->assertSame(
            ['"target_entity_id" is required when "target_type" is ' . $targetType . '.'],
            $this->messages($rule)
        );
    }

    /**
     * @return array<string, array{0: string, 1: int|null}>
     */
    public static function entityTypesWithoutAnId(): array
    {
        return [
            'a product with ID 0'  => [RedirectInterface::TARGET_TYPE_PRODUCT, 0],
            'a CMS page with ID 0' => [RedirectInterface::TARGET_TYPE_CMS_PAGE, 0],
            'a category with none' => [RedirectInterface::TARGET_TYPE_CATEGORY, null],
        ];
    }

    public function testASingleProblemIsTheExceptionsMessage(): void
    {
        $this->expectException(InputException::class);
        $this->expectExceptionMessage('"redirect_type" 999 is not one of: 301, 302, 307, 308, 410.');

        $this->validator()->validate($this->rule([RedirectInterface::REDIRECT_TYPE => 999]));
    }

    /**
     * A valid rule (an always-apply 301 from old-page.html to new-page.html in store view 1), with
     * fields replaced.
     *
     * @param array<string, mixed> $fields
     * @return Redirect
     */
    private function rule(array $fields = []): Redirect
    {
        $resource = $this->createStub(RedirectResource::class);
        $resource->method('getIdFieldName')->willReturn('redirect_id');

        return new Redirect(
            $this->createStub(Context::class),
            $this->createStub(Registry::class),
            $this->createStub(ExtensionAttributesFactory::class),
            $this->createStub(AttributeValueFactory::class),
            $resource,
            null,
            array_merge([
                RedirectInterface::REQUEST_PATH  => 'old-page.html',
                RedirectInterface::TARGET_TYPE   => RedirectInterface::TARGET_TYPE_URL,
                RedirectInterface::TARGET_PATH   => 'new-page.html',
                RedirectInterface::REDIRECT_TYPE => 301,
                RedirectInterface::STORE_IDS     => [1],
            ], $fields)
        );
    }

    /**
     * A rule aimed at category 0, in the given store views.
     *
     * @param int[] $storeIds
     * @return Redirect
     */
    private function categoryZero(array $storeIds): Redirect
    {
        return $this->rule([
            RedirectInterface::TARGET_TYPE      => RedirectInterface::TARGET_TYPE_CATEGORY,
            RedirectInterface::TARGET_PATH      => null,
            RedirectInterface::TARGET_ENTITY_ID => 0,
            RedirectInterface::STORE_IDS        => $storeIds,
        ]);
    }

    /**
     * The validator's messages for a rule, rendered.
     *
     * @param RedirectInterface $rule
     * @return string[]
     */
    private function messages(RedirectInterface $rule): array
    {
        return array_map(static fn (Phrase $error): string => $error->render(), $this->validator()->getErrors($rule));
    }

    /**
     * A validator whose clock reads NOW and whose installation has store views 0, 1 and 2.
     *
     * @return Validator
     */
    private function validator(): Validator
    {
        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn(self::NOW);

        // As the real one: store 0 (the admin) is listed only when the default store is asked for.
        $store        = $this->createStub(StoreInterface::class);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturnCallback(
            static fn (bool $withDefault = false): array => $withDefault
                ? [0 => $store, 1 => $store, 2 => $store]
                : [1 => $store, 2 => $store]
        );

        // Store view 1 is in a store with no root category of its own (core's 0); store view 2 has a real one.
        $storeRootCategory = $this->createStub(StoreRootCategory::class);
        $storeRootCategory->method('hasNoRootOfItsOwn')->willReturnCallback(
            static fn (int $storeId): bool => $storeId === 1
        );

        return new Validator(new PathNormaliser(), $dateTime, $storeManager, new UrlParts(), $storeRootCategory);
    }
}
