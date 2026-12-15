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
 * Executor for A/B Logic nodes.
 *
 * A/B nodes provide simple conditional logic with random behavior.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
#[FlowDropNodeProcessor(
  id: "a_or_b",
  label: new TranslatableMarkup("A/B"),
  description: "Simple boolean gateway for A/B use case",
  version: "1.0.0"
)]
class AorB extends AbstractFlowDropNodeProcessor implements BranchingNodeProcessorInterface {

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
    $conditionResult = (bool) random_int(0, 1);
    // The coin toss picks a configured VALUE ("a"/"b"); emit that branch's
    // NAME, the port an edge leaves by — see BooleanGateway::process().
    $pickedValue = $conditionResult ? "a" : "b";
    $branches = $params->get(ReservedName::BRANCHES);
    $activeBranch = GatewayBranches::nameForOutcome(
      $pickedValue,
      $branches,
      $pickedValue,
    );
    if ($activeBranch === NULL) {
      // BR-4 — see BooleanGateway::process() for why this is a failure and
      // not a literal.
      throw new InvalidNodeConfigurationException(
        GatewayBranches::unmatchedOutcomeMessage($pickedValue, $branches),
      );
    }

    return [
      ReservedName::ACTIVE_BRANCHES => [$activeBranch],
      "input_value" => NULL,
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
        "weight_a" => [
          "type" => "number",
          "title" => "Weight A",
          "description" => "Weight for variation \"A\"",
          "required" => TRUE,
          "default" => 50,
        ],
        "weight_b" => [
          "type" => "number",
          "title" => "Weight B",
          "description" => "Weight for variation \"B\"",
          "required" => TRUE,
          "default" => 50,
        ],
        ReservedName::BRANCHES => [
          "type" => "array",
          "description" => "The available branches",
          "readOnly" => TRUE,
          "default" => [
            [
              "name" => "A",
              "value" => "a",
            ],
            [
              "name" => "B",
              "value" => "b",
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
                "type" => "string",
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
