<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Import;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use Magento\ImportExport\Model\Import as ImportModel;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Model\Redirect\PathNormaliser;
use MageOS\Redirect\Model\Redirect\Validator;

/**
 * Reads one CSV row into a Row, with every problem it has.
 *
 * The rule's own limits are not repeated here: the row is turned into a rule and handed to
 * Redirect\Validator::getErrors(), the one validation that admin, REST and CLI use too. What this
 * class adds is what only a file has: the columns' own notations (store view codes, `product:<sku>`,
 * yes/no) and their defaults.
 *
 * Empty cells take the default of the field: redirect_type 301, not_found_only 0, is_active 1, no
 * expiry, no comment, source `manual`, sort_order the source's (manual 0, automatic 10). For the
 * Delete behaviour only the three cells that identify a rule are read (request_path, store_view_code,
 * source); the rest are ignored.
 */
class RowParser
{
    /**
     * The validator names fields as REST does; a file's columns are named differently.
     */
    private const COLUMN_NAMES = [
        '"target_path"'      => '"' . Columns::TARGET . '"',
        '"target_type"'      => '"' . Columns::TARGET . '"',
        '"target_entity_id"' => '"' . Columns::TARGET . '"',
        '"store_ids"'        => '"' . Columns::STORE_VIEW_CODE . '"',
    ];

    private const BOOLEANS = [
        '1' => true, 'yes' => true, 'true' => true,
        '0' => false, 'no' => false, 'false' => false,
    ];

    private const SOURCES = [RedirectInterface::SOURCE_MANUAL, RedirectInterface::SOURCE_AUTO];

    /**
     * @param StoreViewCodes $storeViewCodes
     * @param TargetReference $targetReference
     * @param RuleBuilder $ruleBuilder
     * @param Validator $validator
     * @param PathNormaliser $pathNormaliser
     * @param FormulaGuard $formulaGuard
     */
    public function __construct(
        private readonly StoreViewCodes $storeViewCodes,
        private readonly TargetReference $targetReference,
        private readonly RuleBuilder $ruleBuilder,
        private readonly Validator $validator,
        private readonly PathNormaliser $pathNormaliser,
        private readonly FormulaGuard $formulaGuard
    ) {
    }

    /**
     * Read a row.
     *
     * @param int $key The row's 0-based position under the header
     * @param mixed[] $cells Column => text; a missing or null cell is empty
     * @param string $behavior One of the ImportModel::BEHAVIOR_* codes
     * @return Row
     */
    public function parse(int $key, array $cells, string $behavior): Row
    {
        $text   = static fn (string $column): string => trim((string) ($cells[$column] ?? ''));
        $errors = [];

        $requestPath = $text(Columns::REQUEST_PATH);
        $normalised  = $this->pathNormaliser->normalise($requestPath);
        $source      = $text(Columns::SOURCE) === '' ? RedirectInterface::SOURCE_MANUAL : $text(Columns::SOURCE);
        $storeIds    = [];
        try {
            $storeIds = $this->storeViewCodes->toIds($text(Columns::STORE_VIEW_CODE));
        } catch (LocalizedException $e) {
            $errors[] = $e->getMessage();
        }

        if ($behavior === ImportModel::BEHAVIOR_DELETE) {
            if ($normalised === '') {
                $errors[] = __('"%1" is required: the path of the rule to delete.', Columns::REQUEST_PATH);
            }
            if (!\in_array($source, self::SOURCES, true)) {
                $errors[] = __('"%1" "%2" is not one of: %3.', Columns::SOURCE, $source, implode(', ', self::SOURCES));
            }

            return new Row($key, $requestPath, $normalised, $storeIds, $source, errors: $this->render($errors));
        }

        $fields = [
            'target_type'      => RedirectInterface::TARGET_TYPE_URL,
            'target_path'      => null,
            'target_entity_id' => null,
        ];
        try {
            $fields = $this->targetReference->resolve($text(Columns::TARGET), $storeIds === [] ? [0] : $storeIds);
        } catch (LocalizedException $e) {
            $errors[] = $e->getMessage();
        }

        $redirectType = $this->redirectType($text(Columns::REDIRECT_TYPE), $errors);
        $notFoundOnly = $this->boolean(Columns::NOT_FOUND_ONLY, $text(Columns::NOT_FOUND_ONLY), false, $errors);
        $isActive     = $this->boolean(Columns::IS_ACTIVE, $text(Columns::IS_ACTIVE), true, $errors);
        $expiresAt    = $text(Columns::EXPIRES_AT) === '' ? null : $text(Columns::EXPIRES_AT);
        $sortOrder    = $this->sortOrder($text(Columns::SORT_ORDER), $source, $errors);
        $comment      = $this->formulaGuard->restore((string) ($cells[Columns::COMMENT] ?? ''));

        $row = new Row(
            $key,
            $requestPath,
            $normalised,
            $storeIds,
            $source,
            $fields['target_type'],
            $fields['target_path'],
            $fields['target_entity_id'],
            $redirectType,
            $notFoundOnly,
            $isActive,
            $expiresAt,
            $comment === '' ? null : $comment,
            $sortOrder
        );

        // The target and store view problems are already reported; the validator would repeat them
        // as "required" for the empty fields they left behind.
        $problemFields = $errors === [] ? [] : $this->reportedFields($errors);
        foreach ($this->validator->getErrors($this->ruleBuilder->build($row)) as $error) {
            $message = $error->render();
            if ($this->isRepeat($message, $problemFields)) {
                continue;
            }
            $errors[] = strtr($message, self::COLUMN_NAMES);
        }

        return new Row(
            $key,
            $requestPath,
            $normalised,
            $storeIds,
            $source,
            $fields['target_type'],
            $fields['target_path'],
            $fields['target_entity_id'],
            $redirectType,
            $notFoundOnly,
            $isActive,
            $expiresAt,
            $row->comment,
            $sortOrder,
            $this->render($errors)
        );
    }

    /**
     * The status code of a cell: the default when empty, the number otherwise.
     *
     * A cell that is not a number is reported; the default stands in so the rest of the row is still
     * checked and reported in the same pass.
     *
     * @param string $cell
     * @param Phrase[]|string[] $errors
     * @return int
     */
    private function redirectType(string $cell, array &$errors): int
    {
        if ($cell === '') {
            return 301;
        }
        if (preg_match('/^\d+$/', $cell) !== 1) {
            $errors[] = __(
                '"%1" "%2" is not a number. Use one of: %3.',
                Columns::REDIRECT_TYPE,
                $cell,
                implode(', ', RedirectInterface::REDIRECT_TYPES)
            );

            return 301;
        }

        return (int) $cell;
    }

    /**
     * The priority of a cell: the row source's default when empty, the number otherwise.
     *
     * The default is the one a rule made another way gets: 0 for a manual rule, 10 for an automatic
     * one, so an empty cell never changes which of two rules wins. A cell that is not a whole number
     * is reported; the default stands in so the rest of the row is still checked in the same pass.
     *
     * @param string $cell
     * @param string $source
     * @param Phrase[]|string[] $errors
     * @return int
     */
    private function sortOrder(string $cell, string $source, array &$errors): int
    {
        $default = $source === RedirectInterface::SOURCE_AUTO
            ? RedirectInterface::DEFAULT_AUTOMATIC_SORT_ORDER
            : RedirectInterface::DEFAULT_SORT_ORDER;
        if ($cell === '') {
            return $default;
        }
        if (preg_match('/^\d+$/', $cell) !== 1) {
            $errors[] = __(
                '"%1" "%2" is not a whole number. Use 0 or more; the lower number wins when two rules are'
                . ' equally specific.',
                Columns::SORT_ORDER,
                $cell
            );

            return $default;
        }

        return (int) $cell;
    }

    /**
     * A yes/no cell: 1, 0, yes, no, true or false in any case; the default when empty.
     *
     * @param string $column
     * @param string $cell
     * @param bool $default
     * @param Phrase[]|string[] $errors
     * @return bool
     */
    private function boolean(string $column, string $cell, bool $default, array &$errors): bool
    {
        if ($cell === '') {
            return $default;
        }
        $value = self::BOOLEANS[strtolower($cell)] ?? null;
        if ($value === null) {
            $errors[] = __('"%1" "%2" must be 1 or 0 (or yes, no, true, false).', $column, $cell);

            return $default;
        }

        return $value;
    }

    /**
     * The quoted column names the problems found so far are about.
     *
     * @param Phrase[]|string[] $errors
     * @return string[]
     */
    private function reportedFields(array $errors): array
    {
        $fields = [];
        foreach ([Columns::TARGET, Columns::STORE_VIEW_CODE] as $column) {
            foreach ($errors as $error) {
                if (str_contains((string) $error, '"' . $column . '"')) {
                    $fields[] = $column;
                    break;
                }
            }
        }

        return $fields;
    }

    /**
     * Whether a validator message repeats a problem already reported for target or store view codes.
     *
     * @param string $message
     * @param string[] $reportedColumns
     * @return bool
     */
    private function isRepeat(string $message, array $reportedColumns): bool
    {
        foreach ($reportedColumns as $column) {
            $names = array_keys(array_filter(
                self::COLUMN_NAMES,
                static fn (string $mapped): bool => $mapped === '"' . $column . '"'
            ));
            foreach ($names as $name) {
                if (str_contains($message, $name)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The problems as phrases.
     *
     * @param Phrase[]|string[] $errors
     * @return Phrase[]
     */
    private function render(array $errors): array
    {
        return array_map(
            static fn (Phrase|string $error): Phrase => $error instanceof Phrase ? $error : __('%1', $error),
            $errors
        );
    }
}
