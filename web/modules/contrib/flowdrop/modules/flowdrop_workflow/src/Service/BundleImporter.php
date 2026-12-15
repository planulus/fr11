<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\flowdrop\DTO\ValidationResult;
use Drupal\flowdrop\DTO\ValidationWarning;
use Drupal\flowdrop\Service\Bundle\BundleVerifier;
use Drupal\flowdrop\Service\Bundle\VerificationResult;
use Drupal\flowdrop\Utility\NodeAnchor;
use Drupal\flowdrop_node_type\Service\NodeTypeGenerationResult;
use Drupal\flowdrop_node_type\Service\NodeTypeGeneratorInterface;
use Drupal\flowdrop_workflow\DTO\BundleImportResult;
use Drupal\flowdrop_workflow\DTO\WorkflowCapabilityManifest;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * Imports a signed workflow bundle into a site.
 *
 * Orchestrates, in order: verify signature → build the capability manifest →
 * generate node types for installed-but-unprovisioned plugins → validate
 * structure (R1/R4/R5/R9/…) → save the workflow. Generation runs BEFORE
 * validation because R9 requires every referenced node type to exist, and a
 * bundle's own types are provisioned by the import itself; when a later gate
 * refuses the import, the types generated here are deleted again so a refused
 * import writes nothing. Each gate short-circuits, so the returned
 * BundleImportResult always carries the verdict that stopped (or completed)
 * the import. A dry run writes nothing — it validates against the current
 * site and discounts R9 errors for node types the manifest marks generatable,
 * since applying would provision those before validating.
 *
 * Trust enforcement is split: this service decides nothing about permissions;
 * the caller passes $allowUntrusted (computed from the untrusted-import
 * permission plus an explicit confirm), and an untrusted bundle is blocked
 * unless that flag is set.
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
final class BundleImporter {

  /**
   * Machine-name pattern for an imported workflow id (untrusted input).
   *
   * \z (not $) anchors to the true end of the subject: $ also matches
   * just before a trailing "\n", which would let "flow_id\n" through as
   * if it were the valid id "flow_id" (DYN-3).
   */
  private const ID_PATTERN = '/^[a-z0-9_]+\z/';

  /**
   * Human-readable form of ID_PATTERN for the user-facing error message.
   *
   * ID_PATTERN itself uses \z, which would be confusing regex jargon in an
   * API response; this is the shape a caller should match, without the
   * anchor internals.
   */
  private const ID_PATTERN_DISPLAY = '[a-z0-9_]+';

  /**
   * Maximum length of an imported workflow id.
   */
  private const ID_MAX_LENGTH = 64;

  /**
   * The bundle's flow id is too long or does not match ID_PATTERN.
   */
  public const CODE_FLOW_ID_INVALID = 'BUNDLE_FLOW_ID_INVALID';

  /**
   * The bundle has chat-shaped nodes and imports without a chat (a notice).
   */
  public const CODE_CHAT_NOT_SET_UP = 'BUNDLE_CHAT_NOT_SET_UP';

  /**
   * The bundle carries settings of a module this site has not installed.
   *
   * A notice: the settings are kept (Q19), and work once it is installed.
   */
  public const CODE_THIRD_PARTY_PROVIDER_MISSING = 'BUNDLE_THIRD_PARTY_PROVIDER_MISSING';

  /**
   * The node types that make a workflow chat-shaped.
   */
  private const CHAT_SHAPED_TYPES = ['chat_input', 'chat_output', 'text_input', 'text_output'];

  public function __construct(
    private readonly BundleVerifier $verifier,
    private readonly WorkflowValidatorInterface $validator,
    private readonly WorkflowCapabilityManifestBuilder $manifestBuilder,
    private readonly NodeTypeGeneratorInterface $nodeTypeGenerator,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountInterface $currentUser,
    private readonly ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * Imports or previews a bundle.
   *
   * @param array<string, mixed> $bundle
   *   The decoded bundle (payload + signature envelope).
   * @param bool $dryRun
   *   When TRUE, run every gate but write nothing.
   * @param bool $allowUntrusted
   *   When TRUE, proceed even if the signature is untrusted/unsigned.
   *
   * @return \Drupal\flowdrop_workflow\DTO\BundleImportResult
   *   The import outcome.
   */
  public function import(array $bundle, bool $dryRun, bool $allowUntrusted): BundleImportResult {
    // Reject an envelope this release can't interpret before any processing.
    // The format is outside the signed payload, so this is a version gate
    // only, never a trust decision.
    // Strict comparison against the untrusted decoded value: any non-string
    // (or wrong string) is simply not the supported format.
    if (($bundle['format'] ?? NULL) !== BundleVerifier::FORMAT) {
      return new BundleImportResult(BundleImportResult::UNSUPPORTED_FORMAT, VerificationResult::unsigned());
    }

    $verification = $this->verifier->verify($bundle);
    if (!$verification->isTrusted() && !$allowUntrusted) {
      return new BundleImportResult(BundleImportResult::UNTRUSTED_BLOCKED, $verification);
    }

    $payload = is_array($bundle['payload'] ?? NULL) ? $bundle['payload'] : [];
    $flow = is_array($payload['flow'] ?? NULL) ? $payload['flow'] : [];
    $nodes = self::itemList($flow['nodes'] ?? NULL);
    $edges = self::itemList($flow['edges'] ?? NULL);
    $inputPorts = is_array($flow['input_ports'] ?? NULL) ? $flow['input_ports'] : [];
    $outputPorts = is_array($flow['output_ports'] ?? NULL) ? $flow['output_ports'] : [];
    $thirdParty = self::thirdPartySettings($flow['third_party_settings'] ?? NULL);

    // The manifest is the import-time authority on capability presence: a node
    // referencing an uninstalled processor is an actionable "install module X",
    // not a generic structural error. Check it before validation so a missing
    // plugin is reported as such rather than as a validation failure (R1).
    $manifest = $this->manifestBuilder->build($nodes);
    if (!$manifest->canApply()) {
      return new BundleImportResult(BundleImportResult::MISSING_CAPABILITY, $verification, NULL, $manifest);
    }

    // Generate node types for installed-but-unprovisioned plugins BEFORE
    // validation (additive; existing types are left untouched): R9 rejects a
    // node anchored to a node type that does not exist, and a bundle's own
    // types only exist once generation has run. A dry run writes nothing, so
    // it skips generation and discounts the corresponding R9 errors below.
    $generated = $dryRun ? [] : $this->generateNodeTypes($nodes);

    $validation = $this->validator->validate(
      $nodes,
      $edges,
      $this->normalisePortEntries($inputPorts),
      $this->normalisePortEntries($outputPorts),
    );
    if ($dryRun) {
      $validation = $this->withoutGeneratableTypeErrors($validation, $nodes, $manifest);
    }
    if (!$validation->isValid()) {
      $this->rollBackGenerated($generated);
      return new BundleImportResult(BundleImportResult::INVALID, $verification, $validation, $manifest);
    }

    // The flow id (untrusted) becomes the config entity id when present; reject
    // anything that isn't a valid machine name before it reaches storage.
    $flowId = $flow['id'] ?? '';
    $flowId = is_scalar($flowId) ? (string) $flowId : '';
    if ($flowId !== '' && (strlen($flowId) > self::ID_MAX_LENGTH || preg_match(self::ID_PATTERN, $flowId) !== 1)) {
      $this->rollBackGenerated($generated);
      // STORE-9: a refusal must itemise its cause. Build a dedicated
      // ValidationResult rather than reusing the (passing) structural
      // $validation above, so the 422 names the flow-id shape rule instead of
      // reporting an empty `details` list.
      $flowIdValidation = ValidationResult::error(
        'flow.id',
        sprintf(
          'The flow id must be at most %d characters and match %s.',
          self::ID_MAX_LENGTH,
          self::ID_PATTERN_DISPLAY,
        ),
        self::CODE_FLOW_ID_INVALID,
      );
      return new BundleImportResult(BundleImportResult::INVALID, $verification, $flowIdValidation, $manifest);
    }

    // A bundle's id collides with an existing workflow: never overwrite.
    $storage = $this->entityTypeManager->getStorage('flowdrop_workflow');
    if ($flowId !== '' && $storage->load($flowId) !== NULL) {
      $this->rollBackGenerated($generated);
      return new BundleImportResult(BundleImportResult::CONFLICT, $verification, $validation, $manifest);
    }

    // Import refuses nothing over chat: a workflow with chat-shaped nodes is
    // imported, and told it has no chat until it is set up (#3592465).
    $validation = $validation->merge($this->chatSetupNotice($nodes, $thirdParty));
    $validation = $validation->merge($this->missingProviderNotice($thirdParty));

    if ($dryRun) {
      return new BundleImportResult(BundleImportResult::PREFLIGHT_OK, $verification, $validation, $manifest);
    }

    $label = $flow['label'] ?? $flow['name'] ?? 'Imported workflow';
    $description = $flow['description'] ?? '';
    $workflow = $storage->create([
      'id' => $flowId !== '' ? $flowId : 'workflow_' . bin2hex(random_bytes(8)),
      'label' => is_scalar($label) ? (string) $label : 'Imported workflow',
      'description' => is_scalar($description) ? (string) $description : '',
      'nodes' => $nodes,
      'edges' => $edges,
      'input_ports' => $inputPorts,
      'output_ports' => $outputPorts,
      'metadata' => is_array($flow['metadata'] ?? NULL) ? $flow['metadata'] : [],
      'uid' => $this->currentUser->id(),
      'third_party_settings' => $thirdParty,
    ]);

    if (!$workflow instanceof WorkflowDefinitionInterface) {
      // Should not happen for a valid flow; surface as invalid rather than
      // a fatal so the caller gets a structured response.
      $this->rollBackGenerated($generated);
      return new BundleImportResult(BundleImportResult::INVALID, $verification, $validation, $manifest);
    }

    $workflow->save();

    return new BundleImportResult(
      BundleImportResult::APPLIED,
      $verification,
      $validation,
      $manifest,
      (string) $workflow->id(),
      array_values(array_unique(array_filter($generated))),
    );
  }

  /**
   * One notice when the bundle has chat or text input/output nodes and no chat.
   *
   * A workflow chats only when its Playground settings say so. They travel
   * with the bundle as third-party settings; this module reads the
   * `flowdrop_playground.chat` key generically, without knowing what is in
   * it. A bundle without it (older, or a workflow never set up) imports
   * without a chat, and says so. A warning, never a refusal.
   *
   * @param array<int, array<string, mixed>> $nodes
   *   The decoded workflow nodes.
   * @param array<string, array<string, mixed>> $thirdParty
   *   The bundle's third-party settings.
   *
   * @return \Drupal\flowdrop\DTO\ValidationResult
   *   A valid result carrying the notice (none without such nodes, or when
   *   the bundle carries chat settings).
   */
  private function chatSetupNotice(array $nodes, array $thirdParty): ValidationResult {
    if (isset($thirdParty['flowdrop_playground']['chat'])) {
      return ValidationResult::success();
    }
    $types = [];
    foreach ($nodes as $node) {
      $type = NodeAnchor::read($node);
      if (in_array($type, self::CHAT_SHAPED_TYPES, TRUE)) {
        $types[$type] = TRUE;
      }
    }
    if ($types === []) {
      return ValidationResult::success();
    }
    return ValidationResult::success([
      new ValidationWarning(
        'workflow',
        sprintf(
          'The workflow has chat-shaped nodes (%s). It is imported without a chat: set it up in the workflow\'s Playground tab to chat with it.',
          implode(', ', array_keys($types)),
        ),
        self::CODE_CHAT_NOT_SET_UP,
      ),
    ]);
  }

  /**
   * One notice naming the bundle's settings providers that are not installed.
   *
   * Every provider's settings are restored, installed or not (Q19, decided
   * 2026-10-07): an import loses nothing, and a module installed later finds
   * its settings. The cost is a config dependency on a module the site does
   * not have, which a config import elsewhere refuses until it is installed,
   * so the import says which ones.
   *
   * @param array<string, array<string, mixed>> $thirdParty
   *   The bundle's third-party settings.
   *
   * @return \Drupal\flowdrop\DTO\ValidationResult
   *   A valid result carrying the notice, or none when all are installed.
   */
  private function missingProviderNotice(array $thirdParty): ValidationResult {
    $missing = array_values(array_filter(
      array_keys($thirdParty),
      fn(string $provider): bool => !$this->moduleHandler->moduleExists($provider),
    ));
    if ($missing === []) {
      return ValidationResult::success();
    }
    return ValidationResult::success([
      new ValidationWarning(
        'workflow',
        sprintf(
          'The workflow carries settings of modules this site has not installed (%s). They are kept and take effect once the module is installed; until then the workflow depends on a missing module.',
          implode(', ', $missing),
        ),
        self::CODE_THIRD_PARTY_PROVIDER_MISSING,
      ),
    ]);
  }

  /**
   * Narrows a bundle's decoded `third_party_settings` to provider => mapping.
   *
   * @param mixed $raw
   *   The untrusted decoded value.
   *
   * @return array<string, array<string, mixed>>
   *   Provider => key => value; anything not shaped so is dropped. Each
   *   provider's schema judges its own values when the workflow is saved.
   */
  private static function thirdPartySettings(mixed $raw): array {
    $settings = [];
    foreach (is_array($raw) ? $raw : [] as $provider => $values) {
      if (is_string($provider) && $provider !== '' && is_array($values) && $values !== []) {
        $settings[$provider] = array_combine(
          array_map('strval', array_keys($values)),
          array_values($values),
        );
      }
    }
    return $settings;
  }

  /**
   * Generates node types for every node whose type is not yet provisioned.
   *
   * @param array<int, array<string, mixed>> $nodes
   *   The decoded workflow nodes.
   *
   * @return list<string>
   *   The ids of the node types this call created (existing types are skipped
   *   by the generator and never appear here).
   */
  private function generateNodeTypes(array $nodes): array {
    $generated = [];
    foreach ($nodes as $node) {
      $result = $this->nodeTypeGenerator->generate($node);
      if ($result->status === NodeTypeGenerationResult::CREATED) {
        $generated[] = $result->nodeTypeId;
      }
    }
    return $generated;
  }

  /**
   * Deletes the node types a refused import generated.
   *
   * Generation runs before validation (R9 needs the types to exist), so a
   * bundle refused by a later gate has already written its types. They are
   * valid, additive config — but an import that reports failure must leave
   * the site untouched, so they are removed again. Only types this import
   * CREATED are deleted; pre-existing types are never in the list.
   *
   * @param list<string> $generated
   *   The node type ids generated by this import.
   */
  private function rollBackGenerated(array $generated): void {
    if ($generated === []) {
      return;
    }
    $storage = $this->entityTypeManager->getStorage('flowdrop_node_type');
    $entities = $storage->loadMultiple(array_unique($generated));
    if ($entities !== []) {
      $storage->delete($entities);
    }
  }

  /**
   * Drops R9 errors for node types the manifest marks generatable (dry run).
   *
   * A dry run writes nothing, so the node types generation would provision do
   * not exist while the validator runs and R9 flags every node anchored to
   * one. Applying the same bundle would generate those types before
   * validating, so the preflight verdict discounts exactly those errors: R9
   * errors whose node's anchor the manifest bucketed as generatable. All
   * other errors — including R9 errors for types that are neither present nor
   * generatable — stand.
   *
   * @param \Drupal\flowdrop\DTO\ValidationResult $validation
   *   The raw validation result.
   * @param array<int, array<string, mixed>> $nodes
   *   The decoded workflow nodes.
   * @param \Drupal\flowdrop_workflow\DTO\WorkflowCapabilityManifest $manifest
   *   The capability manifest for these nodes.
   *
   * @return \Drupal\flowdrop\DTO\ValidationResult
   *   The adjusted result.
   */
  private function withoutGeneratableTypeErrors(ValidationResult $validation, array $nodes, WorkflowCapabilityManifest $manifest): ValidationResult {
    if ($validation->isValid()) {
      return $validation;
    }

    $generatable = [];
    foreach ($manifest->generatable() as $capability) {
      $generatable[$capability->getNodeTypeId()] = TRUE;
    }
    if ($generatable === []) {
      return $validation;
    }

    // R9's locator is exactly `node.{id}` (no suffix), so the node id is the
    // remainder after the prefix even when it contains dots.
    $anchorsByNodeId = [];
    foreach ($nodes as $node) {
      $nodeId = $node['id'] ?? '';
      $nodeId = is_scalar($nodeId) ? (string) $nodeId : '';
      if ($nodeId !== '') {
        $anchorsByNodeId[$nodeId] = NodeAnchor::read($node);
      }
    }

    $kept = [];
    foreach ($validation->getErrors() as $error) {
      if ((string) $error->getCode() === WorkflowValidatorInterface::CODE_NODE_TYPE_UNKNOWN) {
        $nodeId = substr($error->getParameter(), strlen('node.'));
        $anchor = $anchorsByNodeId[$nodeId] ?? '';
        if ($anchor !== '' && isset($generatable[$anchor])) {
          continue;
        }
      }
      $kept[] = $error;
    }

    return $kept === []
      ? ValidationResult::success($validation->getWarnings())
      : ValidationResult::failure($kept, $validation->getWarnings());
  }

  /**
   * Coerces a decoded, untrusted list into string-keyed array elements.
   *
   * Every element is kept, in order, so validator locators (`node.{index}`,
   * `edge.{index}`) keep addressing the same entries. A non-array element
   * becomes `[]`, which the validator reports against its own index (R5/R3)
   * instead of the import fataling on it.
   *
   * @param mixed $value
   *   The decoded `nodes`/`edges` value from the bundle payload.
   *
   * @return array<int, array<string, mixed>>
   *   The coerced list.
   */
  private static function itemList(mixed $value): array {
    if (!is_array($value)) {
      return [];
    }
    $items = [];
    foreach ($value as $item) {
      $coerced = [];
      if (is_array($item)) {
        foreach ($item as $key => $itemValue) {
          $coerced[(string) $key] = $itemValue;
        }
      }
      $items[] = $coerced;
    }
    return $items;
  }

  /**
   * Coerces untrusted exposure entries into the shape the validator declares.
   *
   * Every entry is kept, in order, so a malformed one still reaches the
   * validator and is reported against its own index rather than being silently
   * dropped here. Only the three keys the validator reads are carried over, and
   * only when they are scalar — the validator casts them to string, which would
   * fatal on an array. Entries stored on the entity are the originals, so
   * author metadata (title/description/examples) is not lost by this.
   *
   * @param array<mixed> $ports
   *   The decoded exposure entries from the bundle payload.
   *
   * @return list<array{name?: string, node_id?: string, port?: string}>
   *   The coerced entries, one per input entry.
   */
  private function normalisePortEntries(array $ports): array {
    $normalised = [];

    foreach ($ports as $entry) {
      $coerced = [];
      if (is_array($entry)) {
        foreach (['name', 'node_id', 'port'] as $key) {
          if (isset($entry[$key]) && is_scalar($entry[$key])) {
            $coerced[$key] = (string) $entry[$key];
          }
        }
      }
      $normalised[] = $coerced;
    }

    return $normalised;
  }

}
