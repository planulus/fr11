<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\key\KeyRepositoryInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Manages the secrets workflows may reference as `${{ secrets.NAME }}`.
 *
 * Two jobs on one screen: allow which of the site's keys FlowDrop may resolve,
 * and register a new environment-backed secret without a detour through the
 * Key module's generic add form.
 *
 * Storage is never owned here. The "add" path creates a Key entity using the
 * *environment* provider, which records only the variable name — deliberately
 * the one provider that stores no secret material in Drupal at all. Key's own
 * default provider is `config`, which would write the value into a config
 * entity and straight back out through `drush config:export` into git, which
 * is the exposure secret references exist to remove. Hence no "paste the value
 * here" field: offering one would quietly rebuild the problem.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class SecretSettingsForm extends ConfigFormBase {

  /**
   * Key providers that keep no secret material inside Drupal.
   */
  private const SAFE_PROVIDERS = ['env', 'file'];

  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typed_config_manager,
    protected ModuleHandlerInterface $moduleHandler,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ?KeyRepositoryInterface $keyRepository,
  ) {
    parent::__construct($config_factory, $typed_config_manager);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('config.factory'),
      $container->get('config.typed'),
      $container->get('module_handler'),
      $container->get('entity_type.manager'),
      // Key is a soft dependency; NULL when the module is not installed.
      $container->get('key.repository', ContainerInterface::NULL_ON_INVALID_REFERENCE),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'flowdrop_runtime_secret_settings';
  }

  /**
   * {@inheritdoc}
   *
   * @return array<int, string>
   *   The editable config names.
   */
  protected function getEditableConfigNames(): array {
    return ['flowdrop_runtime.settings'];
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form structure.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The built form.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['intro'] = [
      '#markup' => '<p>' . $this->t('Workflow authors reference a secret in node configuration as <code>${{ secrets.NAME }}</code>. The reference is what gets stored in the workflow; the value is read only while a node runs.') . '</p>',
    ];

    if ($this->keyRepository === NULL) {
      $form['no_key'] = [
        '#markup' => '<p>' . $this->t('The <a href="https://www.drupal.org/project/key">Key</a> module is not installed, so no secrets can be resolved. Until it is, references are left in place as written and workflows run unchanged.') . '</p>',
      ];
      return $form;
    }

    $form['keys'] = $this->buildKeyTable();
    $form['add'] = $this->buildAddSecret();

    return self::stringKeyed(parent::buildForm($form, $form_state));
  }

  /**
   * Builds the allowlist table over every key defined on the site.
   *
   * @return array<string, mixed>
   *   The table render array.
   */
  private function buildKeyTable(): array {
    $allowed = $this->allowedKeys();
    $rows = [];

    foreach ($this->keyRepository?->getKeys() ?? [] as $key) {
      $id = (string) $key->id();
      // The stored plugin id, not the plugin: KeyProviderInterface exposes no
      // getPluginId(), and the raw property is what the entity persists.
      $provider = self::scalarString($key->get('key_provider'));
      $safe = in_array($provider, self::SAFE_PROVIDERS, TRUE);

      // Read the value only to learn whether it resolves — never to show it.
      $value = $key->getKeyValue();
      $resolves = is_string($value) && $value !== '';

      $rows[$id] = [
        'label' => [
          'data' => [
            '#type' => 'inline_template',
            '#template' => '<strong>{{ label }}</strong><br><small>{{ id }}</small>',
            '#context' => ['label' => $key->label(), 'id' => $id],
          ],
        ],
        'reference' => [
          'data' => [
            '#type' => 'inline_template',
            '#template' => '<code>${{ "{{" }} secrets.{{ id }} }}</code>',
            '#context' => ['id' => $id],
          ],
        ],
        'storage' => [
          'data' => $safe
            ? ['#plain_text' => $provider]
            : [
              '#type' => 'inline_template',
              '#template' => '<strong>{{ provider }}</strong><br><small>{{ warning }}</small>',
              '#context' => [
                'provider' => $provider,
                'warning' => $this->t('Stores the value inside Drupal, so it appears in configuration or database exports.'),
              ],
            ],
        ],
        'status' => [
          'data' => $resolves
            ? ['#plain_text' => (string) $this->t('Resolves')]
            : ['#markup' => '<strong>' . $this->t('Empty') . '</strong>'],
        ],
      ];
    }

    if ($rows === []) {
      return [
        '#type' => 'container',
        'empty' => [
          '#markup' => '<p>' . $this->t('No secrets are defined yet. Add one below, or create a key directly at <a href=":url">Keys</a>.', [
            ':url' => Url::fromRoute('entity.key.collection')->toString(),
          ]) . '</p>',
        ],
      ];
    }

    return [
      '#type' => 'tableselect',
      '#header' => [
        'label' => $this->t('Secret'),
        'reference' => $this->t('Reference'),
        'storage' => $this->t('Storage'),
        'status' => $this->t('Status'),
      ],
      '#options' => $rows,
      '#default_value' => array_fill_keys(array_intersect($allowed, array_keys($rows)), TRUE),
      '#title' => $this->t('Secrets FlowDrop may resolve'),
      '#description' => $this->t('Only checked secrets can be referenced from a workflow. A reference lets an author <em>use</em> a credential without being able to <em>read</em> it, so allow only what workflows actually need.'),
      '#empty' => $this->t('No secrets are defined yet.'),
    ];
  }

  /**
   * Builds the "add an environment secret" sub-form.
   *
   * @return array<string, mixed>
   *   The details render array.
   */
  private function buildAddSecret(): array {
    return [
      '#type' => 'details',
      '#title' => $this->t('Add an environment secret'),
      '#tree' => TRUE,
      'help' => [
        '#markup' => '<p>' . $this->t('Registers an existing environment variable as a secret and allows it in one step. Nothing about the value is stored in Drupal — only the variable name — so it never reaches a configuration or database export. Set the variable in your hosting environment first.') . '</p>',
      ],
      // Order matters: a machine_name element must be declared after the
      // source it derives from, or core throws while building the form.
      'label' => [
        '#type' => 'textfield',
        '#title' => $this->t('Label'),
        '#description' => $this->t('Shown in the table above.'),
      ],
      'id' => [
        '#type' => 'machine_name',
        '#title' => $this->t('Secret name'),
        '#description' => $this->t('Used in the reference, e.g. <code>${{ secrets.stripe_api_key }}</code>.'),
        '#required' => FALSE,
        '#default_value' => '',
        '#machine_name' => [
          'exists' => [$this, 'keyExists'],
          'source' => ['add', 'label'],
        ],
      ],
      'env_variable' => [
        '#type' => 'textfield',
        '#title' => $this->t('Environment variable'),
        '#description' => $this->t('The name of the variable holding the value, e.g. <code>STRIPE_API_KEY</code>.'),
      ],
    ];
  }

  /**
   * Machine-name existence callback.
   *
   * @param string $id
   *   The candidate key id.
   *
   * @return bool
   *   TRUE when a key of that id already exists.
   */
  public function keyExists(string $id): bool {
    return $this->entityTypeManager->getStorage('key')->load($id) !== NULL;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form structure.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @param-out array<array-key, mixed> $form
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);

    $add = $form_state->getValue('add');
    if (!is_array($add)) {
      return;
    }

    $id = trim(self::scalarString($add['id'] ?? ''));
    $variable = trim(self::scalarString($add['env_variable'] ?? ''));

    // The sub-form is optional as a whole, but half-filled is a mistake.
    if ($id === '' && $variable === '') {
      return;
    }
    if ($id === '') {
      $form_state->setErrorByName('add][id', $this->t('Enter a name for the new secret.'));
    }
    if ($variable === '') {
      $form_state->setErrorByName('add][env_variable', $this->t('Enter the environment variable holding the value.'));
    }
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form structure.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @param-out array<array-key, mixed> $form
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $allowed = $this->submittedAllowlist($form_state);

    $add = $form_state->getValue('add');
    if (is_array($add) && trim(self::scalarString($add['id'] ?? '')) !== '') {
      $id = trim(self::scalarString($add['id']));
      $variable = trim(self::scalarString($add['env_variable'] ?? ''));
      $this->createEnvironmentKey($id, trim(self::scalarString($add['label'] ?? '')) ?: $id, $variable);

      // A secret added here is meant to be used; allow it without a second
      // round trip through the table.
      $allowed[] = $id;
      $this->messenger()->addStatus($this->t('Added secret %name. Reference it as @ref.', [
        '%name' => $id,
        '@ref' => '${{ secrets.' . $id . ' }}',
      ]));

      // Flag a variable this process cannot see, but do not refuse it: cron
      // and queue workers run under a different environment than the web
      // request, so a variable set only for the CLI is a legitimate setup that
      // resolves correctly at execution time even though it looks absent here.
      if (getenv($variable) === FALSE) {
        $this->messenger()->addWarning($this->t('The environment variable %name is not set for the web process. If it is only set for CLI or queue workers this is fine; otherwise check the spelling.', [
          '%name' => $variable,
        ]));
      }
    }

    $this->config('flowdrop_runtime.settings')
      ->set('secrets.allowed_keys', array_values(array_unique($allowed)))
      ->save();

    parent::submitForm($form, $form_state);
  }

  /**
   * Reads the allowlist back off the submitted table.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return list<string>
   *   The checked key ids.
   */
  private function submittedAllowlist(FormStateInterface $form_state): array {
    $selected = $form_state->getValue('keys');
    if (!is_array($selected)) {
      return [];
    }

    return array_values(array_filter(
      array_map('strval', array_keys(array_filter($selected))),
      static fn(string $id): bool => $id !== '',
    ));
  }

  /**
   * Creates a Key entity backed by an environment variable.
   *
   * @param string $id
   *   The key id, which is also the reference name.
   * @param string $label
   *   The human-readable label.
   * @param string $variable
   *   The environment variable name.
   */
  private function createEnvironmentKey(string $id, string $label, string $variable): void {
    $this->entityTypeManager->getStorage('key')->create([
      'id' => $id,
      'label' => $label,
      'description' => (string) $this->t('Created by FlowDrop. Reads the @var environment variable.', ['@var' => $variable]),
      'key_type' => 'authentication',
      'key_provider' => 'env',
      'key_provider_settings' => ['env_variable' => $variable],
      'key_input' => 'none',
    ])->save();
  }

  /**
   * Currently allowed key ids.
   *
   * @return list<string>
   *   The allowed key ids.
   */
  private function allowedKeys(): array {
    $configured = $this->config('flowdrop_runtime.settings')->get('secrets.allowed_keys');
    return is_array($configured)
      ? array_values(array_filter($configured, 'is_string'))
      : [];
  }

  /**
   * Narrows a mixed value to a string, mirroring a plain (string) cast.
   *
   * @param mixed $value
   *   The raw value.
   *
   * @return string
   *   The narrowed value, or '' when the value is not castable.
   */
  private static function scalarString(mixed $value): string {
    return is_scalar($value) || $value instanceof \Stringable ? (string) $value : '';
  }

  /**
   * Re-keys an array with string keys.
   *
   * Form arrays are string-keyed by construction; this exists to state that
   * shape over the untyped array the parent form builder returns.
   *
   * @param array<mixed> $values
   *   The raw array.
   *
   * @return array<string, mixed>
   *   The same array, typed with string keys.
   */
  private static function stringKeyed(array $values): array {
    $result = [];
    foreach ($values as $key => $item) {
      $result[(string) $key] = $item;
    }
    return $result;
  }

}
