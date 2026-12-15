<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type_test\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;

/**
 * Test processor whose schema discovery raises an \Error, not an \Exception.
 *
 * The sibling of ThrowingProbe, pinning the other side of the swallow: the
 * resolver's catch names \Exception, so an \Error (the family a TypeError from
 * a broken plugin belongs to) propagates and fails the request instead of
 * being logged away.
 */
#[FlowDropNodeProcessor(
  id: "fatal_probe",
  label: new TranslatableMarkup("Fatal Probe"),
  description: "Raises an \\Error on schema discovery (test only)",
  version: "1.0.0"
)]
class FatalProbe extends AbstractFlowDropNodeProcessor {

  /**
   * {@inheritdoc}
   */
  public function process(ParameterBagInterface $params): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    throw new \Error('Engine-level schema discovery failure (test only).');
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    return [
      "type" => "object",
      "properties" => [],
    ];
  }

}
