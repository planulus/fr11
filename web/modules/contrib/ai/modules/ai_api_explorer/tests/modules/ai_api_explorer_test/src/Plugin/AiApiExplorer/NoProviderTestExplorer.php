<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer_test\Plugin\AiApiExplorer;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use Drupal\ai_api_explorer\Attribute\AiApiExplorer;

/**
 * An explorer that needs something other than an AI provider.
 *
 * Like the Vector DB explorer, it declares no operation type, and it is never
 * active, so its page explains that without pointing at providers.
 */
#[AiApiExplorer(
  id: 'no_provider_test',
  title: new TranslatableMarkup('No provider test'),
  description: new TranslatableMarkup('Needs a search index, not a provider.'),
)]
final class NoProviderTestExplorer extends AiApiExplorerPluginBase {

  /**
   * {@inheritdoc}
   */
  public function isActive(): bool {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getResponse(array &$form, FormStateInterface $form_state): array {
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getCodeExampleTemplate(): array {
    return [];
  }

}
