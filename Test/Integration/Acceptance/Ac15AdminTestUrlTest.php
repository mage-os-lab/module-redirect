<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Test\Integration\Fixture\AdminTestCase;

/**
 * PLAN-I §7 AC-15: Test a URL returns the rule and the final Location; AC-39: it counts nothing.
 * Behind MageOS_Redirect::redirect (core's ACL tests run on $uri).
 *
 * §6.14: `testUrl`, ADMIN_RESOURCE MageOS_Redirect::redirect, GET and POST with `url` (full URL or
 * path) and `store_id` (default store view if absent); it shows the rule path, an edit link, the
 * status code and the final Location. The answer's format is not fixed, so the text is searched.
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class Ac15AdminTestUrlTest extends AdminTestCase
{
    /**
     * @var string|null
     */
    protected $resource = 'MageOS_Redirect::redirect';

    /**
     * @var string|null
     */
    protected $uri = 'backend/mageos_redirect/redirect/testUrl';

    /**
     * @return void
     */
    public function testItShowsTheRuleAndTheFinalLocationAndCountsNothing(): void
    {
        $store = $this->_objectManager->get(StoreManagerInterface::class)->getDefaultStoreView();
        $base  = (string) $store->getBaseUrl(UrlInterface::URL_TYPE_LINK);
        // A wildcard, so the rule shown (its pattern) differs from the URL asked about.
        $rule = $this->rule(['request_path' => $this->prefix . 'old/*', 'target_path' => $this->prefix . 'new/$1']);

        $this->post($this->uri, ['url' => $base . $this->prefix . 'old/shoes', 'store_id' => (string) $store->getId()]);

        // JSON escapes slashes; an HTML page doesn't. Either way the text is compared unescaped.
        $body = str_replace('\/', '/', (string) $this->getResponse()->getBody());
        $this->assertStringContainsString($this->prefix . 'old/*', $body, 'The rule is shown.');
        $this->assertStringContainsString($base . $this->prefix . 'new/shoes', $body, 'The final Location is shown.');
        $this->assertSame(0, $this->rules()->getById((int) $rule->getRedirectId())->getHits(), 'Nothing counted.');
    }
}
