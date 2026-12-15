<?php

declare(strict_types=1);

namespace Drupal\flowdrop_memory\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\flowdrop_memory\Service\MemoryManager;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\TaggedContainerInterface;

/**
 * Settings form for FlowDrop Memory backend configuration.
 *
 * Allows administrators to configure backend-specific options such as the
 * cache bin used by the cached backend. The backend itself is selected
 * per node type when configuring a workflow node.
 *
 * @internal
 */
final class MemorySettingsForm extends ConfigFormBase {

  /**
   * Available cache bin names, keyed by name.
   *
   * @var array<string, string>
   */
  protected array $cacheBinOptions;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $instance = parent::create($container);
    $instance->cacheBinOptions = $instance->buildCacheBinOptions($container);
    return $instance;
  }

  /**
   * Builds a select list of registered cache bins from the service container.
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   *
   * @return array<string, string>
   *   Cache bin names as both key and display value.
   */
  private function buildCacheBinOptions(ContainerInterface $container): array {
    $bins = [];
    if ($container instanceof TaggedContainerInterface) {
      foreach (array_keys($container->findTaggedServiceIds('cache.bin')) as $serviceId) {
        $bin = substr($serviceId, strlen('cache.'));
        $bins[$bin] = $bin;
      }
    }
    $bins['default'] = 'default';
    ksort($bins);
    return $bins;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<int, string>
   *   The editable configuration names.
   */
  protected function getEditableConfigNames(): array {
    return ['flowdrop_memory.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'flowdrop_memory_settings_form';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form array.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('flowdrop_memory.settings');

    $form['max_value_bytes'] = [
      '#type'          => 'number',
      '#title'         => $this->t('Maximum value size (bytes)'),
      '#description'   => $this->t('The largest serialized value any memory backend will accept, in bytes. A write exceeding this throws an exception instead of saving. Existing sites default to 1048576 (1 MiB). Raise it if workflows fail with "exceeds the maximum allowed size" — for example, a ReAct agent conversation buffer growing past the cap while processing a large document. Individual backends can be given their own limit below, which takes precedence over this value.'),
      '#min'           => 1,
      '#default_value' => $config->get('max_value_bytes') ?? MemoryManager::MAX_VALUE_BYTES,
      '#required'      => TRUE,
    ];

    $form['backend_config'] = [
      '#type'  => 'details',
      '#title' => $this->t('Backend Configuration'),
      '#open'  => TRUE,
      '#tree'  => TRUE,
    ];

    $form['backend_config']['cached'] = [
      '#type'  => 'fieldset',
      '#title' => $this->t('Cached Backend'),
    ];
    $form['backend_config']['cached']['cache_bin'] = [
      '#type'          => 'select',
      '#title'         => $this->t('Cache Bin'),
      '#description'   => $this->t('The Drupal cache bin used by the cached backend. Only registered cache bins are listed.'),
      '#options'       => $this->cacheBinOptions,
      '#default_value' => $config->get('backend_config.cached.cache_bin') ?? 'default',
    ];

    /** @var array<string, mixed> $complete_form */
    $complete_form = parent::buildForm($form, $form_state);
    return $complete_form;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @param-out array<mixed> $form
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $maxValueBytes = $form_state->getValue('max_value_bytes');

    $this->config('flowdrop_memory.settings')
      ->set('max_value_bytes', is_numeric($maxValueBytes) ? (int) $maxValueBytes : MemoryManager::MAX_VALUE_BYTES)
      ->set('backend_config.cached.cache_bin', $form_state->getValue(['backend_config', 'cached', 'cache_bin']))
      ->save();

    parent::submitForm($form, $form_state);
  }

}
