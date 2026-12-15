<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\Plugin\FlowDropNodeProcessor;

use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\DynamicPortTrait;

/**
 * A processor-like DynamicPortTrait consumer exposing its protected helpers.
 *
 * A named class rather than an anonymous one so the test can declare the
 * subject's type and reach these methods through it.
 *
 * @see \Drupal\Tests\flowdrop\Unit\Plugin\FlowDropNodeProcessor\DynamicPortTraitTest
 */
final class DynamicPortTraitConsumer {

  use DynamicPortTrait;

  /**
   * A parameter schema that opts in by spreading both dynamic properties.
   *
   * @param array<string, array<string, mixed>> $extraOutputProperties
   *   Extra per-item properties for the output port schema.
   *
   * @return array<string, mixed>
   *   The parameter schema.
   */
  public function schemaWithDynamicPorts(array $extraOutputProperties = []): array {
    return [
      "type" => "object",
      "properties" => [
        "static_param" => ["type" => "string"],
        ...$this->buildDynamicInputsSchema(),
        ...$this->buildDynamicOutputsSchema($extraOutputProperties),
      ],
    ];
  }

  /**
   * A parameter schema that does not opt in to dynamic ports.
   *
   * @return array<string, mixed>
   *   The parameter schema.
   */
  public function schemaWithoutDynamicPorts(): array {
    return [
      "type" => "object",
      "properties" => [
        "static_param" => ["type" => "string"],
      ],
    ];
  }

  /**
   * Exposes the protected definition extractor.
   *
   * @param \Drupal\flowdrop\DTO\ParameterBagInterface $params
   *   The resolved parameters.
   *
   * @return array{0: list<array<int|string, mixed>>, 1: list<array<int|string, mixed>>}
   *   A tuple of [inputDefs, outputDefs].
   */
  public function extractDefs(ParameterBagInterface $params): array {
    return $this->extractDynamicPortDefs($params);
  }

  /**
   * Exposes the protected input value collector.
   *
   * @param \Drupal\flowdrop\DTO\ParameterBagInterface $params
   *   The resolved parameters.
   *
   * @return array<string, mixed>
   *   Input values keyed by port name.
   */
  public function collectValues(ParameterBagInterface $params): array {
    return $this->collectDynamicInputValues($params);
  }

  /**
   * Exposes the protected port name validator.
   *
   * @param array<int, array<int|string, mixed>> $inputDefs
   *   Dynamic input definitions.
   * @param array<int, array<int|string, mixed>> $outputDefs
   *   Dynamic output definitions.
   */
  public function validateNames(array $inputDefs, array $outputDefs): void {
    $this->validatePortNames($inputDefs, $outputDefs);
  }

}
