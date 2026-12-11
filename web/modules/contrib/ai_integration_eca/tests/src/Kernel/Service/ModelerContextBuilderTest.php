<?php

namespace Drupal\Tests\ai_integration_eca\Kernel\Service;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\KernelTests\KernelTestBase;
use Drupal\ai_integration_eca\Service\ModelerContextBuilder;
use Drupal\ai_integration_eca\Service\ModelerContextBuilderInterface;

/**
 * Kernel tests for the "ai_integration_eca.modeler_context_builder" service.
 *
 * @group ai
 */
#[Group('ai')]
#[RunTestsInSeparateProcesses]
class ModelerContextBuilderTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ai',
    'ai_integration_eca',
    'eca',
    'file',
    'key',
    'modeler_api',
    'system',
    'user',
  ];

  /**
   * The context builder under test.
   *
   * @var \Drupal\ai_integration_eca\Service\ModelerContextBuilderInterface|null
   */
  protected ?ModelerContextBuilderInterface $builder;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->builder = \Drupal::service('ai_integration_eca.modeler_context_builder');
  }

  /**
   * Tests that an empty snapshot does not produce a fatal error.
   */
  public function testEmptySnapshot(): void {
    $context = $this->builder->build([]);

    $this->assertStringContainsString('Components: 0', $context);
    $this->assertStringContainsString('Connections: 0', $context);
  }

  /**
   * Tests that model metadata is rendered.
   */
  public function testModelMetadata(): void {
    $context = $this->builder->build([
      'model' => [
        'id' => 'send_notification',
        'version' => '1.0.0',
        'metadata' => [
          'label' => 'Send notification on publish',
          'documentation' => 'Notifies the editor team.',
          'tags' => ['notifications', 'content'],
        ],
      ],
    ]);

    $this->assertStringContainsString('Label: Send notification on publish', $context);
    $this->assertStringContainsString('Machine name: send_notification', $context);
    $this->assertStringContainsString('Version: 1.0.0', $context);
    $this->assertStringContainsString('Documentation: Notifies the editor team.', $context);
    $this->assertStringContainsString('Tags: notifications, content', $context);
  }

  /**
   * Tests that components, connections and terminology are rendered.
   */
  public function testGraphRendering(): void {
    $context = $this->builder->build($this->exampleSnapshot());

    // Structure.
    $this->assertStringContainsString('Components: 2', $context);
    $this->assertStringContainsString('Connections: 1', $context);
    $this->assertStringContainsString('[n1] (start) "Article is published"', $context);
    $this->assertStringContainsString('plugin: eca_content:update:node', $context);
    $this->assertStringContainsString('[n2] (element) "Send email"', $context);
    $this->assertStringContainsString('[n1] -> [n2]', $context);

    // Configuration.
    $this->assertStringContainsString('type: article', $context);
    $this->assertStringContainsString('to: [node:author:mail]', $context);

    // Terminology supplied by the model owner.
    $this->assertStringContainsString('start = "Event"', $context);
    $this->assertStringContainsString('element = "Action"', $context);
  }

  /**
   * Tests that the canvas position and runtime UI state are never sent.
   */
  public function testNoiseIsStripped(): void {
    $context = $this->builder->build($this->exampleSnapshot());

    $this->assertStringNotContainsString('position', $context);
    $this->assertStringNotContainsString('highlighted', $context);
    $this->assertStringNotContainsString('isLocked', $context);
    $this->assertStringNotContainsString('sourceHandleDisabled', $context);
    $this->assertStringNotContainsString('__isConditionNode', $context);
  }

  /**
   * Tests that credential-like configuration values are redacted.
   */
  public function testSensitiveValuesAreRedacted(): void {
    $context = $this->builder->build([
      'nodes' => [
        [
          'id' => 'n1',
          'data' => [
            'label' => 'Call service',
            'plugin' => 'eca_base:action_http_request',
            'componentType' => 4,
            'configuration' => [
              'url' => 'https://example.com',
              'api_key' => 'sk-do-not-leak-me',
              'password' => 'hunter2',
            ],
          ],
        ],
      ],
    ]);

    $this->assertStringContainsString('url: https://example.com', $context);
    $this->assertStringNotContainsString('sk-do-not-leak-me', $context);
    $this->assertStringNotContainsString('hunter2', $context);
    $this->assertStringContainsString('api_key: [redacted]', $context);
  }

  /**
   * Tests that every selected component is announced.
   */
  public function testSelectionIsAnnounced(): void {
    $snapshot = $this->exampleSnapshot();
    $snapshot['selection'] = [
      'nodeIds' => ['n1', 'n2'],
      'edgeIds' => [],
    ];

    $context = $this->builder->build($snapshot);

    $this->assertStringContainsString(
      "SELECTION\n"
      . 'The user has selected 2 components: [n1] "Article is published", '
      . '[n2] "Send email".' . "\n"
      . 'Focus the answer on the selection unless the question asks otherwise.',
      $context
    );
    $this->assertStringContainsString('type: article', $context);
    $this->assertStringContainsString('to: [node:author:mail]', $context);
  }

  /**
   * Tests that focused rendering keeps every selected node and its neighbors.
   */
  public function testMultipleSelectionsDetermineFocusedConfiguration(): void {
    $nodes = [];
    for ($i = 0; $i < 400; $i++) {
      $nodes[] = [
        'id' => 'n' . $i,
        'data' => [
          'label' => 'Component ' . $i,
          'plugin' => 'eca_base:action_set_field_value',
          'componentType' => 4,
          'configuration' => [
            'marker' => 'configuration-' . $i . '-' . str_repeat('x', 175),
          ],
        ],
      ];
    }
    $snapshot = [
      'nodes' => $nodes,
      'edges' => [
        ['id' => 'e1', 'source' => 'n9', 'target' => 'n10'],
        ['id' => 'e2', 'source' => 'n10', 'target' => 'n11'],
        ['id' => 'e3', 'source' => 'n19', 'target' => 'n20'],
        ['id' => 'e4', 'source' => 'n20', 'target' => 'n21'],
      ],
      'selection' => [
        'nodeIds' => ['n10', 'n20'],
        'edgeIds' => [],
      ],
    ];

    $context = $this->builder->build($snapshot);

    foreach ([9, 10, 11, 19, 20, 21] as $id) {
      $this->assertStringContainsString('marker: configuration-' . $id . '-', $context);
    }
    $this->assertStringNotContainsString('marker: configuration-30-', $context);
  }

  /**
   * Tests that an oversized model is degraded instead of being sent in full.
   */
  public function testOversizedModelIsDegraded(): void {
    $nodes = [];
    for ($i = 0; $i < 2000; $i++) {
      $nodes[] = [
        'id' => 'n' . $i,
        'data' => [
          'label' => 'Component ' . $i,
          'plugin' => 'eca_base:action_set_field_value',
          'componentType' => 4,
          'configuration' => [
            'field_name' => str_repeat('a', 150),
            'field_value' => str_repeat('b', 150),
          ],
        ],
      ];
    }

    $context = $this->builder->build(['nodes' => $nodes]);

    $this->assertLessThanOrEqual(
      ModelerContextBuilder::MAX_CONTEXT_CHARACTERS,
      mb_strlen($context)
    );
    // The structure survives even though the detail does not.
    $this->assertStringContainsString('Components: 2000', $context);
  }

  /**
   * Tests that an edge carrying a condition renders that condition.
   */
  public function testEdgeCondition(): void {
    $context = $this->builder->build([
      'nodes' => [
        ['id' => 'n1', 'data' => ['label' => 'A', 'componentType' => 1]],
        ['id' => 'n2', 'data' => ['label' => 'B', 'componentType' => 4]],
      ],
      'edges' => [
        [
          'id' => 'e1',
          'source' => 'n1',
          'target' => 'n2',
          'data' => [
            'condition' => 'eca_scalar_comparison',
            'conditionLabel' => 'Status is published',
            'conditionConfiguration' => ['left' => '[node:status]', 'right' => '1'],
          ],
        ],
      ],
    ]);

    $this->assertStringContainsString('[n1] -> [n2]', $context);
    $this->assertStringContainsString('Status is published', $context);
    $this->assertStringContainsString('eca_scalar_comparison', $context);
    $this->assertStringContainsString('left: [node:status]', $context);
  }

  /**
   * Provides a small but complete snapshot.
   *
   * @return array
   *   The snapshot.
   */
  protected function exampleSnapshot(): array {
    return [
      'model' => [
        'id' => 'send_notification',
        'metadata' => ['label' => 'Send notification on publish'],
      ],
      'componentLabels' => [
        'start' => 'Event',
        'element' => 'Action',
        'link' => 'Condition',
      ],
      'nodes' => [
        [
          'id' => 'n1',
          'position' => ['x' => 10, 'y' => 20],
          'data' => [
            'label' => 'Article is published',
            'plugin' => 'eca_content:update:node',
            'componentType' => 1,
            'configuration' => ['type' => 'article'],
            'isLocked' => TRUE,
            'highlighted' => FALSE,
            'sourceHandleDisabled' => FALSE,
            '__isConditionNode' => FALSE,
          ],
        ],
        [
          'id' => 'n2',
          'position' => ['x' => 200, 'y' => 20],
          'data' => [
            'label' => 'Send email',
            'plugin' => 'eca_base:action_send_email',
            'componentType' => 4,
            'configuration' => ['to' => '[node:author:mail]'],
          ],
        ],
      ],
      'edges' => [
        ['id' => 'e1', 'source' => 'n1', 'target' => 'n2'],
      ],
    ];
  }

}
