<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer_test\Plugin\AiApiExplorer;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use Drupal\ai_api_explorer\Attribute\AiApiExplorer;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * An explorer that throws, to test that the list of explorers still shows it.
 *
 * The ai_api_explorer_test.broken_explorer state says where it throws:
 * 'access' in its access check, 'label' when its label is read, and any
 * other non-empty value, like TRUE or the integer 1 that a drush state
 * command stores, while it is created.
 */
#[AiApiExplorer(
  id: 'broken_test_explorer',
  title: new TranslatableMarkup('Broken test Explorer'),
  description: new TranslatableMarkup('Throws on purpose. Only for tests.'),
)]
final class BrokenExplorer extends AiApiExplorerPluginBase {

  /**
   * Where the explorer throws, from the state.
   */
  private mixed $brokenAt = NULL;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $broken_at = $container->get('state')->get('ai_api_explorer_test.broken_explorer');
    if ($broken_at && !in_array($broken_at, ['access', 'label'], TRUE)) {
      throw new \RuntimeException('The broken test explorer misses a service.');
    }
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->brokenAt = $broken_at;
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function hasAccess(AccountInterface $account): bool {
    if ($this->brokenAt === 'access') {
      throw new \RuntimeException('The broken test explorer cannot check access.');
    }
    return parent::hasAccess($account);
  }

  /**
   * {@inheritdoc}
   */
  public function getLabel(): TranslatableMarkup {
    if ($this->brokenAt === 'label') {
      throw new \RuntimeException('The broken test explorer has no label.');
    }
    return parent::getLabel();
  }

  /**
   * {@inheritdoc}
   */
  public function isActive(): bool {
    return TRUE;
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

}
