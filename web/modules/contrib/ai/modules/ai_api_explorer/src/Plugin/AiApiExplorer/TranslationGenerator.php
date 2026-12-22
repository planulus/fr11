<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Plugin\AiApiExplorer;

use Drupal\Component\Utility\Html;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Language\LanguageManager;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\OperationType\TranslateText\TranslateTextInput;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use Drupal\ai_api_explorer\Attribute\AiApiExplorer;
use Drupal\ai_api_explorer\CodeExample\CodeExample;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\ExplorerUi;

/**
 * Translates text into one language per run.
 */
#[AiApiExplorer(
  id: 'translation_generator',
  title: new TranslatableMarkup('Translate Text Explorer'),
  description: new TranslatableMarkup('Translate text from one language to another.'),
  operation_types: ['translate_text'],
)]
final class TranslationGenerator extends AiApiExplorerPluginBase {

  /**
   * The ID of the results region.
   */
  private const RESULTS = 'translate-results';

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form = $this->buildLayout($form, self::RESULTS);
    $defaults = $this->getEditedRunInput($form_state);
    $query = $this->getRequest()->query;

    $form['setup']['text'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Text'),
      '#placeholder' => $this->t('Type or paste the text to translate.'),
      '#default_value' => $defaults['text'] ?? (string) $query->get('input', ''),
      '#rows' => 5,
      '#required' => TRUE,
    ];

    $languages = $this->languageOptions();
    $form['setup']['languages'] = ExplorerUi::sectionTitle($this->t('Languages'));
    $form['setup']['source'] = [
      '#type' => 'select',
      '#title' => $this->t('From'),
      '#options' => ['' => $this->t('Detect automatically')] + $languages,
      '#default_value' => $defaults['source'] ?? '',
      '#description' => $this->t('Leave it on detect and the provider tells you which language it found.'),
    ];
    $form['setup']['target'] = [
      '#type' => 'select',
      '#title' => $this->t('To'),
      '#options' => $languages,
      '#default_value' => $defaults['target'] ?? 'de',
      '#required' => TRUE,
    ];
    $form['setup']['swap'] = [
      '#type' => 'html_tag',
      '#tag' => 'button',
      '#value' => ExplorerUi::icon('swap', 16),
      '#attributes' => [
        'type' => 'button',
        'class' => ['aie-btn', 'aie-btn--sm', 'aie-translate__swap'],
        'data-aie-translate-swap' => '',
        'aria-label' => (string) $this->t('Swap languages'),
        'title' => (string) $this->t('Swap languages'),
      ],
    ];
    $form['setup']['provider'] = $this->providerElement('translate_text', $defaults['provider'] ?? NULL);
    $form['setup']['actions']['run'] = $this->runButton($this->t('Translate'), self::RESULTS, $this->t('Translating'));
    // The layout attaches the library named after the plugin ID, which would
    // be explorer.translation: this explorer's library is explorer.translate.
    $form['#attached']['library'][] = 'ai_api_explorer/explorer.translate';

    $form['results'] = $this->buildRunResults($form['results'], $form_state, $this->t('Translations show up here, newest first.'));
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    parent::submitForm($form, $form_state);
    if (!$this->isRunRequest($form_state)) {
      return;
    }
    $text = (string) $form_state->getValue('text');
    $source = (string) $form_state->getValue('source');
    $target = (string) $form_state->getValue('target');
    $provider_value = (array) $form_state->getValue('provider');

    $this->executeRun($form_state, [
      'label' => $text,
      'input' => [
        'text' => $text,
        'source' => $source,
        'target' => $target,
        'provider' => $provider_value,
      ],
    ], function (ExplorerRunInterface $run) use ($text, $source, $target, $provider_value): array {
      [$provider, $provider_id, $model_id] = $this->createProviderFromValue($provider_value, 'translate_text');
      $run->set('provider', $provider_id);
      $run->set('model', $model_id);
      $output = $provider->translateText(new TranslateTextInput($text, $source !== '' ? $source : NULL, $target), $model_id, ['ai_api_explorer']);
      $translation = $output->getNormalized();
      if (trim($translation) === '') {
        // The run card shows this message to the user, so it is translated.
        $message = (string) $this->t('The provider returned no translation.');
        throw new \RuntimeException($message);
      }
      $metadata = $output->getMetadata();
      return [
        'provider' => $provider_id,
        'model' => $model_id,
        'output' => [
          'text' => $translation,
          'detected' => is_array($metadata) ? self::detectedLanguage($metadata['detected_source_language'] ?? NULL) : '',
        ],
      ];
    });
  }

  /**
   * Reads the detected source language from the provider's metadata.
   *
   * Providers return a code, a list of codes, or an array with the code and
   * how sure they are.
   *
   * @param mixed $value
   *   The detected_source_language metadata.
   *
   * @return string
   *   The language code, or an empty string when there is none.
   */
  public static function detectedLanguage(mixed $value): string {
    if (is_array($value)) {
      $value = $value['language'] ?? $value['code'] ?? reset($value);
      return is_array($value) ? '' : self::detectedLanguage($value);
    }
    return is_scalar($value) || $value instanceof \Stringable ? trim((string) $value) : '';
  }

  /**
   * {@inheritdoc}
   */
  public function getResponse(array &$form, FormStateInterface $form_state): array {
    return $this->resultsResponse($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  protected function runTitle(ExplorerRunInterface $run): string|TranslatableMarkup|array|null {
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  protected function runBadge(ExplorerRunInterface $run): string|TranslatableMarkup|null {
    $input = $run->getInput();
    $output = $run->getOutput();
    $target = $this->languageName((string) ($input['target'] ?? ''));
    if (($input['source'] ?? '') !== '') {
      return $this->t('@source → @target', [
        '@source' => $this->languageName($input['source']),
        '@target' => $target,
      ]);
    }
    if (!empty($output['detected'])) {
      return $this->t('Detected @source → @target', [
        '@source' => $this->languageName($output['detected']),
        '@target' => $target,
      ]);
    }
    return $this->t('Detect → @target', ['@target' => $target]);
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunOutput(ExplorerRunInterface $run): array {
    $input = $run->getInput();
    $output = $run->getOutput();
    $target = (string) ($input['target'] ?? '');
    $source = (string) ($input['source'] ?? '');
    // A language that was picked gives the direction, which is more precise
    // than the first character of the text: an Arabic translation can start
    // with a Latin name. A language the provider detected does not, since a
    // wrong guess would turn a text the wrong way round.
    $quote = ['class' => ['aie-quote']];
    $translation = ['class' => ['aie-output'], 'lang' => $target];
    $source_direction = $source !== '' ? ExplorerUi::languageDirection($source) : NULL;
    if ($source_direction !== NULL) {
      $quote['lang'] = $source;
      $quote['dir'] = $source_direction;
    }
    $target_direction = ExplorerUi::languageDirection($target);
    if ($target_direction !== NULL) {
      $translation['dir'] = $target_direction;
    }
    return [
      'source' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => Html::escape((string) ($input['text'] ?? '')),
        '#attributes' => $quote,
      ],
      'translation' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-box', 'aie-translate__out']],
        'head' => [
          '#type' => 'container',
          '#attributes' => ['class' => ['aie-translate__head']],
          'code' => [
            '#type' => 'html_tag',
            '#tag' => 'span',
            '#value' => Html::escape($target),
            '#attributes' => ['class' => ['aie-translate__lang']],
          ],
          'name' => [
            '#type' => 'html_tag',
            '#tag' => 'span',
            '#value' => Html::escape($this->languageName($target)),
            '#attributes' => ['class' => ['aie-translate__name']],
          ],
          'copy' => ExplorerUi::copyButton($this->t('Copy the translation'), NULL, (string) ($output['text'] ?? '')),
        ],
        'text' => [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => Html::escape((string) ($output['text'] ?? '')),
          '#attributes' => $translation,
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunCode(ExplorerRunInterface $run): ?string {
    $input = $run->getInput();
    $code = (new CodeExample())
      ->use(TranslateTextInput::class)
      ->provider($run->getProvider(), $this->runProviderConfiguration($run));
    if (($input['source'] ?? '') === '') {
      $code->comment('NULL lets the provider detect the source language.');
    }
    return $code
      ->line('$input = new TranslateTextInput(@0, @1, @2);', (string) ($input['text'] ?? ''), ($input['source'] ?? '') !== '' ? $input['source'] : NULL, (string) ($input['target'] ?? ''))
      ->line('$output = $provider->translateText($input, @0, @1);', $run->getModel(), ['my_module'])
      ->blank()
      ->line('$translation = $output->getNormalized();')
      ->comment('Providers that detect the language report it in the metadata.')
      ->line('$metadata = $output->getMetadata();')
      ->render();
  }

  /**
   * Returns the languages to translate between, by name.
   *
   * @return array
   *   Language names keyed by language code, sorted by name.
   */
  protected function languageOptions(): array {
    $options = [];
    foreach (LanguageManager::getStandardLanguageList() as $code => $names) {
      $options[$code] = $names[0];
    }
    asort($options);
    return $options;
  }

  /**
   * Returns the name of a language code, or the code itself.
   */
  protected function languageName(string $code): string {
    $list = LanguageManager::getStandardLanguageList();
    return $list[$code][0] ?? $list[strtolower(strtok($code, '-_') ?: $code)][0] ?? $code;
  }

  /**
   * {@inheritdoc}
   */
  protected function supportsJsonExport(): bool {
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  protected function importIntro(): string|TranslatableMarkup|null {
    return $this->t('Open a translation from a file made with Export JSON, or paste JSON with the text and the languages.');
  }

  /**
   * {@inheritdoc}
   */
  protected function importInput(array $input): array {
    $text = self::importText($input['text'] ?? '');
    if ($text === '') {
      return [];
    }
    // Only languages this site offers, so the select keeps a real value.
    $languages = $this->languageOptions();
    $source = self::importText($input['source'] ?? '');
    $target = self::importText($input['target'] ?? '');
    return [
      'text' => $text,
      'source' => isset($languages[$source]) ? $source : '',
      'target' => isset($languages[$target]) ? $target : 'de',
    ];
  }

}
