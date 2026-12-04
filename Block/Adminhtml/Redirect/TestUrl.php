<?php

declare(strict_types=1);

namespace MageOS\Redirect\Block\Adminhtml\Redirect;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Model\Config\Source\StoreView;
use MageOS\Redirect\Ui\TestUrl\Inspector;

/**
 * The Test a URL page: a form, and under it what the storefront would do with the URL entered.
 *
 * Asking changes nothing and counts no hits (Explain), so the form may be sent with GET or POST.
 * Every string the template prints is escaped there; this block hands over plain text.
 *
 * @phpstan-import-type Report from \MageOS\Redirect\Ui\TestUrl\Narrator
 */
class TestUrl extends Template
{
    /**
     * @var mixed[]|null
     * @phpstan-var Report|null
     */
    private ?array $report = null;

    /**
     * Why the submitted URL was refused; null when it was not.
     *
     * @var string|null
     */
    private ?string $error = null;

    /**
     * Whether the matcher has been asked for this render.
     *
     * @var bool
     */
    private bool $inspected = false;

    /**
     * @param Context $context
     * @param Inspector $inspector
     * @param StoreView $storeViews
     * @param StoreManagerInterface $storeManager
     * @param mixed[] $data
     */
    public function __construct(
        Context $context,
        private readonly Inspector $inspector,
        private readonly StoreView $storeViews,
        private readonly StoreManagerInterface $storeManager,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Where the form is sent.
     *
     * @return string
     */
    public function getFormAction(): string
    {
        return $this->getUrl('*/*/testUrl');
    }

    /**
     * The URL last entered, to show again in the field.
     *
     * @return string
     */
    public function getSubmittedUrl(): string
    {
        $url = $this->getRequest()->getParam('url');

        return \is_string($url) ? trim($url) : '';
    }

    /**
     * The store view chosen, or the default store view.
     *
     * @return int
     */
    public function getSelectedStoreId(): int
    {
        $storeId = $this->getRequest()->getParam('store_id');
        if (is_numeric($storeId)) {
            return (int) $storeId;
        }

        return (int) $this->storeManager->getDefaultStoreView()?->getId();
    }

    /**
     * The store views to choose from.
     *
     * @return array<int, array{value: int, label: string}>
     */
    public function getStoreOptions(): array
    {
        return $this->storeViews->toOptionArray();
    }

    /**
     * The explanation of the submitted URL; null when nothing was submitted or it was refused.
     *
     * @return mixed[]|null
     * @phpstan-return Report|null
     */
    public function getReport(): ?array
    {
        $this->inspect();

        return $this->report;
    }

    /**
     * Why the submitted URL was refused, or null.
     *
     * @return string|null
     */
    public function getError(): ?string
    {
        $this->inspect();

        return $this->error;
    }

    /**
     * The form for editing a rule.
     *
     * @param int $redirectId
     * @return string
     */
    public function getEditUrl(int $redirectId): string
    {
        return $this->getUrl('*/*/edit', ['redirect_id' => $redirectId]);
    }

    /**
     * Ask the matcher once per render.
     *
     * The template reads the report and the error, and each answer is the same, so the matcher
     * need not be asked twice.
     *
     * @return void
     */
    private function inspect(): void
    {
        if ($this->inspected) {
            return;
        }
        $this->inspected = true;

        $url = $this->getSubmittedUrl();
        if ($url === '' && $this->getRequest()->getParam('url') === null) {
            // The page was just opened: show the form only.
            return;
        }

        try {
            $this->report = $this->inspector->inspect($url, $this->getSelectedStoreId());
        } catch (LocalizedException $exception) {
            $this->error = $exception->getMessage();
        }
    }
}
