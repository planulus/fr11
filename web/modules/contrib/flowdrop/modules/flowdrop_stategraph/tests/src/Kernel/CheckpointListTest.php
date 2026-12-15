<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_stategraph\Kernel;

use Drupal\Core\Entity\EntityInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_stategraph\StateCheckpointListBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests paging, order and the thread filter of the checkpoint list.
 *
 * @group flowdrop_stategraph
 */
#[Group('flowdrop_stategraph')]
#[RunTestsInSeparateProcesses]
#[CoversClass(StateCheckpointListBuilder::class)]
final class CheckpointListTest extends KernelTestBase {

  use FlowDropKernelTestTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'options',
    'text',
    'flowdrop_ui_components',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_job',
    'flowdrop_workflow',
    'flowdrop_pipeline',
    'flowdrop_orchestration',
    'flowdrop_runtime',
    'flowdrop_stategraph',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('state_checkpoint');
    $this->installConfig(['system', 'flowdrop_stategraph']);

    // Lists show the rows the viewer may view: view as a user who may view all.
    $this->createUser();
    $this->setCurrentUser($this->createUser(['view any state_checkpoint']));

    // 51 checkpoints saved within the same second: the id tiebreak orders
    // them. Every third one is on thread "other".
    $storage = $this->container->get('entity_type.manager')->getStorage('state_checkpoint');
    for ($i = 1; $i <= 51; $i++) {
      $storage->create([
        'checkpoint_id' => 'cp_' . $i,
        'thread_id' => $i % 3 === 0 ? 'other' : 'main',
        'node_id' => 'node_' . $i,
        'state_data' => '{}',
        'metadata' => '{}',
      ])->save();
    }
  }

  /**
   * Lists the checkpoint ids of a page for a query.
   *
   * @param array<string, string|int> $query
   *   The query parameters.
   *
   * @return array<int, string>
   *   The checkpoint ids, in list order.
   */
  private function listed(array $query): array {
    // A pager takes the next element of the process; a request has one list.
    $pagers = new \ReflectionProperty($this->container->get('pager.manager'), 'maxPagerElementId');
    $pagers->setValue($this->container->get('pager.manager'), -1);
    $stack = $this->container->get('request_stack');
    $stack->push(Request::create('/admin/flowdrop/stategraph/checkpoints', 'GET', $query));
    try {
      $listBuilder = $this->container->get('entity_type.manager')->getListBuilder('state_checkpoint');
      $this->assertInstanceOf(StateCheckpointListBuilder::class, $listBuilder);
      return array_values(array_map(
        static fn (EntityInterface $entity): string => (string) $entity->label(),
        $listBuilder->load(),
      ));
    }
    finally {
      $stack->pop();
    }
  }

  /**
   * Page 0 lists 50 checkpoints newest first, page 1 the 51st.
   */
  public function testPagingAndOrder(): void {
    $first = $this->listed([]);
    $this->assertCount(50, $first);
    $this->assertSame('cp_51', $first[0]);
    $this->assertSame('cp_2', $first[49]);

    $second = $this->listed(['page' => 1]);
    $this->assertSame(['cp_1'], $second);
  }

  /**
   * The thread filter narrows the list to one thread.
   */
  public function testThreadFilter(): void {
    $other = $this->listed(['thread' => 'other']);
    $this->assertCount(17, $other);
    $this->assertSame('cp_51', $other[0]);
    $this->assertSame(['cp_51', 'cp_48'], array_slice($other, 0, 2));
    $this->assertSame([], $this->listed(['thread' => 'missing']));
  }

}
