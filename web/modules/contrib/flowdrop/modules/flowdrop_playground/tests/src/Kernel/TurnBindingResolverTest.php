<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_playground\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_playground\Settings\PlaygroundChatSettings;
use Drupal\flowdrop_playground\Turn\PlaygroundTurnBindingResolver;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Room\RoomRepositoryInterface;
use Drupal\flowdrop_session\Room\RoomSpec;
use Drupal\flowdrop_session\Turn\InterfaceTurnBindingResolver;
use Drupal\flowdrop_session\Turn\TurnBinding;
use Drupal\flowdrop_session\Turn\TurnBindingResolverInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\NullLogger;

/**
 * Where a chat turn's ports come from: the resolvers (F1, F4, Q15).
 *
 * The session module's resolver reads the deprecated interface `turn`, else
 * binds nothing. The Playground decorates it: the workflow's stored chat
 * settings win, otherwise the inner answer stands. The binding follows the
 * workflow, never the session's origin, so a child's room created by its
 * executor binds through the child's own settings.
 *
 * @group flowdrop_playground
 */
#[Group('flowdrop_playground')]
#[RunTestsInSeparateProcesses]
final class TurnBindingResolverTest extends WorkflowExecutionTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_session_test', 'flowdrop_playground'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['flowdrop_playground']);
  }

  /**
   * A chat-shaped workflow with named interface inputs and no binding.
   */
  private function workflow(string $id): WorkflowDefinitionInterface {
    $workflow = $this->createStateGraphWorkflow($id, [
      $this->node('chat_input.1', 'chat_input', [], ['name' => 'Chat Input', 'category' => 'input']),
      $this->node('chat_output.1', 'chat_output', [], ['name' => 'Chat Output', 'category' => 'output']),
    ], [
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
    ]);
    $workflow->setInputPorts([
      ['name' => 'question', 'node_id' => 'chat_input.1', 'port' => 'message'],
      ['name' => 'past', 'node_id' => 'chat_input.1', 'port' => 'history'],
    ]);
    $workflow->setOutputPorts([
      ['name' => 'answer', 'node_id' => 'chat_output.1', 'port' => 'message', 'meta' => ['display' => 'markdown']],
    ]);
    $workflow->save();
    return $workflow;
  }

  /**
   * Creates a session of the workflow.
   */
  private function session(WorkflowDefinitionInterface $workflow): FlowDropSessionInterface {
    return $this->container->get(RoomRepositoryInterface::class)->create(RoomSpec::forWorkflow($workflow));
  }

  /**
   * The container's resolver is the Playground decorator.
   */
  private function resolver(): TurnBindingResolverInterface {
    $resolver = $this->container->get('flowdrop_session.turn_binding_resolver');
    $this->assertInstanceOf(PlaygroundTurnBindingResolver::class, $resolver);
    return $resolver;
  }

  /**
   * The session module's resolver: interface `turn`, else none.
   */
  public function testDefaultResolverReadsInterfaceTurnElseNone(): void {
    $resolver = new InterfaceTurnBindingResolver(new NullLogger());

    $plain = $this->workflow('plain');
    $none = $resolver->resolve($this->session($plain), $plain);
    $this->assertSame(TurnBinding::SOURCE_NONE, $none->source);
    $this->assertTrue($none->isNone());

    $declared = $this->workflow('declared');
    $declared->setInputPorts([
      ['name' => 'question', 'node_id' => 'chat_input.1', 'port' => 'message', 'turn' => 'message'],
    ])->setOutputPorts([
      ['name' => 'answer', 'node_id' => 'chat_output.1', 'port' => 'message', 'turn' => 'reply'],
    ])->save();
    $binding = $resolver->resolve($this->session($declared), $declared);
    $this->assertSame(TurnBinding::SOURCE_INTERFACE_TURN, $binding->source);
    $this->assertSame('question', $binding->toArray()['message']);
    $this->assertSame([['node_id' => 'chat_output.1', 'port' => 'message']], $binding->toArray()['replies']);
  }

  /**
   * Without stored settings the decorator answers what the inner one does.
   */
  public function testDecoratorFallsThroughWithoutSettings(): void {
    $plain = $this->workflow('plain');
    $this->assertSame(TurnBinding::SOURCE_NONE, $this->resolver()->resolve($this->session($plain), $plain)->source);

    $declared = $this->workflow('declared');
    $declared->setInputPorts([
      ['name' => 'question', 'node_id' => 'chat_input.1', 'port' => 'message', 'turn' => 'message'],
    ])->save();
    $binding = $this->resolver()->resolve($this->session($declared), $declared);
    $this->assertSame(TurnBinding::SOURCE_INTERFACE_TURN, $binding->source);
    $this->assertTrue($binding->hasMessage());
  }

  /**
   * Stored settings win over the interface `turn`.
   */
  public function testSettingsWinOverInterfaceTurn(): void {
    $workflow = $this->workflow('both');
    // The interface still says: message = question. The settings say: past.
    $workflow->setInputPorts([
      ['name' => 'question', 'node_id' => 'chat_input.1', 'port' => 'message', 'turn' => 'message'],
      ['name' => 'past', 'node_id' => 'chat_input.1', 'port' => 'history'],
    ]);
    (new PlaygroundChatSettings())->set($workflow, [
      'message' => 'past',
      'replies' => [['node_id' => 'chat_output.1', 'port' => 'message']],
      'sub_workflow_replies' => TRUE,
    ]);
    $workflow->save();

    $binding = $this->resolver()->resolve($this->session($workflow), $workflow);

    $this->assertSame(TurnBinding::SOURCE_SETTINGS, $binding->source);
    $this->assertSame('past', $binding->toArray()['message']);
    $this->assertSame('history', $binding->message()['port'] ?? NULL);
    $this->assertTrue($binding->subWorkflowReplies);
    $this->assertSame([['node_id' => 'chat_output.1', 'port' => 'message']], $binding->toArray()['replies']);
  }

  /**
   * Settings survive a save and reload, and bind the reloaded workflow.
   */
  public function testSettingsBindAfterReload(): void {
    $workflow = $this->workflow('reloaded');
    (new PlaygroundChatSettings())->set($workflow, ['message' => 'question']);
    $workflow->save();
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow');
    $storage->resetCache(['reloaded']);
    $fresh = $storage->load('reloaded');
    $this->assertInstanceOf(WorkflowDefinitionInterface::class, $fresh);

    $binding = $this->resolver()->resolve($this->session($fresh), $fresh);

    $this->assertSame(TurnBinding::SOURCE_SETTINGS, $binding->source);
    $this->assertTrue($binding->isHalfSet());
  }

  /**
   * A child's room created by its executor binds through the child (Q15).
   *
   * The room's own workflow is the parent, yet the question asked is "how
   * does the CHILD take a turn": the answer is the child's settings, not
   * the parent's and not the session's origin.
   */
  public function testChildWorkflowInParentSessionResolvesThroughItsOwnSettings(): void {
    $parent = $this->workflow('parent_chat');
    (new PlaygroundChatSettings())->set($parent, ['message' => 'question']);
    $parent->save();
    $child = $this->workflow('child_chat');
    (new PlaygroundChatSettings())->set($child, [
      'message' => 'past',
      'replies' => [['node_id' => 'chat_output.1', 'port' => 'message']],
    ]);
    $child->save();
    $parentSession = $this->session($parent);

    $binding = $this->resolver()->resolve($parentSession, $child);

    $this->assertSame(TurnBinding::SOURCE_SETTINGS, $binding->source);
    $this->assertSame('past', $binding->toArray()['message']);
    $this->assertFalse($binding->subWorkflowReplies);
    $this->assertSame('parent_chat', $parentSession->getWorkflow()?->id());
  }

  /**
   * A child without settings is not bound by its parent's.
   */
  public function testChildWithoutSettingsIsNotBoundByTheParent(): void {
    $parent = $this->workflow('parent_chat');
    (new PlaygroundChatSettings())->set($parent, ['message' => 'question']);
    $parent->save();
    $child = $this->workflow('child_plain');

    $binding = $this->resolver()->resolve($this->session($parent), $child);

    $this->assertTrue($binding->isNone());
  }

}
