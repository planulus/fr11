<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Diagnostic\Mutation;

/**
 * Sets, or removes, one third-party setting on the workflow.
 *
 * The generic edit a diagnostic owned by another module (flowdrop_playground's
 * chat settings) uses to store what it knows about the workflow, without this
 * module learning what the setting is. Replaces the whole value of
 * `{provider}.{key}`; a NULL value removes the key. A no-op on a workflow
 * that cannot hold third-party settings.
 *
 * @api
 */
final class SetThirdPartySetting implements WorkflowMutationInterface {

  /**
   * Constructs a SetThirdPartySetting mutation.
   *
   * @param string $provider
   *   The module the setting belongs to.
   * @param string $key
   *   The setting's key.
   * @param mixed $value
   *   The value to store (config-storable); NULL removes the key.
   */
  public function __construct(
    public readonly string $provider,
    public readonly string $key,
    public readonly mixed $value,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function summary(): string {
    return $this->value === NULL
      ? sprintf('Remove the "%s" setting of "%s".', $this->key, $this->provider)
      : sprintf('Set the "%s" setting of "%s".', $this->key, $this->provider);
  }

}
