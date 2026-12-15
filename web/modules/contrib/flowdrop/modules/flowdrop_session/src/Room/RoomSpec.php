<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Room;

use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * What a new room (a session) is created with.
 *
 * The only input RoomRepositoryInterface::create() takes. The workflow is
 * the room's default turn target and is required (a room without one has
 * nothing to run a turn on); everything else is optional:
 *
 * - name: NULL names the room after the workflow's label.
 * - owner: NULL leaves the entity's default, the acting user.
 * - metadata: free-form; never policy.
 * - executionMode: 'sync' or 'async'; NULL leaves the entity default (sync).
 * - orchestratorSettings: overrides of the workflow's orchestrator settings.
 * - thirdPartySetting: a setting a module keeps on the room, stamped at
 *   creation.
 *
 * @code
 * $room = $repository->create(RoomSpec::forWorkflow($workflow)
 *   ->named('Support chat')
 *   ->meta(['channel' => 'web']));
 * @endcode
 *
 * Immutable: every modifier returns a new spec.
 *
 * @internal Promoted to @api once a second consumer has used it unchanged
 *   for a minor.
 */
final class RoomSpec {

  /**
   * The room's name, or NULL for the workflow's label.
   */
  private ?string $name = NULL;

  /**
   * The owner's user id, or NULL for the entity default.
   */
  private ?int $ownerId = NULL;

  /**
   * Free-form room metadata.
   *
   * @var array<string, mixed>
   */
  private array $metadata = [];

  /**
   * The execution mode ('sync' or 'async'), or NULL for the entity default.
   */
  private ?string $executionMode = NULL;

  /**
   * Orchestrator setting overrides; empty for none.
   *
   * @var array<string, mixed>
   */
  private array $orchestratorSettings = [];

  /**
   * Third-party settings to stamp, by module then key.
   *
   * @var array<string, array<string, mixed>>
   */
  private array $thirdPartySettings = [];

  /**
   * Constructs a spec; use forWorkflow().
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The room's default turn target.
   */
  private function __construct(
    private readonly WorkflowDefinitionInterface $workflow,
  ) {}

  /**
   * A room whose turns run this workflow.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   *
   * @return self
   *   The spec.
   */
  public static function forWorkflow(WorkflowDefinitionInterface $workflow): self {
    return new self($workflow);
  }

  /**
   * Names the room.
   *
   * @param string|null $name
   *   The name, or NULL (or '') for the workflow's label.
   *
   * @return self
   *   A new spec.
   */
  public function named(?string $name): self {
    $clone = clone $this;
    $clone->name = $name === '' ? NULL : $name;
    return $clone;
  }

  /**
   * Sets the room's owner.
   *
   * @param int|null $uid
   *   The user id, or NULL for the acting user.
   *
   * @return self
   *   A new spec.
   */
  public function ownedBy(?int $uid): self {
    $clone = clone $this;
    $clone->ownerId = $uid;
    return $clone;
  }

  /**
   * Sets the room's metadata.
   *
   * @param array<string, mixed> $metadata
   *   Free-form metadata.
   *
   * @return self
   *   A new spec.
   */
  public function meta(array $metadata): self {
    $clone = clone $this;
    $clone->metadata = $metadata;
    return $clone;
  }

  /**
   * Sets how the room's turns are scheduled.
   *
   * @param string $mode
   *   Either 'sync' (deferred after the response) or 'async' (queued).
   *
   * @return self
   *   A new spec.
   *
   * @throws \InvalidArgumentException
   *   For any other value.
   */
  public function executionMode(string $mode): self {
    if ($mode !== 'sync' && $mode !== 'async') {
      throw new \InvalidArgumentException(sprintf('A room runs its turns "sync" or "async"; "%s" given.', $mode));
    }
    $clone = clone $this;
    $clone->executionMode = $mode;
    return $clone;
  }

  /**
   * Overrides the workflow's orchestrator settings for this room.
   *
   * @param array<string, mixed> $settings
   *   The overrides.
   *
   * @return self
   *   A new spec.
   */
  public function orchestratorSettings(array $settings): self {
    $clone = clone $this;
    $clone->orchestratorSettings = $settings;
    return $clone;
  }

  /**
   * Stamps a third-party setting on the room at creation.
   *
   * @param string $module
   *   The module that owns the setting.
   * @param string $key
   *   The setting's key.
   * @param mixed $value
   *   A serializable value.
   *
   * @return self
   *   A new spec.
   */
  public function thirdPartySetting(string $module, string $key, mixed $value): self {
    $clone = clone $this;
    $clone->thirdPartySettings[$module][$key] = $value;
    return $clone;
  }

  /**
   * The room's default turn target.
   */
  public function getWorkflow(): WorkflowDefinitionInterface {
    return $this->workflow;
  }

  /**
   * The name, or NULL for the workflow's label.
   */
  public function getName(): ?string {
    return $this->name;
  }

  /**
   * The owner's user id, or NULL for the acting user.
   */
  public function getOwnerId(): ?int {
    return $this->ownerId;
  }

  /**
   * The room's metadata.
   *
   * @return array<string, mixed>
   *   Free-form metadata.
   */
  public function getMetadata(): array {
    return $this->metadata;
  }

  /**
   * The execution mode, or NULL for the entity default.
   */
  public function getExecutionMode(): ?string {
    return $this->executionMode;
  }

  /**
   * The orchestrator setting overrides.
   *
   * @return array<string, mixed>
   *   Empty for none.
   */
  public function getOrchestratorSettings(): array {
    return $this->orchestratorSettings;
  }

  /**
   * The third-party settings to stamp.
   *
   * @return array<string, array<string, mixed>>
   *   Keys per module; empty for none.
   */
  public function getThirdPartySettings(): array {
    return $this->thirdPartySettings;
  }

}
