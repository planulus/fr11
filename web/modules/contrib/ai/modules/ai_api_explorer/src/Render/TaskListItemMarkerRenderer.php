<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Render;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;
use League\CommonMark\Extension\TaskList\TaskListItemMarker;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;

/**
 * Renders accessible, non-interactive task markers that survive XSS filtering.
 */
final class TaskListItemMarkerRenderer implements NodeRendererInterface {

  use StringTranslationTrait;

  public function __construct(TranslationInterface $translation) {
    $this->setStringTranslation($translation);
  }

  /**
   * {@inheritdoc}
   */
  public function render(Node $node, ChildNodeRendererInterface $childRenderer): \Stringable {
    TaskListItemMarker::assertInstanceOf($node);
    return new HtmlElement('span', [
      'class' => 'aie-chat__task-marker',
      'role' => 'img',
      'aria-label' => (string) ($node->isChecked() ? $this->t('Completed task') : $this->t('Incomplete task')),
    ], $node->isChecked() ? '☑' : '☐');
  }

}
