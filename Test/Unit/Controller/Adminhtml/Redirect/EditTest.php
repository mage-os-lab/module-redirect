<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Controller\Adminhtml\Redirect;

use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\View\Page\Config;
use Magento\Framework\View\Page\Title;
use Magento\Framework\View\Result\PageFactory;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Api\RedirectRepositoryInterface;
use MageOS\Redirect\Controller\Adminhtml\Redirect\Edit;
use MageOS\Redirect\Test\Unit\Controller\Adminhtml\BuildsActionContext;
use PHPUnit\Framework\TestCase;

/**
 * The form opens for a rule that exists and for a new one; a rule that is gone goes back to the grid
 * with an error rather than showing an empty form that would save as a new rule.
 */
class EditTest extends TestCase
{
    use BuildsActionContext;

    public function testAnExistingRuleOpensTheEditForm(): void
    {
        $title = $this->createMock(Title::class);
        $title->expects($this->once())->method('prepend')->with('Edit Redirect');
        $repository = $this->createMock(RedirectRepositoryInterface::class);
        $repository->expects($this->once())->method('getById')->with(3)->willReturn(
            $this->createStub(RedirectInterface::class)
        );

        $page = $this->page($title);
        $this->assertSame($page, $this->controller('3', $repository, $page)->execute());
    }

    public function testNoIdOpensTheNewForm(): void
    {
        $title = $this->createMock(Title::class);
        $title->expects($this->once())->method('prepend')->with('New Redirect');
        $repository = $this->createMock(RedirectRepositoryInterface::class);
        $repository->expects($this->never())->method('getById');

        $page = $this->page($title);
        $this->assertSame($page, $this->controller(null, $repository, $page)->execute());
    }

    public function testAMissingRuleGoesBackToTheGrid(): void
    {
        $repository = $this->createStub(RedirectRepositoryInterface::class);
        $repository->method('getById')->willThrowException(new NoSuchEntityException());
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($this->once())->method('addErrorMessage');
        $redirect = $this->redirectMock();
        $redirect->expects($this->once())->method('setPath')->with('*/*/');

        $result = $this->controller('3', $repository, $this->page(), $messages, $redirect)->execute();

        $this->assertSame($redirect, $result);
    }

    public function testTheTitlesAndTheMissingRuleMessageAreExactStrings(): void
    {
        $titles = [];
        $title  = $this->createStub(Title::class);
        $title->method('prepend')->willReturnCallback(
            static function ($text) use (&$titles, $title) {
                $titles[] = $text;

                return $title;
            }
        );
        $repository = $this->createStub(RedirectRepositoryInterface::class);
        $page       = $this->page($title);
        $this->controller('3', $repository, $page)->execute();
        $this->controller(null, $repository, $page)->execute();
        $this->assertSame(['Edit Redirect', 'New Redirect'], $titles);

        $missing = $this->createStub(RedirectRepositoryInterface::class);
        $missing->method('getById')->willThrowException(new NoSuchEntityException());
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($this->once())->method('addErrorMessage')
            ->with($this->identicalTo('This redirect no longer exists.'));
        $this->controller('3', $missing, $page, $messages)->execute();
    }

    public function testTheRedirectMenuIsTheActiveOne(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('getTitle')->willReturn($this->createStub(Title::class));
        $page = $this->createMock(Page::class);
        $page->method('getConfig')->willReturn($config);
        $page->expects($this->once())->method('setActiveMenu')->with(Edit::ADMIN_RESOURCE);

        $this->controller(null, $this->createStub(RedirectRepositoryInterface::class), $page)->execute();
    }

    /**
     * @param Title|null $title
     * @return Page
     */
    private function page(?Title $title = null): Page
    {
        $config = $this->createStub(Config::class);
        $config->method('getTitle')->willReturn($title ?? $this->createStub(Title::class));
        $page = $this->createStub(Page::class);
        $page->method('getConfig')->willReturn($config);

        return $page;
    }

    /**
     * @param string|null $id
     * @param RedirectRepositoryInterface $repository
     * @param Page $page
     * @param ManagerInterface|null $messages
     * @param \Magento\Backend\Model\View\Result\Redirect|null $redirect
     * @return Edit
     */
    private function controller(
        ?string $id,
        RedirectRepositoryInterface $repository,
        Page $page,
        ?ManagerInterface $messages = null,
        ?\Magento\Backend\Model\View\Result\Redirect $redirect = null
    ): Edit {
        $request = $this->createStub(Http::class);
        $request->method('getParam')->willReturn($id);
        $pages = $this->createStub(PageFactory::class);
        $pages->method('create')->willReturn($page);

        return new Edit(
            $this->actionContext(
                $request,
                $messages ?? $this->createStub(ManagerInterface::class),
                $redirect ?? $this->redirectResult()
            ),
            $pages,
            $repository
        );
    }
}
