<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Controller\Adminhtml\Redirect;

use Magento\Framework\App\Request\Http;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Message\ManagerInterface;
use MageOS\Redirect\Api\RedirectRepositoryInterface;
use MageOS\Redirect\Controller\Adminhtml\Redirect\Delete;
use MageOS\Redirect\Test\Unit\Controller\Adminhtml\BuildsActionContext;
use PHPUnit\Framework\TestCase;

/**
 * Delete removes the rule named by `redirect_id`, and says so; a missing ID or a rule already gone
 * is an error message, not a deletion of something else.
 */
class DeleteTest extends TestCase
{
    use BuildsActionContext;

    public function testTheRuleIsDeleted(): void
    {
        $repository = $this->createMock(RedirectRepositoryInterface::class);
        $repository->expects($this->once())->method('deleteById')->with(5);
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($this->once())->method('addSuccessMessage');

        $this->controller('5', $repository, $messages)->execute();
    }

    public function testNoIdDeletesNothing(): void
    {
        $repository = $this->createMock(RedirectRepositoryInterface::class);
        $repository->expects($this->never())->method('deleteById');
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($this->once())->method('addErrorMessage');

        $this->controller(null, $repository, $messages)->execute();
    }

    public function testARuleAlreadyGoneIsAnError(): void
    {
        $repository = $this->createStub(RedirectRepositoryInterface::class);
        $repository->method('deleteById')->willThrowException(new NoSuchEntityException());
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($this->once())->method('addErrorMessage');
        $messages->expects($this->never())->method('addSuccessMessage');

        $this->controller('5', $repository, $messages)->execute();
    }

    public function testTheMessagesAreWordedExactlyAsPlainStrings(): void
    {
        $success = $this->createMock(ManagerInterface::class);
        $success->expects($this->once())->method('addSuccessMessage')
            ->with($this->identicalTo('The redirect has been deleted.'));
        $this->controller('5', $this->createStub(RedirectRepositoryInterface::class), $success)->execute();

        $none = $this->createMock(ManagerInterface::class);
        $none->expects($this->once())->method('addErrorMessage')
            ->with($this->identicalTo('No redirect was chosen to delete.'));
        $this->controller(null, $this->createStub(RedirectRepositoryInterface::class), $none)->execute();

        $gone = $this->createStub(RedirectRepositoryInterface::class);
        $gone->method('deleteById')->willThrowException(new NoSuchEntityException());
        $missing = $this->createMock(ManagerInterface::class);
        $missing->expects($this->once())->method('addErrorMessage')
            ->with($this->identicalTo('This redirect no longer exists.'));
        $this->controller('5', $gone, $missing)->execute();
    }

    public function testAFailureIsReportedAsAnExceptionMessageAndNotAsADeletion(): void
    {
        $fault      = new \RuntimeException('SQL detail');
        $repository = $this->createStub(RedirectRepositoryInterface::class);
        $repository->method('deleteById')->willThrowException($fault);
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($this->once())->method('addExceptionMessage')
            ->with($fault, $this->identicalTo('Something went wrong while deleting the redirect.'));
        $messages->expects($this->never())->method('addSuccessMessage');

        $this->controller('5', $repository, $messages)->execute();
    }

    /**
     * @param string|null $id
     * @param RedirectRepositoryInterface $repository
     * @param ManagerInterface $messages
     * @return Delete
     */
    private function controller(
        ?string $id,
        RedirectRepositoryInterface $repository,
        ManagerInterface $messages
    ): Delete {
        $request = $this->createStub(Http::class);
        $request->method('getParam')->willReturn($id);

        return new Delete($this->actionContext($request, $messages, $this->redirectResult()), $repository);
    }
}
