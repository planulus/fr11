<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Kernel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Enum\InterruptStatus;
use Drupal\flowdrop_interrupt\Enum\InterruptType;
use Drupal\flowdrop_interrupt\Form\InterruptInboxForm;
use Drupal\user\UserInterface;
use Symfony\Component\HttpFoundation\InputBag;

/**
 * Tests the free-text filter on the interrupt inbox listing (#3592412).
 *
 * The search box is applied as an OR condition group over `message` and
 * `node_id` — both plain string columns on the base table, so this composes
 * safely with the other conditions without forcing a join. `message` is
 * free text with no indexable shape and stays a substring (`CONTAINS`)
 * match; `node_id` is an opaque, canvas-assigned identifier
 * (`choice_input.1`) that an operator looks up exactly, so it is matched
 * with `=`, not `CONTAINS` — see #3592412 follow-up performance review.
 * `workflow_id` keeps its own dedicated select, `session_id` is an
 * entity_reference the base query resolves separately, and `pipeline_id`,
 * though a string column, is an opaque ID an operator looks up exactly
 * rather than free-texts, so none of the three widen the search.
 *
 * @group flowdrop_interrupt
 */
#[Group('flowdrop_interrupt')]
#[CoversClass(InterruptInboxForm::class)]
#[RunTestsInSeparateProcesses]
final class InterruptInboxSearchFilterTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * The operator whose inbox is under test.
   */
  private UserInterface $operator;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The inbox renders created/expires cells through the date formatter,
    // which needs the system date-format config entities.
    $this->installConfig(['system']);
    $this->operator = $this->createUser(['resolve own flowdrop interrupts', 'view own flowdrop interrupts']);
    $this->setCurrentUser($this->operator);
  }

  /**
   * Creates a pending interrupt owned by the current user.
   *
   * @param string $workflowId
   *   The workflow ID.
   * @param string $nodeId
   *   The node ID.
   * @param string $message
   *   The message.
   * @param \Drupal\flowdrop_interrupt\Enum\InterruptStatus $status
   *   The interrupt status.
   *
   * @return \Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface
   *   The saved interrupt.
   */
  private function createInterrupt(
    string $workflowId,
    string $nodeId,
    string $message,
    InterruptStatus $status = InterruptStatus::Pending,
  ): FlowDropInterruptInterface {
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_interrupt');
    /** @var \Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface $interrupt */
    $interrupt = $storage->create([
      'type' => InterruptType::SchemaForm->value,
      'workflow_id' => $workflowId,
      'node_id' => $nodeId,
      'message' => $message,
      'status' => $status->value,
      'uid' => (int) $this->operator->id(),
    ]);
    $interrupt->save();
    return $interrupt;
  }

  /**
   * Builds the inbox under the given query and returns the row UUIDs.
   *
   * @param array<string, string> $query
   *   The GET query parameters (search, workflow, …).
   *
   * @return array<int, string>
   *   The UUIDs of the rows the inbox shows on the current page.
   */
  private function inboxRowUuids(array $query = []): array {
    $form = $this->buildInboxForm($query);
    $interrupts = $form['interrupts'] ?? NULL;
    $this->assertIsArray($interrupts);
    $options = $interrupts['#options'] ?? NULL;
    $this->assertIsArray($options);
    return array_map('strval', array_keys($options));
  }

  /**
   * Reads the "dismiss all" count, which is computed across the whole pager.
   *
   * @param array<string, string> $query
   *   The GET query parameters.
   */
  private function dismissAllTotal(array $query = []): int {
    $form = $this->buildInboxForm($query);
    $actions = $form['actions'] ?? NULL;
    $this->assertIsArray($actions);
    $dismissAll = $actions['dismiss_all'] ?? NULL;
    $this->assertIsArray($dismissAll);

    // #access is a boolean gated on $total > 0; the plural value carries the
    // count only when there is at least one match, so read it via the
    // formatted string when present.
    $access = $dismissAll['#access'] ?? FALSE;
    if ($access !== TRUE) {
      return 0;
    }
    $value = $dismissAll['#value'] ?? NULL;
    $this->assertTrue(is_string($value) || $value instanceof \Stringable);
    preg_match('/(\d+)/', (string) $value, $matches);
    return isset($matches[1]) ? (int) $matches[1] : 1;
  }

  /**
   * Builds the inbox form under the given GET query.
   *
   * Mutates the query parameters on the kernel test's current request
   * (which already carries a session) instead of pushing a fresh
   * {@see Request}, which would need its own session wired up before the
   * form builder's CSRF handling could touch it.
   *
   * @param array<string, string> $query
   *   The GET query parameters.
   *
   * @return array<string, mixed>
   *   The built form.
   */
  private function buildInboxForm(array $query): array {
    $request = $this->container->get('request_stack')->getCurrentRequest();
    $this->assertNotNull($request);
    $original = $request->query;
    $request->query = new InputBag($query);
    try {
      /** @var array<string, mixed> $form */
      $form = $this->container->get('form_builder')->getForm(InterruptInboxForm::class);
    }
    finally {
      $request->query = $original;
    }
    return $form;
  }

  /**
   * A search term present only in the message column finds the row.
   */
  public function testSearchMatchesMessageOnly(): void {
    $interrupt = $this->createInterrupt('wf_alpha', 'node.1', 'Approve the refund for order 42?');

    $uuids = $this->inboxRowUuids(['search' => 'refund']);
    $this->assertContains((string) $interrupt->uuid(), $uuids,
      'A search term that appears only in the message finds the interrupt.');
  }

  /**
   * A search term that exactly matches the node ID finds the row.
   */
  public function testSearchMatchesNodeIdOnly(): void {
    $interrupt = $this->createInterrupt('wf_alpha', 'choice_input.1', 'Pick an option.');

    $uuids = $this->inboxRowUuids(['search' => 'choice_input.1']);
    $this->assertContains((string) $interrupt->uuid(), $uuids,
      'A search term that exactly matches the node ID — unreachable before this fix — finds the interrupt.');
  }

  /**
   * A search term that is only a substring of the node ID does not match.
   *
   * `node_id` is matched exactly, not with `CONTAINS`: it is an opaque,
   * canvas-assigned identifier an operator looks up exactly, and an exact
   * match is indexable while a leading-wildcard substring match is not.
   */
  public function testSearchDoesNotMatchNodeIdSubstring(): void {
    $this->createInterrupt('wf_alpha', 'choice_input.1', 'Pick an option.');

    $uuids = $this->inboxRowUuids(['search' => 'choice_input']);
    $this->assertSame([], $uuids,
      'A term that is only a substring of the node ID — matching before this fix — no longer matches; the node arm is now an exact match.');
  }

  /**
   * A search term matching neither column finds nothing.
   */
  public function testSearchMatchesNeitherFindsNothing(): void {
    $this->createInterrupt('wf_alpha', 'choice_input.1', 'Pick an option.');

    $uuids = $this->inboxRowUuids(['search' => 'no-such-term-anywhere']);
    $this->assertSame([], $uuids,
      'A term absent from both message and node ID matches nothing.');
  }

  /**
   * The search filter composes with the workflow filter.
   */
  public function testSearchComposesWithWorkflowFilter(): void {
    $alpha = $this->createInterrupt('wf_alpha', 'shared.1', 'Confirm the shared step.');
    $beta = $this->createInterrupt('wf_beta', 'shared.1', 'Confirm the shared step.');

    $this->assertEqualsCanonicalizing(
      [(string) $alpha->uuid()],
      $this->inboxRowUuids(['search' => 'shared', 'workflow' => 'wf_alpha']),
      'Adding a workflow filter narrows the search match to that workflow only.',
    );
    $this->assertEqualsCanonicalizing(
      [(string) $beta->uuid()],
      $this->inboxRowUuids(['search' => 'shared', 'workflow' => 'wf_beta']),
    );
  }

  /**
   * The search filter composes with the inbox's implicit pending-status scope.
   */
  public function testSearchComposesWithStatusScope(): void {
    $pending = $this->createInterrupt('wf_alpha', 'gate.1', 'Approve the gated step.');
    $this->createInterrupt('wf_alpha', 'gate.2', 'Approve the gated step.', InterruptStatus::Resolved);

    $uuids = $this->inboxRowUuids(['search' => 'gated step']);
    $this->assertSame([(string) $pending->uuid()], $uuids,
      'A matching but already-resolved interrupt stays out of the inbox: the search condition composes with the hard pending-status scope, not in place of it.');
  }

  /**
   * The search filter composes with the pager.
   */
  public function testSearchComposesWithPager(): void {
    for ($i = 0; $i < 30; $i++) {
      $this->createInterrupt('wf_alpha', sprintf('paged.%d', $i), 'Approve step ' . $i . ' of the paged batch.');
    }

    $uuids = $this->inboxRowUuids(['search' => 'paged batch']);
    $this->assertCount(25, $uuids,
      'The first page shows at most 25 rows even though 30 match the search.');
    $this->assertSame(30, $this->dismissAllTotal(['search' => 'paged batch']),
      '"Dismiss all" counts every matching row across the whole pager, not just the current page.');
  }

}
