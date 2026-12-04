<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Fixture;

use Magento\Cms\Api\Data\PageInterface;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Cms\Model\PageFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\TestFramework\Helper\Bootstrap;

/**
 * CMS pages for the acceptance tests, deleted again in tearDown().
 *
 * Built here rather than with Magento\Cms\Test\Fixture\Page: that fixture exists only in recent
 * releases, and on 2.4.7-p10 the framework would read the class name as a legacy fixture file path
 * and fail (as MageOS_Seo's and MageOS_Aeo's tests note).
 */
trait CreatesCmsPages
{
    /**
     * IDs of the pages this test created.
     *
     * @var int[]|null
     */
    private ?array $cmsPageIds = [];

    /**
     * Save a CMS page for all store views and return it.
     *
     * @param string $identifier Also its URL path
     * @param bool $isActive
     * @return PageInterface
     */
    protected function cmsPage(string $identifier, bool $isActive = true): PageInterface
    {
        $objectManager = Bootstrap::getObjectManager();
        $page          = $objectManager->get(PageFactory::class)->create();
        $page->setData([
            PageInterface::IDENTIFIER => $identifier,
            PageInterface::TITLE      => 'MageOS Redirect page ' . $identifier,
            PageInterface::CONTENT    => '<p>MageOS Redirect page ' . $identifier . '</p>',
            PageInterface::IS_ACTIVE  => $isActive ? 1 : 0,
            'stores'                  => [0],
        ]);
        $saved              = $objectManager->get(PageRepositoryInterface::class)->save($page);
        $this->cmsPageIds[] = (int) $saved->getId();

        return $saved;
    }

    /**
     * Delete the pages this test created.
     *
     * @return void
     */
    protected function deleteCmsPages(): void
    {
        $repository = Bootstrap::getObjectManager()->get(PageRepositoryInterface::class);
        foreach ($this->cmsPageIds ?? [] as $pageId) {
            try {
                $repository->deleteById($pageId);
            } catch (NoSuchEntityException) {
                // Already gone.
            }
        }
        $this->cmsPageIds = [];
    }
}
