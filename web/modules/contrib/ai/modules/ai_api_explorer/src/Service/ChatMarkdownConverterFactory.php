<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Service;

use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\ai\Service\CommonMarkConverterFactoryInterface;
use Drupal\ai_api_explorer\Render\TaskListItemMarkerRenderer;
use League\CommonMark\CommonMarkConverter;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\Extension\TaskList\TaskListExtension;
use League\CommonMark\Extension\TaskList\TaskListItemMarker;

/**
 * Creates a Markdown converter for Chat Explorer answers.
 */
final class ChatMarkdownConverterFactory {

  public function __construct(
    private readonly CommonMarkConverterFactoryInterface $converterFactory,
    private readonly TranslationInterface $translation,
  ) {}

  /**
   * Adds common model formatting without changing the shared converter.
   */
  public function create(): CommonMarkConverter {
    $converter = $this->converterFactory->fromOptions();
    $environment = $converter->getEnvironment();
    $environment->addExtension(new TableExtension());
    $environment->addExtension(new StrikethroughExtension());
    $environment->addExtension(new TaskListExtension());
    // The default task renderer produces inputs, which the XSS filter removes.
    $environment->addRenderer(TaskListItemMarker::class, new TaskListItemMarkerRenderer($this->translation), 10);
    return $converter;
  }

}
