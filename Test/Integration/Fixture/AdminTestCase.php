<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Fixture;

use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\TestFramework\TestCase\AbstractBackendController;

/**
 * Base for the admin acceptance tests (PLAN-I §7 AC-15): logged in as the integration framework's
 * admin, rules through the repository.
 *
 * A concrete class sets $uri, $resource and, where the action writes, $httpMethod = POST; core's
 * testAclHasAccess() and testAclNoAccess() then run for it, denying exactly that resource to the
 * admin's role and expecting 403 — "every controller enforces its ACL".
 *
 * Every concrete test class declares `@magentoAppArea adminhtml` and its database isolation in its
 * own docblock.
 */
abstract class AdminTestCase extends AbstractBackendController
{
    use ManagesRules;

    /**
     * This test's path prefix.
     *
     * @var string|null
     */
    protected ?string $prefix = null;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->prefix = 'ac15-' . uniqid() . '/';
        $this->cleanRuleCache();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->deleteRules();
        $this->deleteRulesUnder((string) $this->prefix);
        $this->cleanRuleCache();
        $this->prefix = null;
        parent::tearDown();
    }

    /**
     * POST to a URI with these parameters (the form key is added by dispatch()).
     *
     * @param string $uri
     * @param array<string, mixed> $post
     * @return void
     */
    protected function post(string $uri, array $post): void
    {
        $this->getRequest()->setMethod(HttpRequest::METHOD_POST);
        $this->getRequest()->setPostValue($post);
        $this->dispatch($uri);
    }

    /**
     * Post a grid selection as core's mass-action filter reads it.
     *
     * @param string $uri
     * @param int[] $redirectIds
     * @param array<string, mixed> $extra
     * @return void
     */
    protected function postSelection(string $uri, array $redirectIds, array $extra = []): void
    {
        $this->post($uri, [
            'selected'  => array_map('strval', $redirectIds),
            'namespace' => 'mageos_redirect_listing',
        ] + $extra);
    }

    /**
     * Whether a rule is still stored.
     *
     * @param int $redirectId
     * @return bool
     */
    protected function ruleExists(int $redirectId): bool
    {
        try {
            $this->rules()->getById($redirectId);

            return true;
        } catch (NoSuchEntityException) {
            return false;
        }
    }
}
