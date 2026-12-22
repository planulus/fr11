<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that explorers can declare $entityTypeManager the way they like.
 *
 * Contrib explorers, such as the ai_search 1.3 Vector DB explorer, declare the
 * property themselves. PHP stops loading a class that redeclares a typed
 * property of its parent with another type, so the base class must not
 * declare it.
 *
 * @group ai_api_explorer
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class ExplorerEntityTypeManagerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'file',
    'key',
    'ai',
    'ai_api_explorer',
    'ai_api_explorer_property_test',
  ];

  /**
   * Explorers that declare the property in their own way.
   *
   * @return array<string, array{string, bool}>
   *   The plugin ID, and whether the explorer sets the property.
   */
  public static function providerExplorers(): array {
    return [
      'promoted, non-nullable (ai_search 1.3)' => ['property_test_promoted', TRUE],
      'promoted, readonly' => ['property_test_readonly', TRUE],
      'nullable' => ['property_test_nullable', TRUE],
      'untyped' => ['property_test_untyped', TRUE],
      'not declared' => ['property_test_undeclared', FALSE],
    ];
  }

  /**
   * Tests that the explorer loads and gets the file storage.
   */
  #[DataProvider('providerExplorers')]
  public function testContribExplorer(string $plugin_id, bool $sets_property): void {
    $explorer = $this->container->get('plugin.manager.ai_api_explorer')->createInstance($plugin_id);
    $entity_type_manager = $this->container->get('entity_type.manager');
    if ($sets_property) {
      $property = new \ReflectionProperty($explorer, 'entityTypeManager');
      $this->assertSame($entity_type_manager, $property->getValue($explorer));
    }
    else {
      $this->assertFalse(property_exists($explorer, 'entityTypeManager'));
    }
    $this->assertSame('file', $explorer->baseFileStorage()->getEntityTypeId());
  }

  /**
   * Tests the explorers of this module that read entities.
   */
  public function testCoreExplorers(): void {
    $manager = $this->container->get('plugin.manager.ai_api_explorer');
    $entity_type_manager = $this->container->get('entity_type.manager');
    $uses_property = [
      'decision_generator',
      'image_classification_generator',
      'text_to_image_generator',
      'text_to_speech_generator',
      'tools_explorer',
    ];
    $checked = [];
    foreach ($manager->getDefinitions() as $plugin_id => $definition) {
      if ($definition['provider'] !== 'ai_api_explorer') {
        continue;
      }
      $explorer = $manager->createInstance($plugin_id);
      $this->assertInstanceOf(AiApiExplorerPluginBase::class, $explorer);
      $storage = (new \ReflectionMethod($explorer, 'fileStorage'))->invoke($explorer);
      $this->assertSame('file', $storage->getEntityTypeId(), $plugin_id);
      if (in_array($plugin_id, $uses_property, TRUE)) {
        $property = new \ReflectionProperty($explorer, 'entityTypeManager');
        $this->assertSame($entity_type_manager, $property->getValue($explorer), $plugin_id);
        $checked[] = $plugin_id;
      }
    }
    sort($checked);
    $this->assertSame($uses_property, $checked);
  }

}
