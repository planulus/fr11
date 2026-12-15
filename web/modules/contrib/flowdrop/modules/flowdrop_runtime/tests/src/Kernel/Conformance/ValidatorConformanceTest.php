<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Kernel\Conformance;

/**
 * Runs the validator-refusal fixtures through the real plugin manager.
 *
 * These fixtures exist to give the validator's R-code rules a **second
 * witness that is not a mock**. `WorkflowValidatorTest` is the fast feedback
 * loop and stays the primary pin, but it prophesies the node processor
 * plugin manager and the node metadata resolver, so 31 of GR-VAL's rules
 * rested entirely on the fidelity of those mocks: if real plugin metadata
 * diverged from what the prophecies return, the rules were pinned against a
 * fiction and nothing would say so.
 *
 * The conformance harness already materializes fixture `node_types` as real
 * `flowdrop_node_type` entities backed by real processor plugins, and the
 * launcher re-runs the validator over the stored definition (VAL-LAUNCH), so
 * a fixture whose `expect.launch` names a rule pins that rule against the
 * real stack for free. Where the two witnesses disagree, the disagreement is
 * the finding: either the code or the rule sentence is wrong.
 *
 * Refusal happens above the orchestrator, so these run once against the
 * default engine rather than per engine.
 *
 * @group flowdrop_runtime
 */
class ValidatorConformanceTest extends ConformanceTestBase {

  /**
   * {@inheritdoc}
   */
  protected static function fixtureDirectories(): array {
    return [dirname(__DIR__, 3) . '/fixtures/validator'];
  }

}
