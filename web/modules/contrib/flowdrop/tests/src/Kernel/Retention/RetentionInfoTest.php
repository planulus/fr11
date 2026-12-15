<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Kernel\Retention;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Retention\RetentionInfoInterface;
use Drupal\flowdrop_interrupt\Enum\InterruptStatus;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_session\Constants\MessageStatus;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_retention_test\Hook\RetentionTestHooks;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the retention declaration.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
final class RetentionInfoTest extends RetentionKernelTestBase {

  /**
   * Tests that every declared field really exists on the entity type.
   *
   * A renamed base field would otherwise break the report silently: the
   * entity query would throw, the row would be caught and blanked, and the
   * status line would keep rendering as if nothing were wrong.
   */
  public function testDeclaredFieldsExist(): void {
    $fieldManager = $this->container->get('entity_field.manager');
    $declarations = $this->infoService()->getDeclarations();
    $this->assertNotEmpty($declarations);

    foreach ($declarations as $entityTypeId => $declaration) {
      $fields = $fieldManager->getBaseFieldDefinitions($entityTypeId);
      $names = array_keys($fields);

      $this->assertContains($this->declarationString($declaration, 'age_field'), $names, "$entityTypeId: age_field is not a base field.");
      if ($declaration['status_field'] !== NULL) {
        $this->assertContains($this->declarationString($declaration, 'status_field'), $names, "$entityTypeId: status_field is not a base field.");
      }
      foreach ($this->declarationList($declaration, 'payload_fields') as $field) {
        $this->assertContains($field, $names, "$entityTypeId: payload field $field does not exist.");
      }
      $this->assertInstanceOf(TranslatableMarkup::class, $declaration['label']);
      $this->assertContains($declaration['kind'], [
        RetentionInfoInterface::KIND_POLICY,
        RetentionInfoInterface::KIND_EXISTING_CLEANUP,
        RetentionInfoInterface::KIND_TTL,
      ]);
    }
  }

  /**
   * Tests that terminal statuses come from the enum that owns the vocabulary.
   */
  public function testTerminalStatusesMatchTheOwningEnum(): void {
    $declarations = $this->infoService()->getDeclarations();

    $expected = [
      'flowdrop_job' => JobStatus::terminalStatuses(),
      'flowdrop_pipeline' => PipelineStatus::terminalStatuses(),
      'flowdrop_session' => SessionStatus::terminalStatuses(),
      'flowdrop_session_message' => MessageStatus::terminalStatuses(),
      'flowdrop_interrupt' => InterruptStatus::terminalStatuses(),
      'flowdrop_workflow_snapshot' => WorkflowSnapshot::terminalStatuses(),
    ];

    foreach ($expected as $entityTypeId => $statuses) {
      $this->assertSame($statuses, $this->declarationList($declarations[$entityTypeId], 'terminal_statuses'), $entityTypeId);
      $failure = $this->declarationList($declarations[$entityTypeId], 'failure_statuses');
      $this->assertSame($failure, array_values(array_intersect($failure, $statuses)), "$entityTypeId: failure statuses are not a subset of terminal statuses.");
    }

    // The two age-only types own no vocabulary and must not invent one.
    $this->assertSame([], $this->declarationList($declarations['state_checkpoint'], 'terminal_statuses'));
    $this->assertNull($declarations['state_checkpoint']['status_field']);
    $this->assertSame([], $this->declarationList($declarations['flowdrop_memory_record'], 'terminal_statuses'));
  }

  /**
   * Tests that the two status lists partition each vocabulary.
   *
   * The report counts held rows with `IN <non-terminal>` rather than
   * `NOT IN <terminal>`, so a value missing from both lists would vanish
   * from the report rather than show up in one column or the other.
   */
  public function testStatusListsPartitionEachVocabulary(): void {
    $expected = [
      'flowdrop_job' => ['idle', 'pending', 'running', 'interrupted'],
      'flowdrop_pipeline' => ['pending', 'running', 'paused'],
      'flowdrop_session' => ['idle', 'running', 'awaiting_input'],
      'flowdrop_session_message' => ['pending', 'processing', 'awaiting_input'],
      'flowdrop_interrupt' => ['pending'],
      'flowdrop_workflow_snapshot' => ['pending', 'running', 'paused', 'interrupted'],
    ];

    $declarations = $this->infoService()->getDeclarations();
    foreach ($expected as $entityTypeId => $nonTerminal) {
      $declaration = $declarations[$entityTypeId];
      $actual = $this->declarationList($declaration, 'non_terminal_statuses');
      sort($actual);
      sort($nonTerminal);
      $this->assertSame($nonTerminal, $actual, $entityTypeId);
      $this->assertSame(
        [],
        array_intersect($actual, $this->declarationList($declaration, 'terminal_statuses')),
        "$entityTypeId: a status is both terminal and non-terminal.",
      );
    }
  }

  /**
   * Tests that the declaration carries no cascade keys.
   *
   * `parent` and `root_only_condition` described a cascade nothing in this
   * release performs. They were removed rather than shipped unused: an
   * informational key that no code reads is a claim no test can keep true.
   */
  public function testNoUnusedCascadeKeys(): void {
    foreach ($this->infoService()->getDeclarations() as $entityTypeId => $declaration) {
      $this->assertArrayNotHasKey('parent', $declaration, $entityTypeId);
      $this->assertArrayNotHasKey('root_only_condition', $declaration, $entityTypeId);
    }
  }

  /**
   * Tests that a memory record ages by created, not by its expiry stamp.
   */
  public function testMemoryRecordAgesByCreated(): void {
    $declaration = $this->infoService()->getDeclarations()['flowdrop_memory_record'];

    $this->assertSame('created', $declaration['age_field'], 'expires points into the future and is NULL for permanent records.');
    $this->assertSame('expires', $declaration['expiry_field']);
  }

  /**
   * Tests that paused, pending and running are never treated as terminal.
   */
  public function testLiveStatusesAreNeverTerminal(): void {
    $declarations = $this->infoService()->getDeclarations();

    $pipeline = $this->declarationList($declarations['flowdrop_pipeline'], 'terminal_statuses');
    $job = $this->declarationList($declarations['flowdrop_job'], 'terminal_statuses');
    $session = $this->declarationList($declarations['flowdrop_session'], 'terminal_statuses');

    $this->assertNotContains('paused', $pipeline);
    $this->assertNotContains('pending', $pipeline);
    $this->assertNotContains('running', $pipeline);
    $this->assertNotContains('idle', $job);
    $this->assertNotContains('interrupted', $job);
    $this->assertNotContains('idle', $session);
    $this->assertNotContains('awaiting_input', $session);
  }

  /**
   * Tests that only installed entity types are declared.
   */
  public function testUninstalledTypesAreFilteredOut(): void {
    $declarations = $this->infoService()->getDeclarations();
    $entityTypeManager = $this->entityTypeManager();

    foreach (array_keys($declarations) as $entityTypeId) {
      $this->assertTrue($entityTypeManager->hasDefinition($entityTypeId), $entityTypeId);
    }
  }

  /**
   * Tests that hook_flowdrop_retention_info_alter() is invoked.
   */
  public function testAlterHookIsInvoked(): void {
    $this->assertArrayHasKey('state_checkpoint', $this->infoService()->getDeclarations());

    $this->container->get('module_installer')->install(['flowdrop_retention_test']);
    $this->container->get('state')->set(RetentionTestHooks::ALTER_FLAG, TRUE);

    $service = $this->container->get('flowdrop.retention_info');
    $this->assertInstanceOf(RetentionInfoInterface::class, $service);
    $declarations = $service->getDeclarations();

    $this->assertArrayNotHasKey('state_checkpoint', $declarations);
    $this->assertSame(RetentionTestHooks::ALTERED_LABEL, $this->declarationString($declarations['flowdrop_job'], 'label'));
  }

  /**
   * Tests that repointing status_enum in the alter hook takes effect.
   *
   * The status lists are resolved after the alter runs, so a hook that names
   * a different vocabulary gets that vocabulary's values — it does not have
   * to restate them, and its change is not silently discarded.
   */
  public function testAlterCanRepointTheStatusVocabulary(): void {
    $this->container->get('module_installer')->install(['flowdrop_retention_test']);
    $this->container->get('state')->set(RetentionTestHooks::REPOINT_FLAG, TRUE);

    $service = $this->container->get('flowdrop.retention_info');
    $this->assertInstanceOf(RetentionInfoInterface::class, $service);
    $declaration = $service->getDeclarations()['flowdrop_session'];

    $this->assertSame(MessageStatus::class, $declaration['status_enum']);
    $this->assertSame(MessageStatus::terminalStatuses(), $this->declarationList($declaration, 'terminal_statuses'));
    $this->assertSame(
      ['pending', 'processing', 'awaiting_input'],
      $this->declarationList($declaration, 'non_terminal_statuses'),
    );
  }

}
