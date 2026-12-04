<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration;

use Magento\Framework\Acl\AclResource\ProviderInterface;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The redirect manager's permissions sit where its menu item is, Marketing → SEO, beside MageOS_Faq's
 * FAQ Manager (PLAN-I D5); its configuration permission with every other section's.
 *
 * @magentoAppArea adminhtml
 */
class AclTreeTest extends TestCase
{
    /**
     * @dataProvider resources
     * @param string $resourceId
     * @param string[] $expected
     * @return void
     */
    #[DataProvider('resources')]
    public function testResourceSitsWhereItsMenuIs(string $resourceId, array $expected): void
    {
        $this->assertSame($expected, $this->ancestry($resourceId));
    }

    /**
     * @return array<string, array{0: string, 1: string[]}>
     */
    public static function resources(): array
    {
        $manager = [
            'Magento_Backend::admin', 'Magento_Backend::marketing', 'MageOS_Seo::seo', 'MageOS_Redirect::redirect',
        ];

        return [
            'view'   => ['MageOS_Redirect::redirect', $manager],
            'save'   => ['MageOS_Redirect::redirect_save', [...$manager, 'MageOS_Redirect::redirect_save']],
            'delete' => ['MageOS_Redirect::redirect_delete', [...$manager, 'MageOS_Redirect::redirect_delete']],
            'config' => ['MageOS_Redirect::config', [
                'Magento_Backend::admin', 'Magento_Backend::stores', 'Magento_Backend::stores_settings',
                'Magento_Config::config', 'MageOS_Redirect::config',
            ]],
        ];
    }

    /**
     * The resource IDs from the root down to the one given, as the merged ACL tree has them.
     *
     * @param string $resourceId
     * @return string[]
     */
    private function ancestry(string $resourceId): array
    {
        $tree = Bootstrap::getObjectManager()->get(ProviderInterface::class)->getAclResources();

        return $this->find($tree, $resourceId, []) ?? [];
    }

    /**
     * Depth-first search for a resource, carrying the path to it.
     *
     * @param array<int, array<string, mixed>> $nodes
     * @param string $resourceId
     * @param string[] $path
     * @return string[]|null
     */
    private function find(array $nodes, string $resourceId, array $path): ?array
    {
        foreach ($nodes as $node) {
            $here   = $path;
            $here[] = (string) $node['id'];
            if ($node['id'] === $resourceId) {
                return $here;
            }
            $found = $this->find($node['children'] ?? [], $resourceId, $here);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }
}
