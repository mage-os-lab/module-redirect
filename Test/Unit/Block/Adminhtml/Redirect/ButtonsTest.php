<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Block\Adminhtml\Redirect;

use Magento\Backend\Block\Widget\Context;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Phrase;
use Magento\Framework\Phrase\Renderer\Placeholder;
use Magento\Framework\Phrase\RendererInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\UiComponent\Control\ButtonProviderInterface;
use MageOS\Redirect\Block\Adminhtml\Redirect\AddButton;
use MageOS\Redirect\Block\Adminhtml\Redirect\Edit\DeleteButton;
use MageOS\Redirect\Block\Adminhtml\Redirect\Edit\SaveAndContinueButton;
use MageOS\Redirect\Block\Adminhtml\Redirect\Edit\SaveButton;
use MageOS\Redirect\Block\Adminhtml\Redirect\TestUrlButton;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The form's and grid's buttons: a button the admin could only press to be refused is not shown,
 * and Delete is only for a rule that exists.
 */
class ButtonsTest extends TestCase
{
    /**
     * @dataProvider writeButtons
     * @param class-string<ButtonProviderInterface> $class
     */
    #[DataProvider('writeButtons')]
    public function testSaveAndAddNeedTheSaveGrant(string $class): void
    {
        /** @var ButtonProviderInterface $without */
        $without = new $class($this->context(null, []));
        /** @var ButtonProviderInterface $with */
        $with = new $class($this->context(null, ['MageOS_Redirect::redirect_save']));

        $this->assertSame([], $without->getButtonData());
        $this->assertNotSame([], $with->getButtonData());
    }

    /**
     * @return array<string, array{0: class-string<ButtonProviderInterface>}>
     */
    public static function writeButtons(): array
    {
        return [
            'save'              => [SaveButton::class],
            'save and continue' => [SaveAndContinueButton::class],
            'add'               => [AddButton::class],
        ];
    }

    public function testDeleteNeedsAnExistingRuleAndTheDeleteGrant(): void
    {
        $grant = ['MageOS_Redirect::redirect_delete'];

        $this->assertSame([], (new DeleteButton($this->context(null, $grant)))->getButtonData());
        $this->assertSame([], (new DeleteButton($this->context(8, [])))->getButtonData());
        $data = (new DeleteButton($this->context(8, $grant)))->getButtonData();
        $this->assertStringContainsString('mageos_redirect/redirect/delete?redirect_id=8', $data['on_click']);
        $this->assertStringContainsString('{data: {}}', $data['on_click'], 'A POST, not a link.');
    }

    public function testDeleteConfirmationSurvivesAnApostropheAndAQuoteInTheTranslation(): void
    {
        $translating = new class () implements RendererInterface {
            /**
             * @param mixed[] $source
             * @param mixed[] $arguments
             * @return string
             */
            public function render(array $source, array $arguments): string
            {
                return "Etes-vous sûr de vouloir l'effacer ? <b>\"oui\"</b> & non";
            }
        };
        Phrase::setRenderer($translating);
        try {
            $data = (new DeleteButton($this->context(8, ['MageOS_Redirect::redirect_delete'])))->getButtonData();
        } finally {
            // Core's own default, which Phrase uses when none is set, so no other test notices.
            Phrase::setRenderer(new Placeholder());
        }

        $onClick = $data['on_click'];
        // Nothing that could end the string literal or the HTML attribute is left raw in the text.
        $this->assertStringContainsString('l\\u0027effacer', $onClick);
        $this->assertStringContainsString('\\u0022oui\\u0022', $onClick);
        $this->assertStringContainsString('\\u003Cb\\u003E', $onClick);
        $this->assertStringNotContainsString("'", $onClick);
        // Only the four quotes that delimit the two string arguments.
        $this->assertSame(4, substr_count($onClick, '"'));
        $this->assertStringNotContainsString('<', $onClick);
        // And it still reads back as the translation, so the dialog shows the right words.
        $this->assertSame(1, preg_match('/^deleteConfirm\((".*"), "[^"]*", \{data: \{\}\}\)$/', $onClick, $found));
        $this->assertSame(
            "Etes-vous sûr de vouloir l'effacer ? <b>\"oui\"</b> & non",
            json_decode($found[1], true)
        );
    }

    public function testEveryButtonsDataIsExact(): void
    {
        $grant = ['MageOS_Redirect::redirect_save', 'MageOS_Redirect::redirect_delete'];

        $this->assertSame(
            [
                'label'          => 'Save',
                'class'          => 'save primary',
                'data_attribute' => [
                    'mage-init' => ['button' => ['event' => 'save']],
                    'form-role' => 'save',
                ],
                'sort_order'     => 90,
            ],
            (new SaveButton($this->context(null, $grant)))->getButtonData()
        );
        $this->assertSame(
            [
                'label'          => 'Save & Continue Edit',
                'class'          => 'save',
                'data_attribute' => [
                    'mage-init' => [
                        'buttonAdapter' => [
                            'actions' => [
                                [
                                    'targetName' => 'mageos_redirect_form.mageos_redirect_form',
                                    'actionName' => 'save',
                                    'params'     => [true, ['back' => 'edit']],
                                ],
                            ],
                        ],
                    ],
                ],
                'sort_order'     => 80,
            ],
            (new SaveAndContinueButton($this->context(null, $grant)))->getButtonData()
        );
        $this->assertSame(
            [
                'label'      => 'Add Redirect',
                'on_click'   => "location.href = 'mageos_redirect/redirect/new';",
                'class'      => 'primary',
                'sort_order' => 30,
            ],
            (new AddButton($this->context(null, $grant)))->getButtonData()
        );
        $this->assertSame(
            [
                'label'      => 'Test a URL',
                'on_click'   => "location.href = 'mageos_redirect/redirect/testUrl';",
                'class'      => 'secondary',
                'sort_order' => 20,
            ],
            (new TestUrlButton($this->context(null, [])))->getButtonData()
        );
        $this->assertSame(
            [
                'label'      => 'Delete',
                'class'      => 'delete',
                'on_click'   => 'deleteConfirm("Are you sure you want to delete this redirect?",'
                    . ' "mageos_redirect/redirect/delete?redirect_id=8", {data: {}})',
                'sort_order' => 20,
            ],
            (new DeleteButton($this->context(8, $grant)))->getButtonData()
        );
    }

    public function testTheButtonsHelperIsPublicAndReadsTheRequestedRuleAndBuildsUrls(): void
    {
        $button = new SaveButton($this->context(8, []));
        $this->assertSame(8, $button->getRedirectId());
        $this->assertNull((new SaveButton($this->context(null, [])))->getRedirectId());
        $this->assertNull((new SaveButton($this->context(0, [])))->getRedirectId());
        $this->assertSame('mageos_redirect/redirect/save?back=edit', $button->getUrl('*/*/save', ['back' => 'edit']));
        $this->assertSame('mageos_redirect/redirect/index', $button->getUrl('*/*/index'));
    }

    public function testTestUrlIsAlwaysOffered(): void
    {
        $data = (new TestUrlButton($this->context(null, [])))->getButtonData();

        $this->assertStringContainsString('mageos_redirect/redirect/testUrl', $data['on_click']);
    }

    /**
     * @param int|null $redirectId
     * @param string[] $granted
     * @return Context
     */
    private function context(?int $redirectId, array $granted): Context
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturn($redirectId === null ? null : (string) $redirectId);
        $urls = $this->createStub(UrlInterface::class);
        $urls->method('getUrl')->willReturnCallback(
            static fn (string $route = '', array $params = []): string
                => 'mageos_redirect/redirect/' . basename($route)
                . ($params === [] ? '' : '?' . http_build_query($params))
        );
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(
            static fn (string $resource): bool => \in_array($resource, $granted, true)
        );
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getUrlBuilder')->willReturn($urls);
        $context->method('getAuthorization')->willReturn($authorization);

        return $context;
    }
}
