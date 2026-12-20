<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Model\InputValidator;
use App\Repository\CatalogRepository;
use App\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

final class CatalogRepositoryTest extends TestCase
{
    private CatalogRepository $catalog;

    protected function setUp(): void
    {
        $this->catalog = new CatalogRepository(TestApp::root() . '/dataset/catalog_posts.csv');
    }

    public function testSearchFiltersAndPaginates(): void
    {
        self::assertSame(300, $this->catalog->count());
        $page = $this->catalog->search([], 2, 25);
        self::assertSame(300, $page['total']);
        self::assertCount(25, $page['items']);
        self::assertSame(26, $page['items'][0]['post_id']);
        self::assertContains('Instagram', $page['facets']['platform']);

        $insta = $this->catalog->search(['platform' => 'Instagram'], 1, 100);
        self::assertGreaterThan(0, $insta['total']);
        foreach ($insta['items'] as $item) {
            self::assertSame('Instagram', $item['platform']);
        }
    }

    public function testEveryPostIsAValidApiInput(): void
    {
        $validator = new InputValidator(TestApp::card());
        for ($id = 1; $id <= 300; $id++) {
            $post = $this->catalog->find($id);
            self::assertNotNull($post);
            $validator->validate($post['input']);
            self::assertContains($post['outcome']['rav'], [0, 1]);
        }
        self::assertNull($this->catalog->find(9999));
    }
}
