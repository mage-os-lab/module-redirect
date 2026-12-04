<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Import;

/**
 * Keeps a spreadsheet from running an exported cell as a formula, and undoes that on the way back.
 *
 * Excel and its kin run a cell that starts with `=`, `+`, `-` or `@` (and tab or carriage return,
 * which some versions skip before looking). Core's CSV writer
 * (Magento\Framework\Filesystem\Driver\File::filePutCsv(), reached through the export adapter)
 * already puts a space in front of a value starting with `=`, `+` or `-`; it does not cover `@`, tab
 * or carriage return. This class adds the same single space for exactly those three, so no value is
 * escaped twice and the whole set is covered by the same convention.
 *
 * On import, restore() takes that one space off again, so a comment such as "- moved in 2024"
 * survives export and import unchanged. The other columns are trimmed on import anyway.
 */
class FormulaGuard
{
    /**
     * What core's writer does not cover. Don't add `=`, `+` or `-` here: core would then add a
     * second space.
     */
    private const NOT_COVERED_BY_CORE = ['@', "\t", "\r"];

    /**
     * What makes a spreadsheet treat a cell as a formula, core's three and ours.
     */
    private const TRIGGERS = ['=', '+', '-', '@', "\t", "\r"];

    /**
     * A cell value that is safe to write to a CSV file a spreadsheet may open.
     *
     * @param string $value
     * @return string
     */
    public function neutralise(string $value): string
    {
        if ($value !== '' && \in_array($value[0], self::NOT_COVERED_BY_CORE, true)) {
            return ' ' . $value;
        }

        return $value;
    }

    /**
     * The value an exported cell stood for: one leading space removed when a formula character follows.
     *
     * @param string $value
     * @return string
     */
    public function restore(string $value): string
    {
        if (\strlen($value) > 1 && $value[0] === ' ' && \in_array($value[1], self::TRIGGERS, true)) {
            return substr($value, 1);
        }

        return $value;
    }
}
