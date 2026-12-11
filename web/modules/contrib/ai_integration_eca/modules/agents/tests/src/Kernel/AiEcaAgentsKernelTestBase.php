<?php

namespace Drupal\Tests\ai_integration_eca_agents\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\node\Traits\ContentTypeCreationTrait;

/**
 * Base class for Kernel-tests regarding AI ECA Agents.
 */
abstract class AiEcaAgentsKernelTestBase extends KernelTestBase {

  use ContentTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ai',
    'ai_agents',
    'ai_integration_eca',
    'ai_integration_eca_agents',
    'eca',
    'eca_base',
    'eca_content',
    'eca_test_model_cross_ref',
    'eca_ui',
    'eca_user',
    'field',
    'filter',
    'modeler_api',
    'node',
    'text',
    'user',
    'serialization',
    'schemata',
    'schemata_json_schema',
    'system',
  ];

  /**
   * Generate different sets of data payloads.
   *
   * Keep plugin configuration values in the payload fixtures free of a colon
   * followed by a space, e.g. write "New Article - [page_title]" rather than
   * "New Article: [page_title]". Saving an ECA model runs
   * DependencyCalculation::addDependenciesFromFields(), which scans every
   * config value for a token pattern; a value whose colon is not immediately
   * followed by a token name matches nothing and is handed to
   * EntityTypeManager::hasDefinition() as if it were an entity type ID. Since
   * Drupal 11.4 that method throws "Bundle entity types are not supported
   * directly." for any ID containing a colon, instead of returning FALSE.
   *
   * This is an ECA bug rather than a constraint of this module, and it is
   * unreported as of ECA 3.1.4 (the closest issue, #3590359, fixes a different
   * LogicException in the same file and does not touch this code path). The
   * restriction here only keeps CI green until ECA is fixed.
   *
   * @return \Generator
   *   Returns a collection of data payloads.
   */
  public static function payloadProvider(): \Generator {
    yield [
      Json::decode(file_get_contents(sprintf('%s/../../assets/from_payload_0.json', __DIR__))),
      [
        'events' => 1,
        'conditions' => 0,
        'actions' => 5,
        'third-party:label' => 'Create Article on Page Publish',
      ],
    ];

    yield [
      Json::decode(file_get_contents(sprintf('%s/../../assets/from_payload_1.json', __DIR__))),
      [],
      NULL,
      'model_id: This value should not be null',
    ];

    yield [
      Json::decode(file_get_contents(sprintf('%s/../../assets/from_payload_2.json', __DIR__))),
      [],
      NULL,
      'events: This value should not be null',
    ];

    yield [
      Json::decode(file_get_contents(sprintf('%s/../../assets/from_payload_3.json', __DIR__))),
      [
        'events' => 1,
        'conditions' => 1,
        'gateways' => 1,
        'actions' => 3,
        'third-party:label' => 'Create Article on New Page',
      ],
    ];

    yield [
      Json::decode(file_get_contents(sprintf('%s/../../assets/from_payload_3.json', __DIR__))),
      [
        'events' => 1,
        'conditions' => 1,
        'gateways' => 1,
        'actions' => 3,
        'third-party:label' => 'Create Article on New Page',
        'third-party:version' => 'v1',
      ],
      'eca_test_0001',
    ];

    yield [
      Json::decode(file_get_contents(sprintf('%s/../../assets/from_payload_4.json', __DIR__))),
      [],
      NULL,
      "Invalid successor ID 'condition_check_title' for Event 'event_page_published'. Must reference a gateway or action.",
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // The agents submodule requires ECA 3, which in turn requires Drupal 11.3
    // and the Modeler API. On a previous major job the resolved dependency set
    // only offers ECA 2, where none of this is installable.
    if (!class_exists('Drupal\eca_ui\Plugin\ModelerApiModelOwner\Eca')) {
      $this->markTestSkipped('The ECA agents require ECA 3.');
    }

    parent::setUp();

    $this->installEntitySchema('eca');
    $this->installEntitySchema('node');
    $this->installEntitySchema('user');

    $this->installConfig(static::$modules);

    // Create the Page content type with a standard body field.
    $this->createContentType(['type' => 'page', 'name' => 'Page']);

    // Create the Article content type with a standard body field.
    $this->createContentType(['type' => 'article', 'name' => 'Article']);
  }

}
