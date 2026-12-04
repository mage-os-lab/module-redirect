<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Import;

use Magento\Framework\Event\ManagerInterface as EventManagerInterface;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Api\RedirectRepositoryInterface;
use MageOS\Redirect\Model\Cache\ChangeBuffer;
use MageOS\Redirect\Model\Import\Plan;
use MageOS\Redirect\Model\Import\Row;
use MageOS\Redirect\Model\Import\RuleBuilder;
use MageOS\Redirect\Model\Import\RuleWriter;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The write order (deletions, updates, creations), that an unchanged rule is not saved, that all of
 * it happens inside one ChangeBuffer::collect() (one change event), and that a failure says how far
 * the import got.
 */
class RuleWriterTest extends TestCase
{
    /**
     * @var string[]
     */
    private array $calls = [];

    /**
     * Whether collect() was running at each call.
     *
     * @var bool[]
     */
    private array $collecting = [];

    protected function setUp(): void
    {
        $this->calls      = [];
        $this->collecting = [];
    }

    public function testDeletionsThenUpdatesThenCreationsAllInsideOneCollect(): void
    {
        $writer = $this->writer(static fn (): bool => true);
        $plan   = new Plan([], [3, 4], [10 => $this->row(0, 'u')], [$this->row(1, 'c1'), $this->row(2, 'c2')]);

        $counts = $writer->write($plan);

        $this->assertSame(
            ['delete 3', 'delete 4', 'get 10', 'save u', 'save c1', 'save c2'],
            $this->calls
        );
        $this->assertSame(['created' => 2, 'updated' => 1, 'deleted' => 2, 'unchanged' => 0], $counts);
        $this->assertNotContains(false, $this->collecting, 'A write ran outside ChangeBuffer::collect().');
    }

    public function testAnUpdateThatChangesNothingIsNotSaved(): void
    {
        $writer = $this->writer(static fn (): bool => false);

        $counts = $writer->write(new Plan([], [], [10 => $this->row(0, 'u')], []));

        $this->assertSame(['get 10'], $this->calls);
        $this->assertSame(['created' => 0, 'updated' => 0, 'deleted' => 0, 'unchanged' => 1], $counts);
    }

    public function testAFailureSaysWhichRowAndHowFarTheImportGot(): void
    {
        $repository = $this->repository();
        $repository->method('save')->willReturnCallback(function (RedirectInterface $rule): RedirectInterface {
            if ($rule->getRequestPath() === 'c2') {
                throw new InputException(__('"request_path" is odd.'));
            }

            return $rule;
        });
        $writer = $this->writer(static fn (): bool => true, $repository);

        try {
            $writer->write(new Plan([], [3], [], [$this->row(0, 'c1'), $this->row(4, 'c2')]));
            $this->fail('The failure was swallowed.');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString(
                'stopped at row 5 after 1 created, 0 updated and 1 deleted',
                $e->getMessage()
            );
            $this->assertStringContainsString('"request_path" is odd.', $e->getMessage());
            $this->assertInstanceOf(InputException::class, $e->getPrevious());
        }
    }

    public function testADatabaseFaultNeverReachesTheAdminsMessageButIsLoggedAndKept(): void
    {
        $fault      = new \RuntimeException('SQLSTATE[23000]: INSERT INTO `mageos_redirect` secret detail');
        $repository = $this->repository();
        $repository->method('save')->willThrowException($fault);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with($this->stringContains('SQLSTATE[23000]'), ['exception' => $fault]);
        $writer = $this->writer(static fn (): bool => true, $repository, $logger);

        try {
            $writer->write(new Plan([], [], [], [$this->row(4, 'c2')]));
            $this->fail('The failure was swallowed.');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('stopped at row 5', $e->getMessage());
            $this->assertStringContainsString('details are in the log', $e->getMessage());
            $this->assertStringNotContainsString('SQLSTATE', $e->getMessage());
            $this->assertStringNotContainsString('INSERT', $e->getMessage());
            $this->assertSame($fault, $e->getPrevious());
        }
    }

    public function testAChangedRuleIsGivenTheRowsValuesBeforeItIsSaved(): void
    {
        $rule    = $this->createStub(RedirectInterface::class);
        $row     = $this->row(0, 'u');
        $builder = $this->createMock(RuleBuilder::class);
        $builder->method('differs')->willReturn(true);
        $builder->expects($this->once())->method('apply')->with($rule, $row);
        $repository = $this->createMock(RedirectRepositoryInterface::class);
        $repository->method('getById')->with(10)->willReturn($rule);
        $repository->expects($this->once())->method('save')->with($rule);

        $counts = $this->writer(static fn (): bool => true, $repository, null, $builder)
            ->write(new Plan([], [], [10 => $row], []));

        $this->assertSame(['created' => 0, 'updated' => 1, 'deleted' => 0, 'unchanged' => 0], $counts);
    }

    public function testAFailureMessageAndLogLineAreWordedExactlyWithTheRowOfTheFailure(): void
    {
        $failure = new InputException();
        $failure->addError(__('First problem.'));
        $failure->addError(__('Second problem.'));
        $repository = $this->repository();
        $repository->method('save')->willThrowException($failure);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            $this->identicalTo('MageOS_Redirect import write failed at row 5: One or more input exceptions have'
                . ' occurred.'),
            ['exception' => $failure]
        );

        try {
            $this->writer(static fn (): bool => true, $repository, $logger)
                ->write(new Plan([], [3], [], [$this->row(4, 'c')]));
            $this->fail('The failure was swallowed.');
        } catch (LocalizedException $e) {
            $this->assertSame(
                'The import stopped at row 5 after 0 created, 0 updated and 1 deleted rules were written:'
                . ' First problem. Second problem. Those changes are saved; fix the cause and import the file'
                . ' again.',
                $e->getMessage()
            );
        }
    }

    public function testAFailedDeletionNamesNoRowAndAMissingRuleKeepsItsOwnWords(): void
    {
        $repository = $this->repository();
        $repository->method('deleteById')->willThrowException(new NoSuchEntityException(__('Rule 3 is gone.')));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            $this->identicalTo('MageOS_Redirect import write failed: Rule 3 is gone.'),
            $this->anything()
        );

        try {
            $this->writer(static fn (): bool => true, $repository, $logger)->write(new Plan([], [3], [], []));
            $this->fail('The failure was swallowed.');
        } catch (LocalizedException $e) {
            $this->assertSame(
                'The import stopped after 0 created, 0 updated and 0 deleted rules were written: Rule 3 is gone.'
                . ' Those changes are saved; fix the cause and import the file again.',
                $e->getMessage()
            );
        }
    }

    public function testAnInputExceptionWithoutDetailsGivesItsOwnMessage(): void
    {
        $repository = $this->repository();
        $repository->method('deleteById')->willThrowException(new InputException(__('Only this.')));

        try {
            $this->writer(static fn (): bool => true, $repository)->write(new Plan([], [3], [], []));
            $this->fail('The failure was swallowed.');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('written: Only this. Those changes', $e->getMessage());
        }
    }

    public function testADatabaseFaultIsReplacedByTheGenericTextExactly(): void
    {
        $repository = $this->repository();
        $repository->method('deleteById')->willThrowException(new \RuntimeException('secret'));

        try {
            $this->writer(static fn (): bool => true, $repository)->write(new Plan([], [3], [], []));
            $this->fail('The failure was swallowed.');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString(
                'written: A database or system error occurred; its details are in the log. Those changes',
                $e->getMessage()
            );
        }
    }

    public function testNothingToDoWritesNothing(): void
    {
        $this->assertSame(
            ['created' => 0, 'updated' => 0, 'deleted' => 0, 'unchanged' => 0],
            $this->writer(static fn (): bool => true)->write(new Plan())
        );
        $this->assertSame([], $this->calls);
    }

    /**
     * @param int $key
     * @param string $path
     * @return Row
     */
    private function row(int $key, string $path): Row
    {
        return new Row($key, $path, $path, [1], 'manual', targetPath: 'new');
    }

    /**
     * @return RedirectRepositoryInterface&Stub
     */
    private function repository(): RedirectRepositoryInterface
    {
        $repository = $this->createStub(RedirectRepositoryInterface::class);
        $repository->method('deleteById')->willReturnCallback(function (int $id): bool {
            $this->record('delete ' . $id);

            return true;
        });
        $repository->method('getById')->willReturnCallback(function (int $id): RedirectInterface {
            $this->record('get ' . $id);
            $rule = $this->createStub(RedirectInterface::class);
            $rule->method('getRequestPath')->willReturn('u');

            return $rule;
        });
        $repository->method('save')->willReturnCallback(function (RedirectInterface $rule): RedirectInterface {
            $this->record('save ' . $rule->getRequestPath());

            return $rule;
        });

        return $repository;
    }

    /**
     * @param callable $differs Whether the stored rule differs from the row
     * @param RedirectRepositoryInterface|null $repository
     * @param LoggerInterface|null $logger
     * @param RuleBuilder|null $builder Default: a stub that builds a rule named after the row
     * @return RuleWriter
     */
    private function writer(
        callable $differs,
        ?RedirectRepositoryInterface $repository = null,
        ?LoggerInterface $logger = null,
        ?RuleBuilder $builder = null
    ): RuleWriter {
        if ($builder === null) {
            $builder = $this->createStub(RuleBuilder::class);
            $builder->method('differs')->willReturnCallback($differs);
            $builder->method('build')->willReturnCallback(function (Row $row): RedirectInterface {
                $rule = $this->createStub(RedirectInterface::class);
                $rule->method('getRequestPath')->willReturn($row->requestPath);

                return $rule;
            });
        }

        $buffer = new ChangeBuffer(
            $this->createStub(EventManagerInterface::class),
            $this->createStub(LoggerInterface::class)
        );
        $this->buffer = $buffer;

        return new RuleWriter(
            $repository ?? $this->repository(),
            $builder,
            $buffer,
            $logger ?? $this->createStub(LoggerInterface::class)
        );
    }

    /**
     * @var ChangeBuffer|null
     */
    private ?ChangeBuffer $buffer = null;

    /**
     * Note a call, and whether it ran inside a collect().
     *
     * @param string $call
     * @return void
     */
    private function record(string $call): void
    {
        $this->calls[] = $call;
        $this->collecting[] = $this->isCollecting();
    }

    /**
     * Whether the writer's buffer is inside a collect() right now (its private flag, read directly:
     * the test is about the writer using the buffer, and the flag is the buffer's only observable).
     *
     * @return bool
     */
    private function isCollecting(): bool
    {
        return $this->buffer !== null
            && (new \ReflectionProperty(ChangeBuffer::class, 'collecting'))->getValue($this->buffer) === true;
    }
}
