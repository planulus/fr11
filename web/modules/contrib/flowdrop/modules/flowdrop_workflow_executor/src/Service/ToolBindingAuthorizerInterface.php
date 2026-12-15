<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow_executor\Service;

use Drupal\flowdrop\DTO\Tool\ToolPlanBinding;

/**
 * Decides whether a caller may bind the tools it is binding.
 *
 * The one place the two execution doors (the execution service and the
 * launcher) ask the question, so they cannot answer it differently.
 *
 * @internal
 */
interface ToolBindingAuthorizerInterface {

  /**
   * The permission a caller needs to bind tools on its own authority.
   */
  public const PERMISSION = 'bind tools to workflow execution';

  /**
   * Authorizes a binding, returning the binding to carry into the run.
   *
   * @param \Drupal\flowdrop\DTO\Tool\ToolPlanBinding $binding
   *   The caller's binding.
   * @param array<string, mixed> $parentContext
   *   The parent context the caller passed, used to verify a `parent` claim
   *   against the parent run it names. Empty for a top-level caller.
   *
   * @return \Drupal\flowdrop\DTO\Tool\ToolPlanBinding
   *   The binding, with `api` provenance stamped with the acting uid.
   *
   * @throws \Drupal\flowdrop_workflow_executor\Exception\ToolBindingRefusedException
   *   When the caller may not bind these tools.
   */
  public function authorize(ToolPlanBinding $binding, array $parentContext = []): ToolPlanBinding;

}
