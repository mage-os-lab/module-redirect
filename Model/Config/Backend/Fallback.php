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
use MageOS\Redirect\Model\Config\Source\Fallback as FallbackSource;

/**
 * Validates `automatic/fallback` when the configuration is saved.
 *
 * Accepts exactly the values the select offers, taken from the select's own source so the two can't
 * drift. The admin form and `bin/magento config:set` can't store anything else; only a hand edit of
 * a config file or the database skips this, and Config::getFallback() handles that on reading.
 */
class Fallback extends Value
{
    /**
     * @param Context $context
     * @param Registry $registry
     * @param ScopeConfigInterface $config
     * @param TypeListInterface $cacheTypeList
     * @param FallbackSource $source The select's options
     * @param AbstractResource|null $resource
     * @param AbstractDb|null $resourceCollection
     * @param mixed[] $data
     */
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        private readonly FallbackSource $source,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    /**
     * Refuse a value the select doesn't offer before it is saved.
     *
     * @throws LocalizedException
     * @return $this
     */
    public function beforeSave()
    {
        $value = trim((string) $this->getValue());
        if (!\in_array($value, $this->allowed(), true)) {
            // The select's labels, not its stored codes: the admin reads the labels.
            throw new LocalizedException(__(
                'If the Category Is Not Available: choose one of %1.',
                implode(', ', array_column($this->source->toOptionArray(), 'label'))
            ));
        }
        $this->setValue($value);

        return parent::beforeSave();
    }

    /**
     * The values the select offers.
     *
     * @return string[]
     */
    public function allowed(): array
    {
        return array_map(
            static fn (array $option): string => (string) $option['value'],
            $this->source->toOptionArray()
        );
    }
}
