<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Config\Backend;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;
use MageOS\Redirect\Model\Target\UrlParts;

/**
 * Validates `automatic/fallback_url` when the configuration is saved (PLAN-I §6.8).
 *
 * The value is where visitors are sent when an automatic redirect's category is gone, so it is
 * checked like a rule's target: an absolute http or https URL with a plain host, or a path on the
 * store, and nothing that could split a Location header (control characters) or move the visitor
 * to another host unexpectedly (`//host`, a backslash, a scheme other than http/https). The
 * matcher's open-redirect guard checks it again when it is used; this tells the merchant at once.
 *
 */
class FallbackUrl extends Value
{
    /**
     * @param Context $context
     * @param Registry $registry
     * @param ScopeConfigInterface $config
     * @param TypeListInterface $cacheTypeList
     * @param UrlParts $urlParts
     * @param AbstractResource|null $resource
     * @param AbstractDb|null $resourceCollection
     * @param mixed[] $data
     */
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        private readonly UrlParts $urlParts,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    /**
     * Refuse an unusable value before it is saved; store it trimmed.
     *
     * @throws LocalizedException
     * @return $this
     */
    public function beforeSave()
    {
        $value = trim((string) $this->getValue());
        $error = $this->problemWith($value);
        if ($error !== null) {
            throw new LocalizedException(__('Custom URL: %1', $error));
        }
        $this->setValue($value);

        return parent::beforeSave();
    }

    /**
     * Why a value can't be used as the fallback URL, or null when it can (empty means none).
     *
     * @param string $value
     * @return \Magento\Framework\Phrase|null
     */
    public function problemWith(string $value): ?\Magento\Framework\Phrase
    {
        if ($value === '') {
            return null;
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1 || preg_match('/\p{Cc}/u', $value) === 1) {
            return __('it contains a control character, such as a line break or a tab.');
        }
        $scheme = $this->urlParts->scheme($value);
        if ($scheme === null) {
            if (str_starts_with($value, '//') || str_contains($value, '\\')) {
                return __('write a path on this store (such as sale) or a full http or https address.');
            }

            return null;
        }
        if (!\in_array(strtolower($scheme), ['http', 'https'], true)) {
            return __('only http and https addresses are allowed.');
        }
        $authority = $this->urlParts->rawAuthority($value);
        if ($authority === null || !$this->urlParts->isPlainHost($authority)) {
            return __('the address needs a host, with no user name, password or backslash in it.');
        }

        return null;
    }
}
