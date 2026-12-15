<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_job\Kernel;

use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\flowdrop_job\Entity\FlowDropJobType;
use Drupal\flowdrop_job\FlowDropJobTypeListBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the job type admin listing pages past its first page.
 *
 * The list used to slice to the first page in the entity query and then slice
 * again in memory, so page 2 came up empty.
 *
 * @group flowdrop_job
 */
#[Group('flowdrop_job')]
#[CoversClass(FlowDropJobTypeListBuilder::class)]
final class JobTypeListPagingTest extends EntityKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'options',
    'flowdrop',
    'flowdrop_job',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    for ($i = 1; $i <= 51; $i++) {
      FlowDropJobType::create([
        'id' => sprintf('type_%02d', $i),
        'label' => sprintf('Type %02d', $i),
      ])->save();
    }
  }

  /**
   * Tests that page 0 lists 50 rows and page 1 lists the remaining one.
   */
  public function testPagesPastTheFirstListTheirRows(): void {
    $first = $this->renderList(0);
    $this->assertCount(50, $first['table']['#rows']);
    $this->assertSame('pager', $first['pager']['#type']);

    $second = $this->renderList(1);
    $this->assertCount(1, $second['table']['#rows']);
    $this->assertSame('pager', $second['pager']['#type']);
  }

  /**
   * Renders the list builder for a page.
   *
   * @param int $page
   *   The zero-based page number.
   *
   * @return array{table: array{'#rows': array<mixed>}, pager: array{'#type': string}}
   *   The render array.
   */
  private function renderList(int $page): array {
    $stack = $this->container->get('request_stack');
    $stack->push(Request::create('/admin/flowdrop/config/job-types', 'GET', ['page' => $page]));
    try {
      /** @var array{table: array{'#rows': array<mixed>}, pager: array{'#type': string}} $build */
      $build = $this->container->get('entity_type.manager')
        ->getListBuilder('flowdrop_job_type')
        ->render();
    }
    finally {
      $stack->pop();
    }
    return $build;
  }

}
