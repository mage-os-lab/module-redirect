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
use MageOS\Redirect\Model\Config\Source\AutomaticRedirectType as TypeSource;

/**
 * Validates `automatic/redirect_type` when the configuration is saved.
 *
 * Accepts exactly what the select offers, taken from the select's own source so the two can't
 * drift, so the admin form and `bin/magento config:set` can't store anything else. Only a hand edit
 * of a config file or the database skips this; Config::getAutomaticRedirectType() handles that on
 * reading.
 */
class AutomaticRedirectType extends Value
{
    /**
     * @param Context $context
     * @param Registry $registry
     * @param ScopeConfigInterface $config
     * @param TypeListInterface $cacheTypeList
     * @param TypeSource $source The select's options
     * @param AbstractResource|null $resource
     * @param AbstractDb|null $resourceCollection
     * @param mixed[] $data
     */
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        private readonly TypeSource $source,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    /**
     * Refuse a status code the select doesn't offer before it is saved; store it trimmed.
     *
     * @throws LocalizedException
     * @return $this
     */
    public function beforeSave()
    {
        $value = trim((string) $this->getValue());
        if (!$this->isAcceptable($value)) {
            // The select's labels ("301 Moved Permanently"), not bare codes: the admin reads the labels.
            throw new LocalizedException(__(
                'Redirect Type: choose one of %1.',
                implode(', ', array_column($this->source->toOptionArray(), 'label'))
            ));
        }
        $this->setValue($value);

        return parent::beforeSave();
    }

    /**
     * Whether a value is one of the status codes the select offers.
     *
     * Compared as text against the offered codes, so `301.0` or `0301` are not accepted.
     *
     * @param string $value
     * @return bool
     */
    public function isAcceptable(string $value): bool
    {
        return \in_array(
            $value,
            array_map('strval', array_column($this->source->toOptionArray(), 'value')),
            true
        );
    }
}
