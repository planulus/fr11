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
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Executor for Switch Gateway.
 *
 * Switch provides conditional behavior based on expression matching.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
#[FlowDropNodeProcessor(
  id: "switch_gateway",
  label: new TranslatableMarkup("Switch Gateway"),
  description: "A selection control flow mechanism that changes execution control based on the value of an expression.",
  version: "1.0.0"
)]
class SwitchGateway extends AbstractFlowDropNodeProcessor implements BranchingNodeProcessorInterface {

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
    $expression = $params->get("expression");
    $defaultBranch = $params->get("default_branch");
    $branches = $params->get(ReservedName::BRANCHES);
    $activeBranch = NULL;

    if (is_array($branches)) {
      foreach ($branches as $branch) {
        if (is_array($branch) && ($branch["value"] ?? NULL) === $expression) {
          $activeBranch = $branch["name"] ?? NULL;
          break;
        }
      }
    }

    if ($activeBranch === NULL) {
      $activeBranch = $defaultBranch;
    }

    if (empty($activeBranch)) {
      $expressionLabel = is_scalar($expression) ? (string) $expression : get_debug_type($expression);
      throw new InvalidNodeConfigurationException("No active branch found for expression: {$expressionLabel}");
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
        "expression" => [
          "type" => "string",
          "title" => "Expression",
          "description" => "The value to be evaluated",
          "required" => TRUE,
          "default" => "",
        ],
        "default_branch" => [
          "type" => "string",
          "title" => "Default Branch",
          "description" => "Branch to use when no value matches",
          "default" => "default",
          // Names an item of `branches` by its `name`, so the editor can show
          // it as a mark on that row instead of a separate field.
          "x-item-ref" => [
            "array" => ReservedName::BRANCHES,
            "key" => "name",
          ],
        ],
        ReservedName::BRANCHES => [
          "type" => "array",
          "items" => [
            "type" => "object",
            "title" => "Branch",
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
          "default" => [
            [
              "name" => "Default",
              "value" => "default",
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
