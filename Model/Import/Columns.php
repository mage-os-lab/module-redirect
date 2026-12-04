<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Import;

/**
 * The CSV format of redirect rules, in one place: the entity code and the ten columns.
 *
 * Import and export read the same list, so a file exported from one installation is a file another
 * one imports, and the two can't drift apart (PLAN-I §6.9).
 */
class Columns
{
    /**
     * The entity code of both the import and the export entity (etc/import.xml, etc/export.xml).
     */
    public const ENTITY_CODE = 'mageos_redirect';

    public const REQUEST_PATH    = 'request_path';
    public const TARGET          = 'target';
    public const REDIRECT_TYPE   = 'redirect_type';
    public const STORE_VIEW_CODE = 'store_view_code';
    public const NOT_FOUND_ONLY  = 'not_found_only';
    public const IS_ACTIVE       = 'is_active';
    public const EXPIRES_AT      = 'expires_at';
    public const COMMENT         = 'comment';
    public const SOURCE          = 'source';
    public const SORT_ORDER      = 'sort_order';

    /**
     * Every column, in the order an export writes them.
     *
     * `sort_order` (the Priority) comes last, so a file written before it existed has the same
     * leading columns as one written now; the column may be left out of a file altogether.
     */
    public const ALL = [
        self::REQUEST_PATH,
        self::TARGET,
        self::REDIRECT_TYPE,
        self::STORE_VIEW_CODE,
        self::NOT_FOUND_ONLY,
        self::IS_ACTIVE,
        self::EXPIRES_AT,
        self::COMMENT,
        self::SOURCE,
        self::SORT_ORDER,
    ];

    /**
     * The `store_view_code` that means every store view (store view ID 0).
     */
    public const ALL_STORE_VIEWS = 'all';
}
