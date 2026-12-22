<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Traits;

use Drupal\Core\Url;
use Drupal\ai_api_explorer\ExplorerUi;

/**
 * The page an explorer shows when no provider is set up.
 *
 * @internal
 *   Part of \Drupal\ai_api_explorer\AiApiExplorerPluginBase, split out
 *   for readability. Explorers extend that class instead of using this
 *   trait.
 */
trait ExplorerSetupPageTrait {

  /**
   * Returns another explorer that covers part of the need, if any.
   *
   * Shown on the set up page when this explorer has no provider.
   *
   * @return array|null
   *   An array with the explorer plugin ID and a text, or NULL.
   */
  protected function getSetupAlternative(): ?array {
    return NULL;
  }

  /**
   * Builds the page shown instead of the form when no provider is set up.
   *
   * @param array $form
   *   The form.
   * @param \Throwable|null $error
   *   The error a provider threw while checking, if any.
   *
   * @return array
   *   The form with the explanation instead of the inputs.
   */
  public function buildSetupNeeded(array $form, ?\Throwable $error = NULL): array {
    $form['#theme'] = 'ai_api_explorer_setup';
    $form['#attached']['library'][] = 'ai_api_explorer/explorer_ui';
    $operations = [];
    $supporting = [];
    $installed = [];
    foreach ($this->getOperationTypes() as $operation_type) {
      $definition = $this->providerManager->getOperationType($operation_type);
      $operations[] = $definition['label'] ?? $operation_type;
      try {
        foreach ($this->providerManager->getProvidersForOperationType($operation_type, FALSE) as $id => $provider) {
          $supporting[$id] = (string) ($provider['label'] ?? $id);
        }
      }
      catch (\Throwable $exception) {
        $error ??= $exception;
      }
    }
    foreach ($this->providerManager->getDefinitions() as $id => $provider) {
      $installed[$id] = (string) ($provider['label'] ?? $id);
    }
    $form['#aie_description'] = $this->getDescription();
    if ($error) {
      $form['#aie_notice'] = ExplorerUi::notice($this->t('A provider failed while checking'), $error->getMessage(), 'error');
    }
    if (!$operations) {
      // The explorer declares no operation type, so what it lacks is not an
      // AI provider: the Vector DB explorer, for example, needs a search
      // index. Provider steps would point the wrong way.
      $form['#aie_title'] = $this->t('@explorer is not available on this site', ['@explorer' => $this->label()]);
      $form['#aie_status'] = $this->t('This explorer does not run on an AI provider, so it needs something else that this site does not have yet.');
      $form['#aie_steps'] = [];
      return $this->addSetupAlternative($form);
    }
    $operation = implode(', ', $operations);

    $form['#aie_title'] = $this->t('Set up a provider for @operation', ['@operation' => $operation]);
    if ($supporting) {
      $form['#aie_status'] = $this->formatPlural(count($supporting), '@providers can do @operation but is not set up yet.', '@providers can do @operation but are not set up yet.', [
        '@providers' => implode(', ', $supporting),
        '@operation' => $operation,
      ]);
    }
    elseif ($installed) {
      $form['#aie_status'] = $this->formatPlural(count($installed), 'The installed provider, @providers, does not offer @operation.', 'None of the @count installed providers offer @operation: @providers.', [
        '@providers' => implode(', ', $installed),
        '@operation' => $operation,
      ]);
    }
    else {
      $form['#aie_status'] = $this->t('No AI provider is installed yet.');
    }
    $settings_url = Url::fromRoute('ai.settings_form');
    $form['#aie_steps'] = [
      [
        'title' => $this->t('Find a provider that offers @operation', ['@operation' => $operation]),
        'text' => $this->t('The provider list shows which provider supports which operation.'),
        'link' => [
          '#type' => 'link',
          '#title' => $this->t('See the providers'),
          '#url' => Url::fromUri('https://project.pages.drupalcode.org/ai/latest/providers/matris/'),
        ],
      ],
      [
        'title' => $this->t('Install it and add its API key'),
        'text' => $supporting ? $this->t('Set up @providers on the providers page.', ['@providers' => implode(', ', $supporting)]) : $this->t('Install the provider module, then add its key on the providers page.'),
        'link' => [
          '#type' => 'link',
          '#title' => $this->t('Open the providers'),
          '#url' => Url::fromRoute('ai.admin_providers'),
          '#access' => Url::fromRoute('ai.admin_providers')->access(),
        ],
      ],
      [
        'title' => $this->t('Choose a default model'),
        'text' => $this->t('Explorers start with the default model of each operation.'),
        'link' => [
          '#type' => 'link',
          '#title' => $this->t('Open the AI settings'),
          '#url' => $settings_url,
          '#access' => $settings_url->access(),
        ],
      ],
    ];
    return $this->addSetupAlternative($form);
  }

  /**
   * Adds the other explorer the setup page points to, if there is one.
   *
   * @param array $form
   *   The setup page.
   *
   * @return array
   *   The setup page with the alternative.
   */
  protected function addSetupAlternative(array $form): array {
    if ($alternative = $this->getSetupAlternative()) {
      $form['#aie_alternative'] = [
        'text' => $alternative['text'],
        'link' => [
          '#type' => 'link',
          '#title' => $alternative['link_text'] ?? $this->t('Open it'),
          '#url' => Url::fromRoute('ai_api_explorer.form.' . $alternative['explorer']),
        ],
      ];
    }
    return $form;
  }

}
