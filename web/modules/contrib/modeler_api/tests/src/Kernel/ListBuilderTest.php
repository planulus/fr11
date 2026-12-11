<?php

declare(strict_types=1);

namespace Drupal\Tests\modeler_api\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\modeler_api\Entity\ListBuilder;
use Drupal\modeler_api_test\Entity\TestModel;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the model list shows the label and the version as plain text.
 *
 * Both values are entered by users. A label with markup must be shown as
 * the literal text, not rendered.
 */
#[Group('modeler_api')]
#[RunTestsInSeparateProcesses]
final class ListBuilderTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'modeler_api',
    'modeler_api_test',
  ];

  /**
   * Tests that markup in the label and the version is escaped.
   */
  public function testLabelAndVersionAreEscaped(): void {
    /** @var \Drupal\modeler_api\Plugin\ModelerApiModelOwner\ModelOwnerInterface $owner */
    $owner = $this->container
      ->get('plugin.manager.modeler_api.model_owner')
      ->createInstance('modeler_api_test');

    $model = TestModel::create(['id' => 'markup', 'label' => '<s>Struck</s> model']);
    $owner->setVersion($model, '<b>v1</b>');
    $model->save();

    $entity_type = $this->container->get('entity_type.manager')->getDefinition('modeler_api_test_model');
    $list_builder = ListBuilder::createInstance($this->container, $entity_type);
    $row = $list_builder->buildRow($model);

    $renderer = $this->container->get('renderer');
    $label = (string) $renderer->renderInIsolation($row['model']);
    $this->assertStringContainsString('&lt;s&gt;Struck&lt;/s&gt; model', $label);
    $this->assertStringNotContainsString('<s>', $label);

    $version = (string) $renderer->renderInIsolation($row['version']);
    $this->assertStringContainsString('&lt;b&gt;v1&lt;/b&gt;', $version);
    $this->assertStringNotContainsString('<b>', $version);
  }

}
