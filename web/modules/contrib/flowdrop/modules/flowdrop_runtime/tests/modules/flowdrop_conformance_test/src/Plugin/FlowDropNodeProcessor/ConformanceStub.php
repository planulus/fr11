<?php

declare(strict_types=1);

namespace Drupal\flowdrop_conformance_test\Plugin\FlowDropNodeProcessor;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Drupal\flowdrop_conformance_test\ConformanceStateKeys;
use Drupal\flowdrop_conformance_test\Plugin\Derivative\ConformanceStubDeriver;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Fixture-driven stub processor for the conformance harness.
 *
 * One derivative exists per fixture-declared node type; the derivative id
 * selects the parameter/output schema from state. The node's OUTPUTS arrive
 * through an ordinary configurable parameter the harness injects into the
 * instance config (ConformanceStateKeys::OUTPUTS_PARAM) — no side-channel,
 * so the stub exercises exactly the resolution machinery under test.
 *
 * Every execution also reports the full resolved parameter bag under the
 * undeclared RESOLVED_OUTPUT key, which passes the output exposure filter
 * untouched; the harness asserts fixture `expect.resolution` against it.
 *
 * @phpstan-import-type SchemaPropertyMap from \Drupal\flowdrop_node_type\Service\NodeMetadataResolver
 */
#[FlowDropNodeProcessor(
  id: "conformance_stub",
  label: new TranslatableMarkup("Conformance Stub"),
  description: "Fixture-driven stub processor (test only)",
  version: "1.0.0",
  deriver: ConformanceStubDeriver::class,
)]
class ConformanceStub extends AbstractFlowDropNodeProcessor implements ContainerFactoryPluginInterface {
  /**
   * The state service, holding the fixture's node-type declarations.
   */
  protected StateInterface $state;

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   */
  public static function create(
    ContainerInterface $container,
    array $configuration,
    $plugin_id,
    $plugin_definition,
  ): static {
    $instance = new static($configuration, $plugin_id, $plugin_definition);
    $instance->state = $container->get('state');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function process(ParameterBagInterface $params): array {
    $declared = $params->get(ConformanceStateKeys::OUTPUTS_PARAM);
    $outputs = [];
    if (is_array($declared)) {
      foreach ($declared as $key => $value) {
        $outputs[(string) $key] = $value;
      }
    }

    $resolved = $params->all();
    unset(
      $resolved[ConformanceStateKeys::OUTPUTS_PARAM],
      $resolved[ConformanceStateKeys::ACTIVE_OUTPUTS_PARAM],
    );
    $outputs[ConformanceStateKeys::RESOLVED_OUTPUT] = $resolved;

    return $outputs;
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    $parameterSchema = $this->typeDeclaration()['parameter_schema'] ?? [];
    $properties = [];
    if (is_array($parameterSchema)) {
      foreach ($parameterSchema as $name => $property) {
        if (!is_array($property)) {
          continue;
        }
        $shaped = [];
        foreach ($property as $key => $value) {
          $shaped[(string) $key] = $value;
        }
        $properties[(string) $name] = $shaped;
      }
    }
    /** @var SchemaPropertyMap $properties */
    return [
      'type' => 'object',
      'properties' => $properties,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    $properties = [];
    $outputs = $this->typeDeclaration()['outputs'] ?? [];
    if (is_array($outputs)) {
      foreach (array_keys($outputs) as $name) {
        $properties[(string) $name] = ['type' => 'string', 'description' => 'Conformance stub output'];
      }
    }
    return ['type' => 'object', 'properties' => $properties];
  }

  /**
   * The fixture declaration for this derivative's node type.
   *
   * @return array<string, mixed>
   *   The declaration written to state by the harness.
   */
  protected function typeDeclaration(): array {
    // The manager provider-namespaces ids (flowdrop_conformance_test:
    // conformance_stub:{type}), so getDerivativeId() would return
    // "conformance_stub:{type}"; the fixture type id is the LAST segment.
    $segments = explode(':', $this->getPluginId());
    $typeId = (string) end($segments);
    $types = $this->state->get(ConformanceStateKeys::TYPES, []);
    $declaration = is_array($types) ? ($types[$typeId] ?? []) : [];
    if (!is_array($declaration)) {
      return [];
    }
    $shaped = [];
    foreach ($declaration as $key => $value) {
      $shaped[(string) $key] = $value;
    }
    return $shaped;
  }

}
