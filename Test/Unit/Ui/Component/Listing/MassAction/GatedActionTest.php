<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Ui\Component\Listing\MassAction;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponent\Processor;
use MageOS\Redirect\Ui\Component\Listing\MassAction\GatedAction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A grid action the admin may not run is switched off with core's `actionDisable`, so the mass-action
 * menu drops it; one that needs no grant, or whose grant is held, is left alone.
 */
class GatedActionTest extends TestCase
{
    /**
     * @dataProvider cases
     * @param string|null $resource The action's aclResource
     * @param bool $allowed What the admin's role says to it
     * @param bool $disabled Whether the action is switched off
     */
    #[DataProvider('cases')]
    public function testTheActionIsDisabledOnlyWhenItsResourceIsRefused(
        ?string $resource,
        bool $allowed,
        bool $disabled
    ): void {
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturn($allowed);
        $data = ['config' => ['type' => 'delete']];
        if ($resource !== null) {
            $data['aclResource'] = $resource;
        }

        $action = new GatedAction($this->context(), $authorization, [], $data);
        $action->prepare();

        $config = $action->getConfiguration();
        $this->assertSame($disabled, (bool) ($config['actionDisable'] ?? false));
        $this->assertSame('delete', $config['type'], 'The rest of the action is untouched.');
    }

    /**
     * @return array<string, array{0: string|null, 1: bool, 2: bool}>
     */
    public static function cases(): array
    {
        return [
            'resource refused'      => ['MageOS_Redirect::redirect_delete', false, true],
            'resource granted'      => ['MageOS_Redirect::redirect_delete', true, false],
            'no resource named'     => [null, false, false],
        ];
    }

    public function testTheResourceAskedAboutIsTheOneTheActionNames(): void
    {
        $authorization = $this->createMock(AuthorizationInterface::class);
        $authorization->expects($this->once())
            ->method('isAllowed')
            ->with('MageOS_Redirect::redirect_save')
            ->willReturn(true);

        $action = new GatedAction(
            $this->context(),
            $authorization,
            [],
            ['aclResource' => 'MageOS_Redirect::redirect_save']
        );
        $action->prepare();
    }

    public function testCoreStillPreparesTheActionAndKeepsItsActions(): void
    {
        $processor = $this->createMock(Processor::class);
        $processor->expects($this->once())->method('register');
        $context = $this->createStub(ContextInterface::class);
        $context->method('getProcessor')->willReturn($processor);

        $action = new GatedAction(
            $context,
            $this->createStub(AuthorizationInterface::class),
            [],
            ['config' => ['type' => 'delete']],
            ['first' => 1]
        );
        $action->prepare();

        $this->assertSame(['first' => 1], $action->getConfiguration()['actions']);
    }

    /**
     * The context core's AbstractComponent::prepare() needs: it registers the component with the
     * context's processor.
     *
     * @return ContextInterface
     */
    private function context(): ContextInterface
    {
        $context = $this->createStub(ContextInterface::class);
        $context->method('getProcessor')->willReturn($this->createStub(Processor::class));

        return $context;
    }
}
