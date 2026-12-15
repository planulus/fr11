<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Exception;

/**
 * A required parameter marked `when_missing: skip` resolved to nothing.
 *
 * Thrown by the ParameterResolver instead of MissingParameterException when
 * the node type says a missing value means "this node has nothing to do"
 * (spec CFG-20/CFG-21): the node is skipped, not failed.
 *
 * Deliberately extends \Exception and not \RuntimeException (which every
 * FlowDrop runtime exception, MissingParameterException included, extends):
 * the execution paths treat a \RuntimeException as a node failure, so a skip
 * must not be one. NodeRuntimeService catches it before its generic handler
 * and returns a skipped NodeExecutionResult.
 *
 * @see \Drupal\flowdrop_runtime\Service\ParameterResolver
 * @see \Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionResult::skipped()
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
final class ParameterMissingSkipException extends \Exception {

  /**
   * Constructs a ParameterMissingSkipException.
   *
   * @param string $parameterName
   *   The required parameter that had nothing to resolve.
   */
  public function __construct(
    private readonly string $parameterName,
  ) {
    parent::__construct("Required parameter '{$parameterName}' is missing and its node type says to skip the node.");
  }

  /**
   * The name of the parameter that had nothing to resolve.
   *
   * @return string
   *   The parameter name.
   */
  public function getParameterName(): string {
    return $this->parameterName;
  }

}
