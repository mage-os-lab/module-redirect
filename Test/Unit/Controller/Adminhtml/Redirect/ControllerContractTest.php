<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Controller\Adminhtml\Redirect;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use MageOS\Redirect\Controller\Adminhtml\Redirect\Delete;
use MageOS\Redirect\Controller\Adminhtml\Redirect\Edit;
use MageOS\Redirect\Controller\Adminhtml\Redirect\Index;
use MageOS\Redirect\Controller\Adminhtml\Redirect\MassDelete;
use MageOS\Redirect\Controller\Adminhtml\Redirect\MassStatus;
use MageOS\Redirect\Controller\Adminhtml\Redirect\NewAction;
use MageOS\Redirect\Controller\Adminhtml\Redirect\Save;
use MageOS\Redirect\Controller\Adminhtml\Redirect\TestUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Each admin action's grant and HTTP methods (PLAN-I §6.3): view for reading and for Test a URL, save
 * for creating and for the mass status change, delete for deleting; every write is POST only, so a
 * link or a prefetch can't change a rule.
 */
class ControllerContractTest extends TestCase
{
    /**
     * @dataProvider actions
     * @param string $class
     * @param string $resource
     * @param string[] $methods The HTTP methods it accepts, from its Http*ActionInterface
     */
    #[DataProvider('actions')]
    public function testGrantAndMethods(string $class, string $resource, array $methods): void
    {
        $this->assertSame($resource, \constant($class . '::ADMIN_RESOURCE'));

        $accepted = [];
        foreach ((array) class_implements($class) as $interface) {
            if ($interface === HttpGetActionInterface::class) {
                $accepted[] = 'GET';
            } elseif ($interface === HttpPostActionInterface::class) {
                $accepted[] = 'POST';
            }
        }
        sort($accepted);
        $this->assertSame($methods, $accepted, $class);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string[]}>
     */
    public static function actions(): array
    {
        return [
            'index'       => [Index::class, 'MageOS_Redirect::redirect', ['GET']],
            'edit'        => [Edit::class, 'MageOS_Redirect::redirect', ['GET']],
            'new'         => [NewAction::class, 'MageOS_Redirect::redirect_save', ['GET']],
            'save'        => [Save::class, 'MageOS_Redirect::redirect_save', ['POST']],
            'delete'      => [Delete::class, 'MageOS_Redirect::redirect_delete', ['POST']],
            'mass delete' => [MassDelete::class, 'MageOS_Redirect::redirect_delete', ['POST']],
            'mass status' => [MassStatus::class, 'MageOS_Redirect::redirect_save', ['POST']],
            'test a URL'  => [TestUrl::class, 'MageOS_Redirect::redirect', ['GET', 'POST']],
        ];
    }
}
