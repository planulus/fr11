<?php

declare(strict_types=1);

namespace Drupal\flowdrop_conformance_test\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\BranchingNodeProcessorInterface;
use Drupal\flowdrop_conformance_test\ConformanceStateKeys;
use Drupal\flowdrop_conformance_test\Plugin\Derivative\ConformanceStubDeriver;

/**
 * Branching variant of the conformance stub (gateway semantics).
 *
 * Declares itself a branching processor and emits ACTIVE_BRANCHES from the
 * harness-injected ACTIVE_OUTPUTS_PARAM config, so fixtures steer which
 * branch a gateway takes per run without any condition logic.
 */
#[FlowDropNodeProcessor(
  id: "conformance_branching_stub",
  label: new TranslatableMarkup("Conformance Branching Stub"),
  description: "Fixture-driven branching stub processor (test only)",
  version: "1.0.0",
  deriver: ConformanceStubDeriver::class,
)]
class ConformanceBranchingStub extends ConformanceStub implements BranchingNodeProcessorInterface {

  /**
   * {@inheritdoc}
   */
  public function process(ParameterBagInterface $params): array {
    $outputs = parent::process($params);

    $active = $params->get(ConformanceStateKeys::ACTIVE_OUTPUTS_PARAM);
    if (is_string($active) && $active !== '') {
      $active = [$active];
    }
    if (is_array($active) && $active !== []) {
      $outputs[ReservedName::ACTIVE_BRANCHES] = array_values(array_map(
        static fn ($branch): string => is_scalar($branch) ? (string) $branch : '',
        $active,
      ));
    }

    return $outputs;
  }

}
