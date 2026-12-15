<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Retention;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The in-code retention declaration for FlowDrop's runtime entity types.
 *
 * Held as a constant in the base module rather than discovered from YAML or
 * a plugin type: the set is small, closed, and changes only when a runtime
 * entity type is added, so discovery would buy nothing and cost a cache bin.
 * A distribution that needs to add or adjust a type implements
 * hook_flowdrop_retention_info_alter().
 *
 * The declaration never restates a status vocabulary. It names the enum that
 * owns it by class string and asks that enum for its own cases, resolved
 * lazily, so the base module keeps no compile-time dependency on a submodule
 * it sits below, and a vocabulary change lands in one file.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class RetentionInfo implements RetentionInfoInterface {

  use StringTranslationTrait;

  /**
   * The declarations, before installed-type filtering and altering.
   *
   * `label` is absent here because a class constant cannot hold a
   * TranslatableMarkup; labels come from self::labels(). The two status
   * lists are absent because they are resolved from `status_enum` after the
   * alter hook has run.
   *
   * @var array<string, array<string, mixed>>
   */
  private const DECLARATIONS = [
    'flowdrop_session' => [
      'entity_type' => 'flowdrop_session',
      'kind' => self::KIND_POLICY,
      'age_field' => 'changed',
      'expiry_field' => NULL,
      'status_field' => 'status',
      'status_enum' => 'Drupal\flowdrop_session\Constants\SessionStatus',
      'failure_statuses' => ['failed'],
      'payload_fields' => ['metadata'],
      'config_key' => 'flowdrop_session',
    ],
    'flowdrop_pipeline' => [
      'entity_type' => 'flowdrop_pipeline',
      'kind' => self::KIND_POLICY,
      'age_field' => 'changed',
      'expiry_field' => NULL,
      'status_field' => 'status',
      'status_enum' => 'Drupal\flowdrop_pipeline\Constants\PipelineStatus',
      'failure_statuses' => ['failed'],
      'payload_fields' => ['input_data', 'output_data', 'execution_context', 'error_message'],
      'config_key' => 'flowdrop_pipeline',
    ],
    'flowdrop_job' => [
      'entity_type' => 'flowdrop_job',
      'kind' => self::KIND_POLICY,
      'age_field' => 'changed',
      'expiry_field' => NULL,
      'status_field' => 'status',
      'status_enum' => 'Drupal\flowdrop_job\Constants\JobStatus',
      'failure_statuses' => ['failed'],
      'payload_fields' => ['input_data', 'output_data', 'metadata', 'error_message'],
      'config_key' => 'flowdrop_job',
    ],
    'flowdrop_session_message' => [
      'entity_type' => 'flowdrop_session_message',
      'kind' => self::KIND_POLICY,
      'age_field' => 'timestamp',
      'expiry_field' => NULL,
      'status_field' => 'status',
      'status_enum' => 'Drupal\flowdrop_session\Constants\MessageStatus',
      'failure_statuses' => ['failed'],
      'payload_fields' => ['content', 'metadata'],
      'config_key' => 'flowdrop_session_message',
    ],
    'state_checkpoint' => [
      'entity_type' => 'state_checkpoint',
      'kind' => self::KIND_POLICY,
      'age_field' => 'created',
      'expiry_field' => NULL,
      'status_field' => NULL,
      'status_enum' => NULL,
      'failure_statuses' => [],
      'payload_fields' => ['state_data', 'metadata'],
      'config_key' => 'state_checkpoint',
    ],
    'flowdrop_interrupt' => [
      'entity_type' => 'flowdrop_interrupt',
      'kind' => self::KIND_EXISTING_CLEANUP,
      'age_field' => 'changed',
      'expiry_field' => NULL,
      'status_field' => 'status',
      'status_enum' => 'Drupal\flowdrop_interrupt\Enum\InterruptStatus',
      'failure_statuses' => ['expired', 'cancelled'],
      'payload_fields' => [],
      'config_key' => NULL,
    ],
    'flowdrop_workflow_snapshot' => [
      'entity_type' => 'flowdrop_workflow_snapshot',
      'kind' => self::KIND_EXISTING_CLEANUP,
      'age_field' => 'created',
      'expiry_field' => NULL,
      'status_field' => 'snapshot_status',
      'status_enum' => 'Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot',
      'failure_statuses' => ['failed'],
      'payload_fields' => [],
      'config_key' => NULL,
    ],
    // A memory record ages by `created` like everything else. `expires` is a
    // stamp in the *future* and NULL there means permanent, so it says
    // nothing about how old a row is — eligibility for this kind reads
    // `expiry_field` instead.
    'flowdrop_memory_record' => [
      'entity_type' => 'flowdrop_memory_record',
      'kind' => self::KIND_TTL,
      'age_field' => 'created',
      'expiry_field' => 'expires',
      'status_field' => NULL,
      'status_enum' => NULL,
      'failure_statuses' => [],
      'payload_fields' => [],
      'config_key' => NULL,
    ],
  ];

  /**
   * Memoised result of getDeclarations(), per request.
   *
   * @var array<string, array<string, mixed>>|null
   */
  private ?array $declarations = NULL;

  /**
   * Constructs a RetentionInfo object.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager, used to drop types whose module is off.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   The module handler, used to invoke the alter hook.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getDeclarations(): array {
    if ($this->declarations !== NULL) {
      return $this->declarations;
    }

    $labels = $this->labels();
    $info = [];
    foreach (self::DECLARATIONS as $entityTypeId => $declaration) {
      if (!$this->entityTypeManager->hasDefinition($entityTypeId)) {
        continue;
      }
      $declaration['label'] = $labels[$entityTypeId];
      $info[$entityTypeId] = $declaration;
    }

    $this->moduleHandler->alter('flowdrop_retention_info', $info);

    // A hook can write anything — including replacing the array with a
    // non-array — so everything past this point is narrowed before it is
    // read.
    $resolved = [];
    $altered = is_array($info) ? $info : [];
    foreach ($altered as $entityTypeId => $declaration) {
      if (!is_string($entityTypeId) || !is_array($declaration)) {
        continue;
      }

      // Resolving after the alter is what lets a hook repoint `status_enum`
      // at a different vocabulary and have it take effect; a hook that would
      // rather state the values outright sets the lists itself, and they are
      // left alone.
      $statusEnum = $declaration['status_enum'] ?? NULL;
      $terminal = isset($declaration['terminal_statuses'])
        ? $this->stringList($declaration['terminal_statuses'])
        : $this->resolveStatuses($statusEnum, 'terminalStatuses');
      $nonTerminal = isset($declaration['non_terminal_statuses'])
        ? $this->stringList($declaration['non_terminal_statuses'])
        : array_values(array_diff($this->resolveAllStatuses($statusEnum), $terminal));

      $declaration['terminal_statuses'] = $terminal;
      $declaration['non_terminal_statuses'] = $nonTerminal;

      /** @var array<string, mixed> $declaration */
      $resolved[$entityTypeId] = $declaration;
    }

    $this->declarations = $resolved;

    return $resolved;
  }

  /**
   * The human-readable label of each declared type.
   *
   * Kept beside the constant rather than read from the entity type
   * definition: the report names the store, not the entity, and a label
   * literal here stays translatable without loading every definition.
   *
   * @return array<string, \Drupal\Core\StringTranslation\TranslatableMarkup>
   *   Labels keyed by entity type id.
   */
  private function labels(): array {
    return [
      'flowdrop_session' => new TranslatableMarkup('Sessions'),
      'flowdrop_pipeline' => new TranslatableMarkup('Pipelines'),
      'flowdrop_job' => new TranslatableMarkup('Jobs'),
      'flowdrop_session_message' => new TranslatableMarkup('Session messages'),
      'state_checkpoint' => new TranslatableMarkup('State checkpoints'),
      'flowdrop_interrupt' => new TranslatableMarkup('Interrupts'),
      'flowdrop_workflow_snapshot' => new TranslatableMarkup('Workflow snapshots'),
      'flowdrop_memory_record' => new TranslatableMarkup('Memory records'),
    ];
  }

  /**
   * Asks a status vocabulary for one of its published status lists.
   *
   * Lazy on purpose. The named classes live in modules that sit above the
   * base module, so the class may simply not be there; that is not an error,
   * it is an uninstalled submodule, and the caller gets an empty list.
   *
   * @param mixed $statusEnum
   *   The declared class string, or NULL for an age-only type.
   * @param string $method
   *   The static method to call on it.
   *
   * @return array<int, string>
   *   The status values, empty when unresolvable.
   */
  private function resolveStatuses(mixed $statusEnum, string $method): array {
    if (!is_string($statusEnum) || $statusEnum === '') {
      return [];
    }
    if (!class_exists($statusEnum) || !method_exists($statusEnum, $method)) {
      return [];
    }

    return $this->stringList($statusEnum::$method());
  }

  /**
   * Every value a status vocabulary can take.
   *
   * A backed enum answers for itself; the snapshot DTO is a plain class and
   * publishes its list as a static method instead.
   *
   * @param mixed $statusEnum
   *   The declared class string, or NULL for an age-only type.
   *
   * @return array<int, string>
   *   Every status value, empty when unresolvable.
   */
  private function resolveAllStatuses(mixed $statusEnum): array {
    if (!is_string($statusEnum) || $statusEnum === '' || !class_exists($statusEnum)) {
      return [];
    }

    if (is_subclass_of($statusEnum, \BackedEnum::class)) {
      return array_values(array_map(
        static fn (\BackedEnum $case): string => (string) $case->value,
        $statusEnum::cases(),
      ));
    }

    return $this->resolveStatuses($statusEnum, 'allStatuses');
  }

  /**
   * Narrows an arbitrary value to a list of strings.
   *
   * @param mixed $value
   *   The raw value.
   *
   * @return array<int, string>
   *   The strings it contained, in order.
   */
  private function stringList(mixed $value): array {
    if (!is_array($value)) {
      return [];
    }

    return array_values(array_filter($value, 'is_string'));
  }

}
