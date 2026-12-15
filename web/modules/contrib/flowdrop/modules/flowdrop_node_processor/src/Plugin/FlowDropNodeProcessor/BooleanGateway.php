<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Exception\InvalidNodeConfigurationException;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\BranchingNodeProcessorInterface;
use Drupal\flowdrop\Utility\GatewayBranches;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Executor for Gateway/Branch nodes.
 *
 * Gateway nodes split execution paths based on conditions, allowing workflows
 * to branch into multiple execution paths. Similar to BPMN gateways.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
#[FlowDropNodeProcessor(
  id: "boolean_gateway",
  label: new TranslatableMarkup("Boolean Gateway"),
  description: "Split execution paths based on conditions for workflow branching",
  version: "1.0.0"
)]
class BooleanGateway extends AbstractFlowDropNodeProcessor implements BranchingNodeProcessorInterface {

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   A configuration array containing information about the plugin instance.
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
    return new static($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public function process(ParameterBagInterface $params): array {
    $inputValue = $params->get("value");
    $branches = $params->get(ReservedName::BRANCHES);
    // Emit the CONFIGURED branch name: that name is the output port the editor
    // drew, and the name every edge's source handle carries.
    $activeBranch = GatewayBranches::nameForOutcome(
      (bool) $inputValue,
      $branches,
      $inputValue ? "true" : "false",
    );
    if ($activeBranch === NULL) {
      // BR-4: branches are configured and none of them answers this outcome.
      // Emitting a literal here would name a port the node does not carry,
      // gating off every outgoing edge with nothing said; fail instead, so an
      // error edge can route it (ERR-7) or the run stops where the fault is.
      throw new InvalidNodeConfigurationException(
        GatewayBranches::unmatchedOutcomeMessage((bool) $inputValue, $branches),
      );
    }

    return [
      ReservedName::ACTIVE_BRANCHES => [$activeBranch],
      "input_value" => $inputValue,
      "execution_metadata" => [
        "timestamp" => time(),
        "gateway_type" => "branch",
        "flow_control" => TRUE,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    return [
      "type" => "object",
      "properties" => [
        "value" => [
          "type" => "boolean",
          "title" => "Input Value",
          "description" => "The value to evaluate against branch conditions",
          "required" => TRUE,
        ],
        ReservedName::BRANCHES => [
          "type" => "array",
          "description" => "The active branches",
          "readOnly" => TRUE,
          "default" => [
            [
              "name" => "True",
              "value" => TRUE,
            ],
            [
              "name" => "False",
              "value" => FALSE,
            ],
          ],
          "items" => [
            "type" => "object",
            "properties" => [
              "name" => [
                "type" => "string",
                "description" => "The name of the branch",
              ],
              "value" => [
                "type" => "boolean",
                "description" => "The value of the branch",
              ],
            ],
          ],
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    return [];
  }

}
