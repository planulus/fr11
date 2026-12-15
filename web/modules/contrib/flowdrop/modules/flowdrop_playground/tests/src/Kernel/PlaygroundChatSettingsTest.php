<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_playground\Kernel;

use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_playground\Settings\PlaygroundChatSettings;
use Drupal\flowdrop_session\Room\MessageQuery;
use Drupal\flowdrop_session\Turn\TurnBinding;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A workflow's Playground chat settings: validation, storage, binding (F4).
 *
 * @group flowdrop_playground
 */
#[Group('flowdrop_playground')]
#[RunTestsInSeparateProcesses]
final class PlaygroundChatSettingsTest extends WorkflowExecutionTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_session_test', 'flowdrop_playground'];

  /**
   * The settings service.
   */
  private PlaygroundChatSettings $settings;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['flowdrop_playground']);
    // The user module's uninstall hook clears this table.
    $this->installSchema('user', ['users_data']);
    $this->settings = $this->container->get(PlaygroundChatSettings::class);
  }

  /**
   * A chat workflow with four inputs and one output on the interface.
   */
  private function workflow(string $id = 'settings_chat'): WorkflowDefinitionInterface&ConfigEntityInterface {
    $workflow = $this->createStateGraphWorkflow($id, [
      $this->node('chat_input.1', 'chat_input', [], ['name' => 'Chat Input', 'category' => 'input']),
      $this->node('chat_output.1', 'chat_output', [], ['name' => 'Chat Output', 'category' => 'output']),
    ], [
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
    ]);
    $this->assertInstanceOf(ConfigEntityInterface::class, $workflow);
    $workflow->setInputPorts([
      ['name' => 'question', 'node_id' => 'chat_input.1', 'port' => 'message'],
      ['name' => 'past', 'node_id' => 'chat_input.1', 'port' => 'history'],
      ['name' => 'sid', 'node_id' => 'chat_input.1', 'port' => 'sessionId'],
      ['name' => 'mid', 'node_id' => 'chat_input.1', 'port' => 'messageId'],
    ]);
    $workflow->setOutputPorts([
      ['name' => 'answer', 'node_id' => 'chat_output.1', 'port' => 'message', 'meta' => ['display' => 'markdown']],
    ]);
    $workflow->save();
    return $workflow;
  }

  /**
   * A complete, valid chat binding for workflow().
   *
   * @return array<string, mixed>
   *   The settings.
   */
  private function chat(): array {
    return [
      'message' => 'question',
      'history' => ['input' => 'past', 'limit' => 5],
      'session_id' => 'sid',
      'message_id' => 'mid',
      'replies' => [['node_id' => 'chat_output.1', 'port' => 'message']],
      'sub_workflow_replies' => TRUE,
    ];
  }

  /**
   * Loads a workflow fresh from storage.
   */
  private function reload(string $id): WorkflowDefinitionInterface&ConfigEntityInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow');
    $storage->resetCache([$id]);
    $workflow = $storage->load($id);
    $this->assertInstanceOf(WorkflowDefinitionInterface::class, $workflow);
    $this->assertInstanceOf(ConfigEntityInterface::class, $workflow);
    return $workflow;
  }

  /**
   * The modules a config entity depends on.
   *
   * @return list<string>
   *   The module names.
   */
  private function moduleDependencies(ConfigEntityInterface $entity): array {
    $modules = $entity->getDependencies()['module'] ?? [];
    return is_array($modules) ? array_values(array_map(static fn (mixed $module): string => is_string($module) ? $module : "", $modules)) : [];
  }

  /**
   * A complete binding has no problems.
   */
  public function testValidBindingHasNoProblems(): void {
    $workflow = $this->workflow();
    $this->assertSame([], $this->settings->validate($workflow, $this->chat()));
    $this->assertSame([], $this->settings->validate($workflow, []), 'An empty binding is shaped right: it binds nothing.');
  }

  /**
   * An input the interface does not have is a problem, whichever key names it.
   */
  public function testUnknownInputNameIsReported(): void {
    $workflow = $this->workflow();
    foreach (['message', 'session_id', 'message_id'] as $key) {
      $problems = $this->settings->validate($workflow, [$key => 'nope']);
      $this->assertCount(1, $problems, $key);
      $this->assertStringContainsString('"nope"', $problems[0]);
      $this->assertStringContainsString($key, $problems[0]);
    }
    $problems = $this->settings->validate($workflow, ['history' => ['input' => 'nope', 'limit' => 3]]);
    $this->assertCount(1, $problems);
    $this->assertStringContainsString('history.input', $problems[0]);
  }

  /**
   * One interface input cannot be bound to two jobs.
   */
  public function testInputBoundTwiceIsReported(): void {
    $problems = $this->settings->validate($this->workflow(), [
      'message' => 'question',
      'session_id' => 'question',
    ]);

    $this->assertCount(1, $problems);
    $this->assertStringContainsString('bound twice', $problems[0]);
    $this->assertStringContainsString('"question"', $problems[0]);
  }

  /**
   * The history window is a whole number from 1 to the room's maximum.
   */
  public function testBadHistoryLimitIsReported(): void {
    $workflow = $this->workflow();
    foreach ([0, -1, '5', 1.5, MessageQuery::MAX_LIMIT + 1] as $limit) {
      $problems = $this->settings->validate($workflow, ['history' => ['input' => 'past', 'limit' => $limit]]);
      $this->assertCount(1, $problems, var_export($limit, TRUE));
      $this->assertStringContainsString('history.limit', $problems[0]);
    }
    $max = ['history' => ['input' => 'past', 'limit' => MessageQuery::MAX_LIMIT]];
    $this->assertSame([], $this->settings->validate($workflow, $max));
    $this->assertSame([], $this->settings->validate($workflow, ['history' => ['input' => 'past']]), 'A missing limit takes the default.');
  }

  /**
   * A reply must name a node the workflow has.
   */
  public function testReplyToUnknownNodeIsReported(): void {
    $problems = $this->settings->validate($this->workflow(), [
      'replies' => [['node_id' => 'ghost.9', 'port' => 'message']],
    ]);

    $this->assertCount(1, $problems);
    $this->assertStringContainsString('"ghost.9"', $problems[0]);
  }

  /**
   * Malformed shapes are reported rather than trusted.
   */
  public function testMalformedShapesAreProblems(): void {
    $workflow = $this->workflow();

    $this->assertStringContainsString('"history" must be a mapping', implode(' ', $this->settings->validate($workflow, ['history' => 'past'])));
    $this->assertStringContainsString('"history.input" must name', implode(' ', $this->settings->validate($workflow, ['history' => ['limit' => 3]])));
    $this->assertStringContainsString('"message" must name', implode(' ', $this->settings->validate($workflow, ['message' => ''])));
    $this->assertStringContainsString('"message" must name', implode(' ', $this->settings->validate($workflow, ['message' => 7])));
    $this->assertStringContainsString('"replies" must be a list', implode(' ', $this->settings->validate($workflow, ['replies' => 'chat_output.1'])));
    $keyed = ['replies' => ['a' => ['node_id' => 'chat_output.1', 'port' => 'message']]];
    $this->assertStringContainsString('"replies" must be a list', implode(' ', $this->settings->validate($workflow, $keyed)));
    $this->assertStringContainsString('Reply 1 must name a node and a port', implode(' ', $this->settings->validate($workflow, ['replies' => [['node_id' => 'chat_output.1']]])));
    $this->assertStringContainsString('Reply 1 must name a node and a port', implode(' ', $this->settings->validate($workflow, ['replies' => ['x']])));
    $this->assertStringContainsString('"sub_workflow_replies" must be true or false', implode(' ', $this->settings->validate($workflow, ['sub_workflow_replies' => 'yes'])));
  }

  /**
   * Every problem is listed, one sentence each.
   */
  public function testProblemsAccumulate(): void {
    $problems = $this->settings->validate($this->workflow(), [
      'message' => 'nope',
      'session_id' => 'nada',
      'replies' => [['node_id' => 'ghost.9', 'port' => 'message']],
    ]);

    $this->assertCount(3, $problems);
  }

  /**
   * The set() method refuses a binding with problems and stores nothing.
   */
  public function testSetThrowsOnProblems(): void {
    $workflow = $this->workflow();

    try {
      $this->settings->set($workflow, ['message' => 'nope', 'session_id' => 'nada']);
      $this->fail('A binding with problems is not stored.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertStringContainsString('"nope"', $e->getMessage());
      $this->assertStringContainsString('"nada"', $e->getMessage());
    }
    $this->assertNull($this->settings->get($workflow));
  }

  /**
   * The get() method returns NULL without settings.
   *
   * With settings it returns the full normalised shape.
   */
  public function testGetNormalises(): void {
    $workflow = $this->workflow();
    $this->assertNull($this->settings->get($workflow));

    $this->settings->set($workflow, ['message' => 'question', 'history' => ['input' => 'past']]);

    $this->assertSame([
      'message' => 'question',
      'history' => ['input' => 'past', 'limit' => 10],
      'session_id' => NULL,
      'message_id' => NULL,
      'replies' => [],
      'sub_workflow_replies' => FALSE,
    ], $this->settings->get($workflow));
  }

  /**
   * Settings stored by hand with junk in them read back clean.
   */
  public function testGetDropsMalformedStoredParts(): void {
    $workflow = $this->workflow();
    $workflow->setThirdPartySetting('flowdrop_playground', 'chat', [
      'message' => 'question',
      'history' => ['input' => 'past', 'limit' => 100000],
      'replies' => [['node_id' => 'chat_output.1', 'port' => 'message'], ['node_id' => 'x'], 'junk'],
      'sub_workflow_replies' => 'true',
    ]);

    $chat = $this->settings->get($workflow);

    $this->assertNotNull($chat);
    $this->assertSame(MessageQuery::MAX_LIMIT, $chat['history']['limit'] ?? NULL);
    $this->assertSame([['node_id' => 'chat_output.1', 'port' => 'message']], $chat['replies']);
    $this->assertFalse($chat['sub_workflow_replies'], 'Only a real TRUE counts.');
  }

  /**
   * The clear() method removes the binding; the workflow has no chat again.
   */
  public function testClear(): void {
    $workflow = $this->workflow();
    $this->settings->set($workflow, $this->chat());
    $this->assertNotNull($this->settings->get($workflow));

    $this->settings->clear($workflow);

    $this->assertNull($this->settings->get($workflow));
    $this->assertNull($this->settings->binding($workflow));
    $this->assertNull($workflow->getThirdPartySetting('flowdrop_playground', 'chat'));
  }

  /**
   * The binding() method makes interface-entry shaped inputs and replies.
   */
  public function testBindingSynthesisesEntries(): void {
    $workflow = $this->workflow();
    $this->assertNull($this->settings->binding($workflow), 'No settings, no binding.');
    $this->settings->set($workflow, $this->chat());

    $binding = $this->settings->binding($workflow);

    $this->assertInstanceOf(TurnBinding::class, $binding);
    $this->assertSame(TurnBinding::SOURCE_SETTINGS, $binding->source);
    $this->assertTrue($binding->subWorkflowReplies);
    $this->assertSame([
      'message' => ['name' => 'question', 'node_id' => 'chat_input.1', 'port' => 'message', 'turn' => 'message'],
      'history' => [
        'name' => 'past',
        'node_id' => 'chat_input.1',
        'port' => 'history',
        'turn' => 'history',
        'meta' => ['limit' => 5],
      ],
      'session_id' => ['name' => 'sid', 'node_id' => 'chat_input.1', 'port' => 'sessionId', 'turn' => 'session_id'],
      'message_id' => ['name' => 'mid', 'node_id' => 'chat_input.1', 'port' => 'messageId', 'turn' => 'message_id'],
    ], $binding->inputs);
    $this->assertSame([
      ['node_id' => 'chat_output.1', 'port' => 'message', 'name' => 'answer', 'meta' => ['display' => 'markdown']],
    ], $binding->replies, 'A reply on an interface output carries its name and meta.');
    $this->assertSame($this->chat(), array_diff_key($binding->toArray(), ['source' => TRUE]));
  }

  /**
   * A reply on a port the interface does not expose is a bare node port.
   */
  public function testReplyOffTheInterfaceHasNoNameOrMeta(): void {
    $workflow = $this->workflow();
    $this->settings->set($workflow, [
      'message' => 'question',
      'replies' => [['node_id' => 'chat_output.1', 'port' => 'other']],
    ]);

    $binding = $this->settings->binding($workflow);

    $this->assertNotNull($binding);
    $this->assertSame([['node_id' => 'chat_output.1', 'port' => 'other']], $binding->replies);
  }

  /**
   * A name the interface no longer has binds nothing.
   */
  public function testNameTheInterfaceLostBindsNothing(): void {
    $workflow = $this->workflow();
    $this->settings->set($workflow, $this->chat());
    $workflow->setInputPorts([
      ['name' => 'past', 'node_id' => 'chat_input.1', 'port' => 'history'],
    ]);

    $binding = $this->settings->binding($workflow);

    $this->assertNotNull($binding);
    $this->assertSame(['history'], array_keys($binding->inputs), 'question, sid and mid are gone from the interface.');
    $this->assertFalse($binding->hasMessage());
  }

  /**
   * Settings are saved with the workflow and add a module dependency.
   */
  public function testSettingsPersistAndAddConfigDependency(): void {
    $workflow = $this->workflow();
    $this->assertNotContains('flowdrop_playground', $this->moduleDependencies($workflow));

    $this->settings->set($workflow, $this->chat());
    $workflow->save();
    $fresh = $this->reload('settings_chat');

    $this->assertSame($this->settings->get($workflow), $this->settings->get($fresh));
    $this->assertContains('flowdrop_playground', $this->moduleDependencies($fresh));

    $this->settings->clear($fresh);
    $fresh->save();
    $this->assertNotContains('flowdrop_playground', $this->moduleDependencies($this->reload('settings_chat')));
  }

  /**
   * Uninstalling the module drops its key from the workflow, not the workflow.
   *
   * Core's ConfigEntityBase::onDependencyRemoval removes the third-party
   * settings of a provider that goes away.
   */
  public function testUninstallingThePlaygroundDropsTheSettings(): void {
    $workflow = $this->workflow();
    $this->settings->set($workflow, $this->chat());
    $workflow->save();

    $this->container->get('module_installer')->uninstall(['flowdrop_playground']);

    $fresh = $this->reload('settings_chat');
    $this->assertSame([], $fresh->getThirdPartyProviders());
    $this->assertNull($fresh->getThirdPartySetting('flowdrop_playground', 'chat'));
    $this->assertNotContains('flowdrop_playground', $this->moduleDependencies($fresh));
    $this->assertSame('settings_chat', $fresh->id(), 'The workflow itself stays.');
  }

}
