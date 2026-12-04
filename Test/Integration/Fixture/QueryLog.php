<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Fixture;

use Magento\Framework\App\ResourceConnection;
use Magento\TestFramework\Helper\Bootstrap;

/**
 * The statements the default connection ran while a piece of work ran, read from its profiler.
 *
 * As MageOS_Seo's ChildProductsPrefetchTest counts queries: the connection's own profiler, switched
 * on for the work only. Transaction statements (BEGIN, COMMIT) are not counted: they read and write
 * nothing. Every statement's SQL is kept so that a failing count says what ran.
 */
class QueryLog
{
    /**
     * Zend_Db_Profiler's query types.
     */
    private const SELECT      = 32;
    private const INSERT      = 4;
    private const UPDATE      = 8;
    private const DELETE      = 16;
    private const TRANSACTION = 64;

    /**
     * The statements, in order: [type, sql].
     *
     * @var array<int, array{0: int, 1: string}>|null
     */
    private ?array $statements = [];

    /**
     * Run the work with the profiler on and keep what it ran.
     *
     * @param callable $work
     * @return self
     */
    public static function of(callable $work): self
    {
        $log      = new self();
        $profiler = Bootstrap::getObjectManager()->get(ResourceConnection::class)->getConnection()->getProfiler();
        $wasOn    = (bool) $profiler->getEnabled();

        $profiler->clear();
        $profiler->setEnabled(true);
        try {
            $work();
        } finally {
            foreach ((array) ($profiler->getQueryProfiles(null, true) ?: []) as $profile) {
                if ((int) $profile->getQueryType() !== self::TRANSACTION) {
                    $log->statements[] = [(int) $profile->getQueryType(), (string) $profile->getQuery()];
                }
            }
            $profiler->clear();
            $profiler->setEnabled($wasOn);
        }

        return $log;
    }

    /**
     * Every statement, transactions aside.
     *
     * @return string[]
     */
    public function all(): array
    {
        return array_column($this->statements ?? [], 1);
    }

    /**
     * The SELECTs.
     *
     * @return string[]
     */
    public function reads(): array
    {
        return $this->ofTypes([self::SELECT]);
    }

    /**
     * The INSERTs, UPDATEs and DELETEs (INSERT … ON DUPLICATE KEY UPDATE is an INSERT).
     *
     * @return string[]
     */
    public function writes(): array
    {
        return $this->ofTypes([self::INSERT, self::UPDATE, self::DELETE]);
    }

    /**
     * Only the statements that name one of the module's tables (mageos_redirect, _store, _hit).
     *
     * @return self
     */
    public function onRedirectTables(): self
    {
        return $this->naming(
            Bootstrap::getObjectManager()->get(ResourceConnection::class)->getTableName('mageos_redirect')
        );
    }

    /**
     * Only the statements whose SQL contains the text (a table name, say).
     *
     * @param string $text
     * @return self
     */
    public function naming(string $text): self
    {
        $filtered             = new self();
        $filtered->statements = array_values(array_filter(
            $this->statements ?? [],
            static fn (array $statement): bool => str_contains($statement[1], $text)
        ));

        return $filtered;
    }

    /**
     * The statements, one per line, for failure messages.
     *
     * @return string
     */
    public function describe(): string
    {
        return $this->all() === [] ? '(none)' : "\n" . implode("\n", $this->all());
    }

    /**
     * The statements of the given profiler types.
     *
     * @param int[] $types
     * @return string[]
     */
    private function ofTypes(array $types): array
    {
        $matching = array_filter(
            $this->statements ?? [],
            static fn (array $statement): bool => \in_array($statement[0], $types, true)
        );

        return array_values(array_column($matching, 1));
    }
}
