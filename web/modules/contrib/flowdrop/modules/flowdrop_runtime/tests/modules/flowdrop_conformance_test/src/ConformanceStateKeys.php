<?php

declare(strict_types=1);

namespace Drupal\flowdrop_conformance_test;

/**
 * State keys shared between the conformance harness and the stub plugins.
 *
 * The harness (ConformanceTestBase) writes the fixture's node-type
 * declarations here before plugin discovery runs; the deriver mints one
 * stub derivative per declared type and the stub instances read their
 * parameter/output schemas back from the same entry.
 */
final class ConformanceStateKeys {

  private function __construct() {}

  /**
   * State key holding the fixture's node-type declarations.
   *
   * Value shape, keyed by fixture type id:
   * @code
   * [
   *   'probe' => [
   *     'parameter_schema' => ['message' => ['type' => 'string']],
   *     'outputs' => ['result' => ['exposed' => TRUE]],
   *     'branching' => FALSE,
   *   ],
   * ]
   * @endcode
   */
  public const TYPES = 'flowdrop_conformance_test.types';

  /**
   * Config key the harness injects per node instance: the stub's outputs.
   *
   * Deliberately resolved through the ordinary config path (configurable,
   * not connectable), so the stub needs no side-channel to know which node
   * instance it is.
   */
  public const OUTPUTS_PARAM = 'conformance_outputs';

  /**
   * Config key the harness injects on branching nodes: active output ports.
   */
  public const ACTIVE_OUTPUTS_PARAM = 'conformance_active_outputs';

  /**
   * Output key under which every stub reports its resolved parameters.
   *
   * Not declared in any output schema on purpose: undeclared outputs pass
   * the exposure filter untouched, so the record survives regardless of the
   * fixture's output exposure matrix.
   */
  public const RESOLVED_OUTPUT = '__conformance_resolved';

}
