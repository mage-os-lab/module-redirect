<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Controller\Adminhtml\Redirect;

use Magento\Framework\App\Request\Http;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Ui\Component\MassAction\Filter;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Api\RedirectRepositoryInterface;
use MageOS\Redirect\Controller\Adminhtml\Redirect\AbstractMassAction;
use MageOS\Redirect\Controller\Adminhtml\Redirect\MassDelete;
use MageOS\Redirect\Controller\Adminhtml\Redirect\MassStatus;
use MageOS\Redirect\Model\Cache\ChangeBuffer;
use MageOS\Redirect\Model\ResourceModel\Redirect\Collection;
use MageOS\Redirect\Model\ResourceModel\Redirect\CollectionFactory;
use MageOS\Redirect\Test\Unit\Controller\Adminhtml\BuildsActionContext;
use MageOS\Redirect\Ui\Message\ErrorList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Mass actions go rule by rule through the repository (so the Validator runs) inside one
 * ChangeBuffer::collect(), which is what makes a mass action one change event; a rule that fails
 * is named and the rest still run.
 *
 * @group magento-generated
 */
#[Group('magento-generated')]
class MassActionTest extends TestCase
{
    use BuildsActionContext;

    public function testEnablingSavesEachRuleActiveInsideOneBuffer(): void
    {
        $rules      = [
            1 => $this->createMock(RedirectInterface::class),
            2 => $this->createMock(RedirectInterface::class),
        ];
        $repository = $this->createMock(RedirectRepositoryInterface::class);
        $repository->method('getById')->willReturnCallback(static fn (int $id) => $rules[$id]);
        $repository->expects($this->exactly(2))->method('save');
        foreach ($rules as $rule) {
            $rule->expects($this->once())->method('setIsActive')->with(true);
        }
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($this->once())->method('addSuccessMessage')->with('Redirects enabled: 2.');

        $this->massStatus('1', [1, 2], $repository, $messages, $this->buffer(1))->execute();
    }

    public function testDisablingSavesEachRuleInactive(): void
    {
        $rule       = $this->createMock(RedirectInterface::class);
        $repository = $this->createStub(RedirectRepositoryInterface::class);
        $repository->method('getById')->willReturn($rule);
        $rule->expects($this->once())->method('setIsActive')->with(false);

        $this->massStatus('0', [1], $repository, $this->createStub(ManagerInterface::class), $this->buffer(1))
            ->execute();
    }

    /**
     * @dataProvider unknownStatuses
     * @param string|null $status
     */
    #[DataProvider('unknownStatuses')]
    public function testAStatusThatIsNeitherOneNorZeroChangesNothing(?string $status): void
    {
        $repository = $this->createMock(RedirectRepositoryInterface::class);
        $repository->expects($this->never())->method('save');
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($this->once())->method('addErrorMessage');

        $this->massStatus($status, [1], $repository, $messages, $this->buffer(0))->execute();
    }

    /**
     * @return array<string, array{0: string|null}>
     */
    public static function unknownStatuses(): array
    {
        return ['missing' => [null], 'empty' => [''], 'two' => ['2'], 'word' => ['off']];
    }

    public function testARuleTheValidatorRefusesIsNamedWithEachProblemAndTheOthersStillRun(): void
    {
        $refused = new InputException();
        $refused->addError(__('"expires_at" is not in the future.'));
        $refused->addError(__('"store_ids" is required.'));
        $repository = $this->createMock(RedirectRepositoryInterface::class);
        $repository->method('getById')->willReturn($this->rule());
        $calls = 0;
        $repository->expects($this->exactly(2))->method('save')->willReturnCallback(
            function (RedirectInterface $redirect) use (&$calls, $refused): RedirectInterface {
                if (++$calls === 1) {
                    throw $refused;
                }

                return $redirect;
            }
        );
        $errors   = [];
        $messages = $this->createMock(ManagerInterface::class);
        $messages->method('addErrorMessage')->willReturnCallback(
            function (string $message) use (&$errors, $messages): ManagerInterface {
                $errors[] = $message;

                return $messages;
            }
        );
        $messages->expects($this->once())->method('addSuccessMessage')->with('Redirects enabled: 1.');

        $this->massStatus('1', [4, 5], $repository, $messages, $this->buffer(1))->execute();

        $this->assertSame([
            'Redirect 4 was not changed: "Expires" is not in the future.',
            'Redirect 4 was not changed: "Store" is required.',
        ], $errors);
    }

    public function testDeletingGoesThroughTheRepositoryInsideOneBuffer(): void
    {
        $repository = $this->createMock(RedirectRepositoryInterface::class);
        $repository->expects($this->exactly(3))->method('deleteById');
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($this->once())->method('addSuccessMessage')->with('Redirects deleted: 3.');
        $controller = new MassDelete(
            ...$this->arguments(null, [1, 2, 3], $repository, $messages, $this->buffer(1))
        );

        $controller->execute();
    }

    public function testNothingSelectedIsAnErrorAndTouchesNothing(): void
    {
        $filter = $this->createStub(Filter::class);
        $filter->method('getCollection')->willThrowException(new LocalizedException(__('Select something.')));
        $repository = $this->createMock(RedirectRepositoryInterface::class);
        $repository->expects($this->never())->method('deleteById');
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($this->once())->method('addErrorMessage')->with('Select something.');
        $arguments = $this->arguments(null, [], $repository, $messages, $this->buffer(0));
        $arguments[1] = $filter;

        (new MassDelete(...$arguments))->execute();
    }

    /**
     * @param string|null $status
     * @param int[] $ids
     * @param RedirectRepositoryInterface $repository
     * @param ManagerInterface $messages
     * @param ChangeBuffer $buffer
     * @return AbstractMassAction
     */
    private function massStatus(
        ?string $status,
        array $ids,
        RedirectRepositoryInterface $repository,
        ManagerInterface $messages,
        ChangeBuffer $buffer
    ): AbstractMassAction {
        return new MassStatus(...$this->arguments($status, $ids, $repository, $messages, $buffer));
    }

    /**
     * The constructor arguments of a mass action.
     *
     * @param string|null $status
     * @param int[] $ids
     * @param RedirectRepositoryInterface $repository
     * @param ManagerInterface $messages
     * @param ChangeBuffer $buffer
     * @return array<int, mixed>
     */
    private function arguments(
        ?string $status,
        array $ids,
        RedirectRepositoryInterface $repository,
        ManagerInterface $messages,
        ChangeBuffer $buffer
    ): array {
        $request = $this->createStub(Http::class);
        $request->method('getParam')->willReturn($status);
        $collection = $this->createStub(Collection::class);
        $collection->method('getAllIds')->willReturn($ids);
        $filter = $this->createStub(Filter::class);
        $filter->method('getCollection')->willReturn($collection);
        $factory = $this->createStub(CollectionFactory::class);
        $factory->method('create')->willReturn($collection);

        return [
            $this->actionContext($request, $messages, $this->redirectResult()),
            $filter,
            $factory,
            $repository,
            $buffer,
            new ErrorList(),
        ];
    }

    /**
     * A change buffer that runs the work and must be used this many times.
     *
     * @param int $times
     * @return ChangeBuffer
     */
    private function buffer(int $times): ChangeBuffer
    {
        $buffer = $this->createMock(ChangeBuffer::class);
        $buffer->expects($this->exactly($times))->method('collect')
            ->willReturnCallback(static fn (callable $work) => $work());

        return $buffer;
    }

    /**
     * @return RedirectInterface&\PHPUnit\Framework\MockObject\Stub
     */
    private function rule(): RedirectInterface
    {
        return $this->createStub(RedirectInterface::class);
    }
}
