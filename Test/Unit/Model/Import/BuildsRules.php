<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Import;

use Magento\Framework\Api\AttributeValueFactory;
use Magento\Framework\Api\ExtensionAttributesFactory;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use MageOS\Redirect\Model\Redirect;
use MageOS\Redirect\Model\ResourceModel\Redirect as RedirectResource;

/**
 * A real rule model without a database, for tests that need the model's own getters and setters.
 */
trait BuildsRules
{
    /**
     * @param array<string, mixed> $fields
     * @return Redirect
     */
    private function newRule(array $fields = []): Redirect
    {
        $resource = $this->createStub(RedirectResource::class);
        $resource->method('getIdFieldName')->willReturn('redirect_id');

        return new Redirect(
            $this->createStub(Context::class),
            $this->createStub(Registry::class),
            $this->createStub(ExtensionAttributesFactory::class),
            $this->createStub(AttributeValueFactory::class),
            $resource,
            null,
            $fields
        );
    }
}
