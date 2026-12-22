<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer_test\Plugin\AiProvider;

use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\Attribute\AiProvider;
use Drupal\ai\Base\AiProviderClientBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A provider for moderation that throws while checking if it is usable.
 *
 * It only throws when the ai_api_explorer_test.broken state is TRUE, to
 * test that one broken provider does not take the explorers down. The
 * ai_api_explorer_test.broken_message state replaces the message, so tests
 * can check that it is shown as text.
 */
#[AiProvider(
  id: 'ai_api_explorer_test_broken',
  label: new TranslatableMarkup('Broken test provider'),
)]
final class BrokenProvider extends AiProviderClientBase {

  /**
   * The state service.
   */
  protected StateInterface $state;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->state = $container->get('state');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function getConfig(): ImmutableConfig {
    return $this->configFactory->get('system.site');
  }

  /**
   * {@inheritdoc}
   */
  public function getApiDefinition(): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function getModelSettings(string $model_id, array $generalConfig = []): array {
    return $generalConfig;
  }

  /**
   * {@inheritdoc}
   */
  public function getConfiguredModels(?string $operation_type = NULL, array $capabilities = []): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function isUsable(?string $operation_type = NULL, array $capabilities = []): bool {
    if ($this->state->get('ai_api_explorer_test.broken', FALSE)) {
      throw new \RuntimeException($this->state->get('ai_api_explorer_test.broken_message', 'The broken test provider cannot reach its API.'));
    }
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedOperationTypes(): array {
    return ['moderation'];
  }

  /**
   * {@inheritdoc}
   */
  public function setAuthentication(mixed $authentication): void {
  }

}
