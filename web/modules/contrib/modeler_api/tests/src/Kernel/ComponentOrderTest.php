<?php

declare(strict_types=1);

namespace Drupal\Tests\modeler_api\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\modeler_api\Api;
use Drupal\modeler_api\Plugin\ModelerApiModelOwner\ModelOwnerInterface;
use Drupal\modeler_api_test\Entity\TestModel;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the order in which a saved model keeps its components.
 *
 * A modeler may return the components of a model in any order, for example in
 * the order of its layout. Saving a model must not reorder the components the
 * model already stores, otherwise an unchanged model produces a config diff on
 * every save.
 */
#[Group('modeler_api')]
#[RunTestsInSeparateProcesses]
class ComponentOrderTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'modeler_api',
    'modeler_api_test',
  ];

  /**
   * The modeler API service.
   */
  private Api $api;

  /**
   * The model owner.
   */
  private ModelOwnerInterface $owner;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    /** @var \Drupal\modeler_api\Api $api */
    $api = $this->container->get('modeler_api.service');
    $this->api = $api;
    /** @var \Drupal\modeler_api\Plugin\ModelerApiModelOwner\ModelOwnerInterface $owner */
    $owner = $this->container
      ->get('plugin.manager.modeler_api.model_owner')
      ->createInstance('modeler_api_test');
    $this->owner = $owner;
  }

  /**
   * Tests that stored components keep their order and new ones follow.
   *
   * The same ID is used for an element and a link, so that the order is only
   * right if components are told apart by their type as well.
   */
  public function testStoredComponentOrderIsKept(): void {
    $this->saveModel([
      $this->component('event', Api::COMPONENT_TYPE_START),
      $this->component('first', Api::COMPONENT_TYPE_ELEMENT),
      $this->component('shared', Api::COMPONENT_TYPE_ELEMENT),
      $this->component('shared', Api::COMPONENT_TYPE_LINK),
      $this->component('last', Api::COMPONENT_TYPE_ELEMENT),
    ], TRUE);

    $model = $this->saveModel([
      $this->component('last', Api::COMPONENT_TYPE_ELEMENT),
      $this->component('added', Api::COMPONENT_TYPE_ELEMENT),
      $this->component('shared', Api::COMPONENT_TYPE_LINK),
      $this->component('first', Api::COMPONENT_TYPE_ELEMENT),
      $this->component('shared', Api::COMPONENT_TYPE_ELEMENT),
      $this->component('event', Api::COMPONENT_TYPE_START),
      $this->component('also_added', Api::COMPONENT_TYPE_LINK),
    ], FALSE);

    $this->assertSame([
      $this->component('event', Api::COMPONENT_TYPE_START),
      $this->component('first', Api::COMPONENT_TYPE_ELEMENT),
      $this->component('shared', Api::COMPONENT_TYPE_ELEMENT),
      $this->component('shared', Api::COMPONENT_TYPE_LINK),
      $this->component('last', Api::COMPONENT_TYPE_ELEMENT),
      $this->component('added', Api::COMPONENT_TYPE_ELEMENT),
      $this->component('also_added', Api::COMPONENT_TYPE_LINK),
    ], $model->get('components'));
  }

  /**
   * Tests that stored swimlanes keep their order and their component order.
   */
  public function testStoredSwimlaneOrderIsKept(): void {
    $this->saveModel([
      $this->component('lane_a', Api::COMPONENT_TYPE_SWIMLANE, 'lane_a'),
      $this->component('lane_b', Api::COMPONENT_TYPE_SWIMLANE, 'lane_b'),
      $this->component('a1', Api::COMPONENT_TYPE_ELEMENT, 'lane_a'),
      $this->component('b1', Api::COMPONENT_TYPE_ELEMENT, 'lane_b'),
      $this->component('a2', Api::COMPONENT_TYPE_ELEMENT, 'lane_a'),
    ], TRUE);

    $model = $this->saveModel([
      $this->component('b1', Api::COMPONENT_TYPE_ELEMENT, 'lane_b'),
      $this->component('lane_b', Api::COMPONENT_TYPE_SWIMLANE, 'lane_b'),
      $this->component('a2', Api::COMPONENT_TYPE_ELEMENT, 'lane_a'),
      $this->component('lane_a', Api::COMPONENT_TYPE_SWIMLANE, 'lane_a'),
      $this->component('a1', Api::COMPONENT_TYPE_ELEMENT, 'lane_a'),
    ], FALSE);

    $this->assertSame([
      'lane_a' => [
        'name' => 'lane_a',
        'components' => ['a1', 'a2'],
      ],
      'lane_b' => [
        'name' => 'lane_b',
        'components' => ['b1'],
      ],
    ], $this->owner->getSwimlanes($model));
  }

  /**
   * Builds the data of a component, as the test modeler reads it.
   *
   * @param string $id
   *   The component ID.
   * @param int $type
   *   The component type.
   * @param string|null $parent
   *   The ID of the swimlane the component belongs to, if any.
   *
   * @return array{id: string, type: int, parent?: string}
   *   The component data.
   */
  private function component(string $id, int $type, ?string $parent = NULL): array {
    $component = ['id' => $id, 'type' => $type];
    if ($parent !== NULL) {
      $component['parent'] = $parent;
    }
    return $component;
  }

  /**
   * Saves the model the way the modeler API controller does.
   *
   * @param array<int, array{id: string, type: int, parent?: string}> $components
   *   The components, in the order the modeler returns them.
   * @param bool $isNew
   *   Whether the model is new.
   *
   * @return \Drupal\modeler_api_test\Entity\TestModel
   *   The model, reloaded from storage.
   */
  private function saveModel(array $components, bool $isNew): TestModel {
    $data = json_encode([
      'id' => 'order',
      'label' => 'Order',
      'components' => $components,
    ], JSON_THROW_ON_ERROR);
    $model = $this->api->prepareModelFromData($data, 'modeler_api_test', 'modeler_api_test', $isNew);
    $this->assertInstanceOf(TestModel::class, $model, implode("\n", $this->api->getErrors()));
    $model->save();

    $reloaded = $this->container
      ->get('entity_type.manager')
      ->getStorage('modeler_api_test_model')
      ->loadUnchanged('order');
    $this->assertInstanceOf(TestModel::class, $reloaded);
    return $reloaded;
  }

}
