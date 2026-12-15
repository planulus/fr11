<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_chat\Unit\Turn\Tool;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_chat\Turn\ServerToolRegistry;
use Drupal\flowdrop_chat\Turn\Tool\AbstractRunTool;
use Drupal\flowdrop_chat\Turn\Tool\GetNodeRunTool;
use Drupal\flowdrop_chat\Turn\Tool\GetRunTool;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_session\Run\SessionRunReaderInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\Argument;
use Prophecy\Prophecy\ObjectProphecy;

/**
 * Pins the Assistant's run tools: the switch, the access and the bounds.
 *
 * The run read model itself is covered by SessionRunsApiTest; these tests pin
 * what the tools add around it: they are off when the site says so, they
 * serve only a run of this workflow that the current user may view (and refuse
 * every other case with the same message), and a bad argument is a message
 * for the model, not an exception.
 *
 * @group flowdrop_chat
 */
#[Group('flowdrop_chat')]
#[CoversClass(AbstractRunTool::class)]
#[CoversClass(GetRunTool::class)]
#[CoversClass(GetNodeRunTool::class)]
#[CoversClass(ServerToolRegistry::class)]
class RunToolsTest extends UnitTestCase {

  /**
   * The read model double.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_session\Run\SessionRunReaderInterface>
   */
  private ObjectProphecy $reader;

  /**
   * The pipeline storage double.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Entity\EntityStorageInterface>
   */
  private ObjectProphecy $storage;

  /**
   * The workflow the chat is about.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_workflow\WorkflowDefinitionInterface>
   */
  private ObjectProphecy $workflow;

  /**
   * The user at the keyboard.
   */
  private AccountInterface $account;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->reader = $this->prophesize(SessionRunReaderInterface::class);
    $this->storage = $this->prophesize(EntityStorageInterface::class);
    $this->workflow = $this->prophesize(WorkflowDefinitionInterface::class);
    $this->workflow->id()->willReturn('wf1');
    $this->account = $this->prophesize(AccountInterface::class)->reveal();
  }

  /**
   * Builds a tool with the site setting given (NULL: key not stored).
   */
  private function tool(string $class, ?bool $runTools = TRUE): AbstractRunTool {
    $settings = $runTools === NULL ? [] : ['run_tools' => $runTools];
    $entityTypeManager = $this->prophesize(EntityTypeManagerInterface::class);
    $entityTypeManager->getStorage('flowdrop_pipeline')->willReturn($this->storage->reveal());
    $tool = new $class(
      $this->getConfigFactoryStub(['flowdrop_chat.settings' => $settings]),
      $entityTypeManager->reveal(),
      $this->reader->reveal(),
    );
    $this->assertInstanceOf(AbstractRunTool::class, $tool);
    return $tool;
  }

  /**
   * A pipeline of a workflow, viewable or not by the test account.
   *
   * @return \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface>
   *   The pipeline prophecy.
   */
  private function pipeline(string $workflowId, bool $canView): ObjectProphecy {
    $pipeline = $this->prophesize(FlowDropPipelineRuntimeInterface::class);
    $pipeline->willImplement(EntityInterface::class);
    $pipeline->getWorkflowId()->willReturn($workflowId);
    $pipeline->access('view', $this->account)->willReturn($canView);
    return $pipeline;
  }

  /**
   * Both tools are read-only, `site_` named once registered, and documented.
   */
  public function testToolShape(): void {
    $expected = [
      GetRunTool::class => ['get_run', ['run_id']],
      GetNodeRunTool::class => ['get_node_run', ['run_id', 'node_id']],
    ];
    foreach ($expected as $class => [$name, $required]) {
      $tool = $this->tool($class);
      $this->assertSame($name, $tool->getName());
      $this->assertTrue($tool->isReadOnly());
      $schema = $tool->getInputSchema();
      $this->assertSame('object', $schema['type']);
      $this->assertSame($required, $schema['required']);
      $this->assertFalse($schema['additionalProperties']);
      $this->assertStringContainsString('untrusted', $tool->getDescription());
    }
    $registry = new ServerToolRegistry([
      $this->tool(GetRunTool::class),
      $this->tool(GetNodeRunTool::class),
    ]);
    $this->assertSame(['site_get_run', 'site_get_node_run'], array_column($registry->getCatalogue(), 'name'));
  }

  /**
   * Switched off, a tool is neither offered nor served; unset means on.
   */
  public function testTheSiteSettingSwitchesTheToolsOff(): void {
    $off = new ServerToolRegistry([
      $this->tool(GetRunTool::class, FALSE),
      $this->tool(GetNodeRunTool::class, FALSE),
    ]);
    $this->assertSame([], $off->getCatalogue());
    $this->assertNull($off->get('site_get_run'));
    $this->assertNull($off->get('site_get_node_run'));

    $on = new ServerToolRegistry([$this->tool(GetRunTool::class, TRUE)]);
    $this->assertNotNull($on->get('site_get_run'));

    $unset = new ServerToolRegistry([$this->tool(GetRunTool::class, NULL)]);
    $this->assertNotNull($unset->get('site_get_run'), 'A site that skipped the update still gets the shipped default (on).');
  }

  /**
   * A viewable run of this workflow is read through the read model.
   */
  public function testGetRunServesViewableRunOfThisWorkflow(): void {
    $pipeline = $this->pipeline('wf1', TRUE);
    $pipeline->id()->willReturn(7);
    $this->storage->load('7')->willReturn($pipeline->reveal());
    $workflow = $this->workflow->reveal();
    $this->reader->detail($pipeline->reveal(), $workflow)->willReturn(['id' => '7'])->shouldBeCalled();

    $this->assertSame(['id' => '7'], $this->tool(GetRunTool::class)->execute(['run_id' => '7'], $workflow, $this->account));
    // An integer id works the same.
    $this->assertSame(['id' => '7'], $this->tool(GetRunTool::class)->execute(['run_id' => 7], $workflow, $this->account));
  }

  /**
   * Not viewable, another workflow's and missing runs get one refusal.
   */
  public function testEveryRefusalIsTheSameMessage(): void {
    $this->storage->load('1')->willReturn($this->pipeline('wf1', FALSE)->reveal());
    $this->storage->load('2')->willReturn($this->pipeline('other', TRUE)->reveal());
    $this->storage->load('3')->willReturn(NULL);
    $this->reader->detail(Argument::cetera())->shouldNotBeCalled();
    $this->reader->nodeRun(Argument::cetera())->shouldNotBeCalled();

    $messages = [];
    foreach (['1', '2', '3'] as $id) {
      foreach ([GetRunTool::class, GetNodeRunTool::class] as $class) {
        try {
          $this->tool($class)->execute(['run_id' => $id, 'node_id' => 'a.1'], $this->workflow->reveal(), $this->account);
          $this->fail("run $id must be refused");
        }
        catch (\RuntimeException $e) {
          $messages[] = $e->getMessage();
        }
      }
    }
    $this->assertCount(1, array_unique($messages), 'No refusal tells the three cases apart.');
  }

  /**
   * A bad run id is a message for the model.
   */
  public function testBadRunIdIsRefused(): void {
    $this->storage->load(Argument::any())->shouldNotBeCalled();
    foreach ([NULL, '', 'abc', '12x', '1; DROP', str_repeat('9', 30), ['7'], -4, 1.5] as $bad) {
      try {
        $this->tool(GetRunTool::class)->execute(['run_id' => $bad], $this->workflow->reveal(), $this->account);
        $this->fail('A bad run id must be refused: ' . json_encode($bad));
      }
      catch (\RuntimeException $e) {
        $this->assertStringContainsString('run_id', $e->getMessage());
      }
    }
  }

  /**
   * Runs get_node_run and reads the occurrence it answered.
   *
   * @param \Drupal\flowdrop_chat\Turn\Tool\AbstractRunTool $tool
   *   The tool.
   * @param array<string, mixed> $args
   *   The arguments.
   */
  private function occurrence(AbstractRunTool $tool, array $args): mixed {
    $result = $tool->execute($args, $this->workflow->reveal(), $this->account);
    $this->assertIsArray($result);
    return $result['occurrence'];
  }

  /**
   * Passes the node and occurrence on; refuses a node that did not run.
   */
  public function testGetNodeRun(): void {
    $pipeline = $this->pipeline('wf1', TRUE);
    $this->storage->load('7')->willReturn($pipeline->reveal());
    $this->reader->nodeRun($pipeline->reveal(), 'a.1', NULL)->willReturn(['nodeId' => 'a.1', 'occurrence' => 3]);
    $this->reader->nodeRun($pipeline->reveal(), 'a.1', 2)->willReturn(['nodeId' => 'a.1', 'occurrence' => 2]);
    $this->reader->nodeRun($pipeline->reveal(), 'gone.1', NULL)->willReturn(NULL);
    $tool = $this->tool(GetNodeRunTool::class);
    $workflow = $this->workflow->reveal();

    $this->assertSame(3, $this->occurrence($tool, ['run_id' => '7', 'node_id' => ' a.1 ']));
    $this->assertSame(2, $this->occurrence($tool, ['run_id' => '7', 'node_id' => 'a.1', 'occurrence' => 2]));
    $this->assertSame(2, $this->occurrence($tool, ['run_id' => '7', 'node_id' => 'a.1', 'occurrence' => '2']));

    $refused = [
      ['run_id' => '7'],
      ['run_id' => '7', 'node_id' => ' '],
      ['run_id' => '7', 'node_id' => ['x']],
      ['run_id' => '7', 'node_id' => 'gone.1'],
    ];
    foreach ($refused as $args) {
      try {
        $tool->execute($args, $workflow, $this->account);
        $this->fail('Refused: ' . json_encode($args));
      }
      catch (\RuntimeException $e) {
        $this->assertStringContainsString('node', $e->getMessage());
      }
    }
  }

}
