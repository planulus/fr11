<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer_test\Plugin\AiApiExplorer;

use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use Drupal\ai_api_explorer\Attribute\AiApiExplorer;
use Drupal\ai_api_explorer\ExplorerUi;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Shows every shared explorer component, for review and tests.
 */
#[AiApiExplorer(
  id: 'styleguide_explorer',
  title: new TranslatableMarkup('Style guide'),
  description: new TranslatableMarkup('Every shared explorer component with sample content. Only for review and tests.'),
)]
final class StyleguideExplorer extends AiApiExplorerPluginBase {

  /**
   * The module list, to find the sample files.
   */
  protected ModuleExtensionList $moduleList;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->moduleList = $container->get('extension.list.module');
    return $instance;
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
    $form = $this->buildLayout($form, 'styleguide-results');
    $form['intro']['actions']['copy'] = ExplorerUi::copyButton($this->t('Copy PHP'), NULL, '<?php echo "Hello";', FALSE);

    $form['setup']['prompt'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Prompt'),
      '#default_value' => 'A tidy desk at sunrise',
      '#rows' => 3,
    ];
    $form['setup']['section'] = ExplorerUi::sectionTitle($this->t('Section title'), [
      'compare' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Next to the title'),
      ],
    ]);
    $form['setup']['labels'] = ExplorerUi::labelChips($this->t('Label chips'), ['billing', 'technical'], [
      '#description' => $this->t('Leave empty to use the labels of the model.'),
    ]);
    $form['setup']['size'] = [
      '#type' => 'radios',
      '#title' => $this->t('Segmented control'),
      '#options' => [
        'square' => $this->t('Square'),
        'portrait' => $this->t('Portrait'),
        'landscape' => $this->t('Landscape'),
      ],
      '#default_value' => 'square',
      '#attributes' => ['class' => ['aie-seg']],
    ];
    $form['setup']['languages'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Pick chips'),
      '#options' => [
        'de' => $this->t('German'),
        'nl' => $this->t('Dutch'),
        'fr' => $this->t('French'),
      ],
      '#default_value' => ['de'],
      '#attributes' => ['class' => ['aie-chips']],
    ];
    $form['setup']['tags'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-tags']],
      'one' => ['#markup' => Markup::create('<span class="aie-tag">billing<button type="button" class="aie-icon-btn" aria-label="' . $this->t('Remove billing') . '">' . ExplorerUi::icon('close', 14) . '</button></span>')],
    ];
    $form['setup']['actions']['submit'] = $this->runButton($this->t('Run'), 'styleguide-results', $this->t('Running the style guide'));

    $code = "<?php\n\n\$provider = \\Drupal::service('ai.provider')->createInstance('openai');\n\$output = \$provider->chat(\$input, 'gpt-5.4', ['my_module']);";
    // cspell:ignore Ihre Änderungen wurden gespeichert
    $cards = [
      ExplorerUi::run([
        'id' => 'styleguide-run-ok',
        'badge' => $this->t('English → German'),
        'title' => 'Your changes have been saved.',
        'meta' => ['OpenAI · gpt-5.4', '0.33 s'],
        'time' => $this->t('Today 15:31'),
        'status' => 'ok',
        'status_label' => $this->t('Done'),
        'actions' => [ExplorerUi::copyButton($this->t('Copy translation'), NULL, 'Ihre Änderungen wurden gespeichert.')],
        'content' => [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => 'Ihre Änderungen wurden gespeichert.',
          '#attributes' => ['class' => ['aie-output']],
        ],
        'code' => ExplorerUi::code($code),
      ]),
      ExplorerUi::run([
        'id' => 'styleguide-run-error',
        'title' => 'A wide banner, 1792 × 1024',
        'status' => 'error',
        'status_label' => $this->t('Failed'),
        'error' => [
          'title' => $this->t('The provider rejected the request.'),
          'message' => 'Invalid size',
          'actions' => ['#markup' => Markup::create('<button type="button" class="aie-btn aie-btn--sm">' . $this->t('Retry') . '</button>')],
        ],
      ]),
      ExplorerUi::run([
        'id' => 'styleguide-run-scores',
        'badge' => $this->t('Scores'),
        'content' => [
          'bars' => ExplorerUi::bars([
            ['label' => 'billing', 'value' => 0.82, 'top' => TRUE],
            ['label' => 'technical', 'value' => 0.12],
            ['label' => 'sales', 'value' => 0.06, 'dim' => TRUE],
          ], $this->t('Scores below 0.1 are dimmed.')),
          'kv' => ExplorerUi::keyValue(['Input tokens' => '164', 'Output tokens' => '20']),
        ],
      ]),
    ];
    $form['results'] = $this->fillResults($form['results'], $cards);
    $form['results']['notices'] = [
      '#weight' => -10,
      'warning' => ExplorerUi::notice($this->t('History is off'), $this->t('Runs are kept until you leave this page.')),
      'error' => ExplorerUi::notice($this->t('A provider failed to load'), $this->t('The rest of the page still works.'), 'error'),
      'info' => ExplorerUi::notice($this->t('Tip'), $this->t('Use as source opens the result in another explorer.'), 'info'),
    ];
    // The module path, not __DIR__: that resolves symlinks, so under a
    // symlinked module it would not be a path below the web root.
    $module_path = $this->moduleList->getPath('ai_api_explorer_test');
    $assets = base_path() . $module_path . '/assets/';
    $form['results']['media'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-runs']],
      '#weight' => 5,
      'audio' => ExplorerUi::run([
        'id' => 'styleguide-audio',
        'badge' => $this->t('Audio'),
        'content' => [
          'player' => ExplorerUi::audio($assets . 'sample.wav', 'audio/wav', 'sample.wav', $this->t('the sample')),
          'pcm' => ExplorerUi::audio($assets . 'sample.wav', 'audio/pcm', 'sample.pcm', $this->t('raw PCM')),
        ],
      ]),
      'images' => ExplorerUi::run([
        'id' => 'styleguide-images',
        'badge' => $this->t('Images'),
        'content' => [
          'image' => ExplorerUi::image($assets . 'after.svg', 'Shapes on a dark background', [
            'width' => 640,
            'height' => 420,
            'title' => 'Shapes on a dark background',
            'details' => ['Size' => '640 × 420', 'Format' => 'SVG'],
          ]),
          'compare' => ExplorerUi::compare($assets . 'before.svg', $assets . 'after.svg', [
            'width' => 640,
            'height' => 420,
            'alt' => 'The shapes in new colours',
          ]),
          'boxes' => ExplorerUi::boxes($assets . 'after.svg', 640, 420, [
            ['label' => 'circle', 'score' => 0.94, 'x' => 90, 'y' => 120, 'width' => 220, 'height' => 220],
            ['label' => 'card', 'score' => 0.71, 'x' => 360, 'y' => 120, 'width' => 190, 'height' => 210],
            // At the top edge, where the label has no room above the box.
            ['label' => 'card', 'score' => 0.18, 'x' => 30, 'y' => 0, 'width' => 120, 'height' => 60],
          ], 'Shapes with boxes', 0.25),
        ],
      ]),
    ];
    $form['results']['views'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-runs'], 'data-aie-styleguide-views' => ''],
      '#weight' => 6,
      'switch' => ExplorerUi::viewSwitch('styleguide', $this->t('Styleguide view'), [
        'one' => $this->t('One'),
        'two' => $this->t('Two'),
      ], ['scope' => '[data-aie-styleguide-views]']),
      'one' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('The first view.'),
        '#attributes' => ExplorerUi::viewPane('styleguide', 'one'),
      ],
      'two' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('The second view.'),
        '#attributes' => ExplorerUi::viewPane('styleguide', 'two'),
      ],
      'audio_compare' => ExplorerUi::audioCompare(
        ['url' => $assets . 'sample.wav', 'mime' => 'audio/wav', 'filename' => 'sample.wav', 'details' => 'WAV · 25 KB'],
        [
          ['url' => $assets . 'sample.wav', 'mime' => 'audio/wav', 'filename' => 'result.wav'],
          ['label' => $this->t('Result 2')],
        ],
      ),
      'transparent' => ExplorerUi::image($assets . 'transparent.png', 'An orange circle on transparent pixels', [
        'width' => 64,
        'height' => 40,
        'uri' => $module_path . '/assets/transparent.png',
      ]),
    ];
    $form['results']['empty_example'] = [
      '#weight' => 10,
      'state' => ExplorerUi::emptyState($this->t('No provider for this explorer'), $this->t('Install a provider that offers this operation type.'), 'warning'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getResponse(array &$form, FormStateInterface $form_state): array {
    return $form['results'];
  }

}
