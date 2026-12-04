<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Controller\Adminhtml;

use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Redirect;
use Magento\Backend\Model\View\Result\RedirectFactory;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Message\ManagerInterface;

/**
 * Builds the admin action context the controllers' constructors read.
 *
 * Backend's RedirectFactory is a real file (module-backend/Model/View/Result/RedirectFactory.php), not a
 * generated class, so tests that use this trait need no magento-generated group and run in Infection. A
 * test carries the group only when it doubles another generated class (see SaveTest and MassActionTest).
 */
trait BuildsActionContext
{
    /**
     * A real context over stubs, with the request, messages and redirect factory a test chose.
     *
     * @param Http $request
     * @param ManagerInterface $messages
     * @param Redirect $redirect What resultRedirectFactory->create() returns
     * @return Context
     */
    private function actionContext(Http $request, ManagerInterface $messages, Redirect $redirect): Context
    {
        $redirects = $this->createStub(RedirectFactory::class);
        $redirects->method('create')->willReturn($redirect);

        return new Context(
            $request,
            $this->createStub(\Magento\Framework\App\ResponseInterface::class),
            $this->createStub(\Magento\Framework\ObjectManagerInterface::class),
            $this->createStub(\Magento\Framework\Event\ManagerInterface::class),
            $this->createStub(\Magento\Framework\UrlInterface::class),
            $this->createStub(\Magento\Framework\App\Response\RedirectInterface::class),
            $this->createStub(\Magento\Framework\App\ActionFlag::class),
            $this->createStub(\Magento\Framework\App\ViewInterface::class),
            $messages,
            $redirects,
            $this->createStub(\Magento\Framework\Controller\ResultFactory::class),
            $this->createStub(\Magento\Backend\Model\Session::class),
            $this->createStub(\Magento\Framework\AuthorizationInterface::class),
            $this->createStub(\Magento\Backend\Model\Auth::class),
            $this->createStub(\Magento\Backend\Helper\Data::class),
            $this->createStub(\Magento\Backend\Model\UrlInterface::class),
            $this->createStub(\Magento\Framework\Data\Form\FormKey\Validator::class),
            $this->createStub(\Magento\Framework\Locale\ResolverInterface::class)
        );
    }

    /**
     * A redirect result that answers setPath() with itself, for a test that doesn't inspect it.
     *
     * @return Redirect&\PHPUnit\Framework\MockObject\Stub
     */
    private function redirectResult(): Redirect
    {
        $redirect = $this->createStub(Redirect::class);
        $redirect->method('setPath')->willReturnSelf();

        return $redirect;
    }

    /**
     * A redirect result that answers setPath() with itself, for a test that sets expectations on it.
     *
     * @return Redirect&\PHPUnit\Framework\MockObject\MockObject
     */
    private function redirectMock(): Redirect
    {
        $redirect = $this->createMock(Redirect::class);
        $redirect->method('setPath')->willReturnSelf();

        return $redirect;
    }
}
