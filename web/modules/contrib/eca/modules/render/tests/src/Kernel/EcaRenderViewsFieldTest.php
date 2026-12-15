<?php

namespace Drupal\Tests\eca_render\Kernel;

use Drupal\Core\Render\RenderContext;
use Drupal\eca_render\Event\EcaRenderViewsFieldEvent;
use Drupal\eca_render\RenderEvents;
use Drupal\node\Entity\Node;
use Drupal\views\Entity\View;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests regarding the ECA Views field "eca_render".
 */
#[Group('eca')]
#[Group('eca_render')]
#[RunTestsInSeparateProcesses]
class EcaRenderViewsFieldTest extends RenderActionsTestBase {

  /**
   * Rows with entities Views could not load.
   *
   * Views leaves the entity of a row, or of one of its relationships, empty
   * when it cannot load it, e.g. when the entity got deleted after the view's
   * query ran. A row without an entity renders nothing and dispatches no
   * event; the event of a row only receives the loaded relationship entities.
   */
  public function testRowsWithUnloadedEntities(): void {
    $nodes = [];
    foreach (['first', 'second'] as $title) {
      $node = Node::create([
        'title' => $title,
        'type' => 'article',
        'status' => TRUE,
      ]);
      $node->save();
      $nodes[] = $node;
    }

    View::create([
      'id' => 'test_eca_render_field',
      'label' => 'Test ECA render field',
      'base_table' => 'node_field_data',
      'display' => [
        'default' => [
          'id' => 'default',
          'display_plugin' => 'default',
          'display_title' => 'Default',
          'position' => 0,
          'display_options' => [
            'fields' => [
              'eca_render' => [
                'id' => 'eca_render',
                'table' => 'views',
                'field' => 'eca_render',
                'plugin_id' => 'eca_render',
                'name' => 'test',
              ],
            ],
            'sorts' => [
              'nid' => [
                'id' => 'nid',
                'table' => 'node_field_data',
                'field' => 'nid',
                'order' => 'ASC',
              ],
            ],
          ],
        ],
      ],
    ])->save();

    $dispatched = [];
    $relationships = [];
    $this->eventDispatcher->addListener(RenderEvents::VIEWS_FIELD, function (EcaRenderViewsFieldEvent $event) use (&$dispatched, &$relationships) {
      $dispatched[] = (int) $event->getEntity()->id();
      $relationships[] = $event->getRelationshipEntities();
      $build = &$event->getRenderArray();
      $build['#markup'] = 'Rendered ' . $event->getEntity()->label();
    });

    $view = Views::getView('test_eca_render_field');
    $view->setDisplay('default');
    $view->execute();
    $this->assertCount(2, $view->result);
    $view->result[0]->_entity = NULL;
    $view->result[1]->_relationship_entities = ['missing' => NULL];

    $field = $view->field['eca_render'];
    $output = \Drupal::service('renderer')->executeInRenderContext(new RenderContext(), static fn () => array_map(
      static fn ($row) => (string) $field->render($row),
      $view->result,
    ));

    $this->assertSame(['', 'Rendered second'], $output);
    $this->assertSame([(int) $nodes[1]->id()], $dispatched);
    $this->assertSame([[]], $relationships);
  }

}
