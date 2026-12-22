<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Plugin\AiApiExplorer;

use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\Unicode;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Messenger\MessengerTrait;
use Drupal\Core\Render\Element\Container;
use Drupal\Core\Render\Markup;
use Drupal\Core\StringTranslation\PluralTranslatableMarkup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\Enum\AiModelCapability;
use Drupal\ai\Exception\AiBadRequestException;
use Drupal\ai\Exception\AiMissingFeatureException;
use Drupal\ai\OperationType\Decision\DecisionInput;
use Drupal\ai\OperationType\Decision\DecisionInterface;
use Drupal\ai\OperationType\Decision\DecisionRequestValidator;
use Drupal\ai\OperationType\Decision\Value\BoxAnswer;
use Drupal\ai\OperationType\Decision\Value\DecisionCapabilities;
use Drupal\ai\OperationType\Decision\Value\QuestionFactory;
use Drupal\ai\OperationType\Decision\Value\QuestionInterface;
use Drupal\ai\OperationType\Decision\Value\RefusalAnswer;
use Drupal\ai\OperationType\GenericType\ImageFile;
use Drupal\ai\Plugin\ProviderProxy;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use Drupal\ai_api_explorer\Attribute\AiApiExplorer;
use Drupal\ai_api_explorer\CodeExample\CodeExample;
use Drupal\ai_api_explorer\Element\ExplorerFile;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\Entity\ExplorerRunStatus;
use Drupal\ai_api_explorer\ExplorerAvailability;
use Drupal\ai_api_explorer\ExplorerRunArchive;
use Drupal\ai_api_explorer\ExplorerUi;
use Drupal\file\FileInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Asks typed questions about a state and shows the probabilities.
 */
#[AiApiExplorer(
  id: 'decision_generator',
  title: new TranslatableMarkup('Decision Explorer'),
  description: new TranslatableMarkup('Ask typed questions about some state and see how sure the model is. Your code decides what to do with the probabilities.'),
  operation_types: ['decision'],
)]
final class DecisionGenerator extends AiApiExplorerPluginBase {

  use MessengerTrait;

  /**
   * The ID of the results region.
   */
  private const RESULTS = 'decision-results';

  /**
   * The ID of the model section, refreshed when the questions change.
   */
  private const MODEL = 'decision-model';

  /**
   * The image fields, in request order, keyed by form key.
   */
  private const IMAGES = ['image_reference' => 'reference', 'image_target' => 'target'];

  /**
   * The format name of exported decisions.
   *
   * An export is a JSON object:
   * - format: "ai_api_explorer_decision", and version: 1.
   * - title: a short summary of the state.
   * - input: what DecisionInput::toArray() returns: state (text or an
   *   object), questions keyed by ID and, optionally, files: the reference
   *   and target images, each with filename and mime_type, and base64 when
   *   the image itself is included. The export of a run lists images by name
   *   only; the export of the form, built by the script, has none.
   * - settings (optional): provider, the value of the model select.
   * - response (optional, exports of a run): what DecisionResponse::toArray()
   *   returns: model, usage and answers.
   * Import also takes a bare DecisionInput::toArray() object.
   */
  public const FORMAT = 'ai_api_explorer_decision';

  /**
   * The largest image an import may hold, in bytes.
   */
  private const IMPORT_IMAGE_LIMIT = 10 * 1024 * 1024;

  /**
   * Image types an import may hold, by the type getimagesize() reports.
   */
  private const IMPORT_IMAGE_TYPES = [
    IMAGETYPE_PNG => ['png', 'image/png'],
    IMAGETYPE_JPEG => ['jpg', 'image/jpeg'],
    IMAGETYPE_GIF => ['gif', 'image/gif'],
    IMAGETYPE_WEBP => ['webp', 'image/webp'],
  ];

  /**
   * How many options of a choice answer show as bars.
   */
  private const MAX_BARS = 12;

  /**
   * Which providers failed to load.
   */
  protected ?ExplorerAvailability $availability = NULL;

  /**
   * The entity type manager.
   */
  protected ?EntityTypeManagerInterface $entityTypeManager = NULL;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    // Storages are loaded when used: routes are built without the file module.
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->availability = $container->get('ai_api_explorer.availability');
    $instance->setMessenger($container->get('messenger'));
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form = $this->buildLayout($form, self::RESULTS);
    $form['#aie_results_label'] = $this->t('Answers');
    // An import fills the form like editing a run does.
    $defaults = $form_state->get('aie_decision_import') ?? $this->getEditedRunInput();
    // A new explorer starts empty; editing a run restores its input.
    $state_default = array_key_exists('state', $defaults) ? self::encodeState($defaults['state']) : '';
    $questions_default = is_array($defaults['questions'] ?? NULL) ? self::encodeQuestions($defaults['questions']) : '';

    // The questions decide which models fit, so the model list follows what
    // is typed, also while the form is rebuilt.
    $state_raw = (string) ($form_state->getValue('state') ?? $state_default);
    $questions_raw = (string) ($form_state->getValue('questions') ?? $questions_default);
    $images = is_array($defaults['images'] ?? NULL) ? $defaults['images'] : [];
    [$question_count, $input] = self::draftInput($state_raw, $questions_raw, count(array_filter($images)));
    $required = $input ? DecisionRequestValidator::getRequiredCapabilities($input) : [];

    $form['setup']['state_head'] = $this->sectionHead($this->t('State'), [
      // The script picks the view that fits the state.
      'views' => ExplorerUi::viewSwitch('decision-state', $this->t('State editor'), [
        'text' => $this->t('Text'),
        'fields' => $this->t('Fields'),
        'json' => $this->t('JSON'),
      ], ['remember' => 'none', 'class' => ['aie-decision__seg']]),
    ]);
    // The textareas are the real values, so the form works without
    // JavaScript; the script adds the fields and the question cards.
    $form['setup']['state'] = [
      '#type' => 'textarea',
      '#title' => $this->t('State'),
      '#title_display' => 'invisible',
      '#default_value' => $state_default,
      '#rows' => 7,
      '#required' => TRUE,
      '#description' => $this->t('The material to judge: plain text, or named fields that questions point at with backticks, such as `ticket.subject`.'),
      '#placeholder' => $this->t('Paste the text to judge, such as an email or a review.'),
      '#element_validate' => [[self::class, 'validateState']],
      '#attributes' => [
        'class' => ['aie-decision__code'],
        'spellcheck' => 'false',
        'data-aie-decision-state' => '',
        'data-aie-decision-add-field' => (string) $this->t('Add a field'),
        'data-aie-decision-json-placeholder' => '{"ticket": {"subject": "…", "message": "…"}}',
      ],
    ];

    $form['setup']['images_head'] = $this->sectionHead($this->t('Images (optional)'), [
      'toggle' => [
        '#type' => 'html_tag',
        '#tag' => 'button',
        '#value' => Markup::create(ExplorerUi::icon('image', 14) . '<span class="aie-btn__label">' . Html::escape((string) $this->t('Add images')) . '</span>'),
        '#attributes' => [
          'type' => 'button',
          'class' => ['aie-btn', 'aie-btn--sm', 'aie-btn--ghost'],
          'aria-controls' => 'aie-decision-images',
          'aria-expanded' => 'true',
          'data-aie-decision-images-toggle' => '',
          'data-aie-hide-text' => (string) $this->t('Hide images'),
          // The script shows it; without it both pickers are always there.
          'hidden' => 'hidden',
        ],
      ],
    ]);
    $form['setup']['images'] = [
      '#type' => 'container',
      '#attributes' => [
        'id' => 'aie-decision-images',
        'class' => ['aie-decision__images'],
        'data-aie-decision-images' => '',
      ],
    ];
    $titles = [
      'reference' => $this->t('Reference image'),
      'target' => $this->t('Target image'),
    ];
    foreach (self::IMAGES as $key => $slot) {
      $form['setup']['images'][$key] = [
        '#type' => 'ai_api_explorer_file',
        '#title' => $titles[$slot],
        '#media_type' => 'image',
        '#extensions' => 'png jpg jpeg webp gif',
        '#default_value' => isset($images[$slot]) ? (int) $images[$slot] : NULL,
      ];
    }
    $form['setup']['images_hint'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Judged with the state, reference first. Questions can say “the photo” or “the second photo”. Box questions need at least one image.'),
      '#attributes' => [
        'class' => ['aie-decision__hint'],
        'data-aie-decision-images-hint' => '',
      ],
    ];

    $form['setup']['questions_head'] = $this->sectionHead($this->t('Questions'), [
      'count' => [
        '#type' => 'html_tag',
        '#tag' => 'span',
        '#value' => (string) $question_count,
        '#attributes' => [
          'class' => ['aie-count'],
          'data-aie-decision-count' => '',
        ],
      ],
      'spacer' => ['#markup' => '<span class="aie-grow"></span>'],
      'toggle' => [
        '#type' => 'html_tag',
        '#tag' => 'button',
        '#value' => $this->t('Edit as JSON'),
        '#attributes' => [
          'type' => 'button',
          'class' => ['aie-decision__link'],
          'aria-pressed' => 'false',
          'data-aie-decision-questions-toggle' => '',
          'data-aie-cards-text' => (string) $this->t('Back to cards'),
          'hidden' => 'hidden',
        ],
      ],
    ]);
    $form['setup']['questions'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Questions'),
      '#title_display' => 'invisible',
      '#default_value' => $questions_default,
      '#rows' => 14,
      '#required' => TRUE,
      '#description' => $this->t('A JSON object keyed by question ID. Each question has a type (noul for yes or no, choice, score or box), instructions and, for choice and score, criteria. A box question finds one target in an image and needs an image.'),
      '#placeholder' => '{"is_spam": {"type": "noul", "instructions": "Is this spam?"}}',
      '#element_validate' => [[self::class, 'validateQuestions']],
      '#attributes' => [
        'class' => ['aie-decision__code'],
        'spellcheck' => 'false',
        'data-aie-decision-questions' => '',
      ],
      // The script fires this event when the questions need other features,
      // so the model list and check follow without a request per keystroke.
      '#ajax' => [
        'callback' => [self::class, 'refreshModel'],
        'wrapper' => self::MODEL,
        'event' => 'aie-decision-refresh',
        'progress' => ['type' => 'none'],
      ],
    ];

    $form['setup']['model'] = [
      '#type' => 'container',
      '#attributes' => [
        'id' => self::MODEL,
        'class' => ['aie-decision__model'],
      ],
      '#process' => [
        [Container::class, 'processGroup'],
        [Container::class, 'processContainer'],
        [self::class, 'processModel'],
      ],
      'title' => ExplorerUi::sectionTitle($this->t('Provider and model')),
      // Only models declaring what these questions need are listed; the check
      // below the select shows what they need and the model's limits.
      'provider' => $this->providerElement('decision', $defaults['provider'] ?? NULL, [
        '#capabilities' => $required,
        '#show_capabilities' => TRUE,
        '#capability_details_callback' => [self::class, 'modelCheck'],
        '#aie_decision_input' => $input?->toArray(),
      ]),
    ];
    foreach ($this->failedProviders() as $id => $label) {
      $form['setup']['model']['failed_' . $id] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => Markup::create(ExplorerUi::icon('warning', 13) . Html::escape((string) $this->t('@provider failed to load, so its models are not listed.', ['@provider' => $label]))),
        '#attributes' => ['class' => ['aie-decision__hint', 'aie-decision__hint--warning']],
      ];
    }

    // The label follows the questions the page started with, not the ones
    // typed: Drupal finds the pressed button by its value, and the script
    // only changes the visible text.
    $start_count = is_array($defaults['questions'] ?? NULL) ? count($defaults['questions']) : 0;
    $label = $start_count ? $this->formatPlural($start_count, 'Ask 1 question', 'Ask @count questions') : $this->t('Ask');
    $form['setup']['actions']['run'] = $this->runButton($label, self::RESULTS, $this->t('Asking'));
    $form['setup']['actions']['hint'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('All questions go to the model in one request.'),
      '#attributes' => ['class' => ['aie-decision__foot']],
    ];
    $form['#attached']['library'][] = 'ai_api_explorer/explorer.decision';
    $form['intro']['actions']['import'] = [
      '#type' => 'html_tag',
      '#tag' => 'button',
      '#value' => Markup::create(ExplorerUi::icon('upload', 16) . Html::escape((string) $this->t('Import JSON'))),
      '#attributes' => [
        'type' => 'button',
        'class' => ['aie-btn'],
        'data-aie-dialog-open' => 'aie-decision-import',
      ],
      '#weight' => 10,
    ];
    $form['intro']['actions']['export'] = [
      '#type' => 'html_tag',
      '#tag' => 'button',
      '#value' => Markup::create(ExplorerUi::icon('download', 16) . Html::escape((string) $this->t('Export JSON'))),
      '#attributes' => [
        'type' => 'button',
        'class' => ['aie-btn'],
        'title' => (string) $this->t('Download the state, questions and model as JSON'),
        'data-aie-decision-export-form' => self::FORMAT,
        // The script builds the file from the form.
        'hidden' => 'hidden',
      ],
      '#weight' => 20,
    ];
    $form['import'] = $this->buildImport();

    $form['results'] = $this->buildRunResults($form['results'], $form_state, $this->t('Answers show up here, with how sure the model is about each one.'));
    $form['results']['head']['title']['#value'] = $this->t('Answers');
    if (!empty($form['results']['head']['actions'])) {
      $form['results']['head']['actions'] = ['view' => $this->answerViewSwitch()] + $form['results']['head']['actions'];
    }
    return $form;
  }

  /**
   * Checks that the state is plain text or valid JSON.
   *
   * @param array $element
   *   The state element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function validateState(array &$element, FormStateInterface $form_state): void {
    try {
      self::parseState((string) $element['#value']);
    }
    catch (\InvalidArgumentException $e) {
      $form_state->setError($element, new TranslatableMarkup('The state looks like JSON but is not valid: @message', ['@message' => $e->getMessage()]));
    }
  }

  /**
   * Checks that the questions make a valid request with the state.
   *
   * @param array $element
   *   The questions element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function validateQuestions(array &$element, FormStateInterface $form_state): void {
    try {
      $questions = self::parseQuestions((string) $element['#value']);
    }
    catch (\InvalidArgumentException $e) {
      $form_state->setError($element, new TranslatableMarkup('The questions are not valid: @message', ['@message' => $e->getMessage()]));
      return;
    }
    try {
      $state = self::parseState((string) $form_state->getValue('state'));
    }
    catch (\InvalidArgumentException) {
      // The state has its own error.
      return;
    }
    try {
      new DecisionInput($state, $questions);
    }
    catch (\InvalidArgumentException $e) {
      $form_state->setError($element, new TranslatableMarkup('The request is not valid: @message', ['@message' => $e->getMessage()]));
      return;
    }
    // The model check cannot see the images, so a box question without one
    // is caught here.
    if (in_array(QuestionInterface::TYPE_BOX, array_column($questions, 'type'), TRUE)) {
      foreach (array_keys(self::IMAGES) as $key) {
        if ($form_state->getValue([$key, 'fid'])) {
          return;
        }
      }
      $form_state->setError($element, new TranslatableMarkup('A box question needs an image: add a reference or target image.'));
    }
  }

  /**
   * Fits the model list to the questions that were sent.
   *
   * A form taken from the form cache keeps the requirements of the request
   * it was built for, so they are read again from the input here, before the
   * provider element lists and checks the models.
   *
   * @param array $element
   *   The model section.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array
   *   The model section.
   */
  public static function processModel(array $element, FormStateInterface $form_state): array {
    $input = $form_state->getUserInput();
    if (is_string($input['state'] ?? NULL) && is_string($input['questions'] ?? NULL)) {
      [, $draft] = self::draftInput($input['state'], $input['questions'], self::countPickedImages($input));
      $element['provider']['#capabilities'] = $draft ? DecisionRequestValidator::getRequiredCapabilities($draft) : [];
      $element['provider']['#aie_decision_input'] = $draft?->toArray();
    }
    return $element;
  }

  /**
   * Returns the model section after the questions changed.
   *
   * @param array $form
   *   The rebuilt form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array
   *   The model section.
   */
  public static function refreshModel(array &$form, FormStateInterface $form_state): array {
    return $form['setup']['model'];
  }

  /**
   * Builds the model check: what the questions need and the model's limits.
   *
   * The capability details callback of the provider element, so it follows
   * the selected model.
   *
   * @param array $element
   *   The provider element, with the request as #aie_decision_input.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array $context
   *   The summary of the selection, with the provider instance.
   *
   * @return array
   *   The render array, empty when the provider does not take decisions.
   */
  public static function modelCheck(array $element, FormStateInterface $form_state, array $context): array {
    $provider = $context['provider'] ?? NULL;
    if (!is_object($provider) || !method_exists($provider, 'getPlugin') || !$provider->getPlugin() instanceof DecisionInterface) {
      return [];
    }
    $model_id = (string) $context['model_id'];
    $profile = $provider->getDecisionCapabilities($model_id);
    $missing = (array) ($context['missing'] ?? []);
    $needs = [];
    foreach (self::needLabels() as $value => $label) {
      if (isset($context['required'][$value])) {
        $needs[] = [
          'label' => $label,
          'icon' => ExplorerUi::icon(isset($missing[$value]) ? 'warning' : 'check', 14),
          'class' => isset($missing[$value]) ? 'aie-decision__need aie-decision__need--missing' : 'aie-decision__need',
          'state' => isset($missing[$value]) ? new TranslatableMarkup('not supported') : new TranslatableMarkup('supported'),
        ];
      }
    }
    $reads_images = $profile->has(AiModelCapability::DecisionImageFiles);
    $build = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['aie-decision__check'],
        'data-aie-decision-image-support' => $reads_images ? '1' : '0',
        'data-aie-decision-images-off' => (string) new TranslatableMarkup('@model does not read images, so these are off for this model.', ['@model' => $model_id]),
      ],
    ];
    if ($needs) {
      $build['needs'] = [
        '#type' => 'inline_template',
        '#template' => '<ul class="aie-decision__needs" aria-label="{{ label }}">{% for need in needs %}<li class="{{ need.class }}">{{ need.icon }}<span>{{ need.label }}<span class="aie-sr">: {{ need.state }}</span></span></li>{% endfor %}</ul>',
        '#context' => [
          'label' => new TranslatableMarkup('What these questions need'),
          'needs' => $needs,
        ],
      ];
    }
    $build['limits'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => self::describeLimits($profile, $reads_images),
      '#attributes' => ['class' => ['aie-decision__hint']],
    ];
    if (!empty($context['available']) && !$missing && is_array($element['#aie_decision_input'] ?? NULL)) {
      $request = $element['#aie_decision_input'];
      // The request has a placeholder per picked image. Without any, one
      // stands in for a box question's image, so it is not reported as
      // missing; validation checks the real images when you ask.
      if (empty($request['files']) && in_array(QuestionInterface::TYPE_BOX, array_column((array) ($request['questions'] ?? []), 'type'), TRUE)) {
        $request['files'] = [
          ['filename' => 'image.png', 'mime_type' => 'image/png', 'base64' => base64_encode('image')],
        ];
      }
      try {
        DecisionRequestValidator::validate(DecisionInput::fromArray($request), $profile, (string) $context['provider_id'], $model_id);
      }
      catch (AiMissingFeatureException | AiBadRequestException | \InvalidArgumentException $e) {
        $build['error'] = [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => Markup::create(ExplorerUi::icon('warning', 13) . Html::escape($e->getMessage())),
          '#attributes' => [
            'class' => ['aie-decision__hint', 'aie-decision__hint--warning'],
            'role' => 'status',
          ],
        ];
      }
    }
    return $build;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    parent::submitForm($form, $form_state);
    if (($form_state->getTriggeringElement()['#name'] ?? '') === 'aie_decision_import') {
      $this->importDecision($form_state);
      return;
    }
    if (!$this->isRunRequest($form_state)) {
      return;
    }
    // Validation checked both, so they parse.
    $state = self::parseState((string) $form_state->getValue('state'));
    $questions = self::parseQuestions((string) $form_state->getValue('questions'));
    $provider_value = (array) $form_state->getValue('provider');
    $files = [];
    foreach (self::IMAGES as $key => $slot) {
      // The file element checked that the user may use this file.
      $fid = (int) ($form_state->getValue([$key, 'fid']) ?? 0);
      $file = $fid ? $this->entityTypeManager?->getStorage('file')->load($fid) : NULL;
      if ($file instanceof FileInterface) {
        $files[$slot] = $file;
      }
    }

    $this->executeRun($form_state, [
      'label' => self::summarizeState($state),
      'input' => [
        'state' => $state,
        'questions' => $questions,
        'images' => array_map(fn (FileInterface $file) => (int) $file->id(), $files),
        'provider' => $provider_value,
      ],
      // Kept with failed runs too, for Edit and Retry.
      'files' => array_values($files),
    ], function (ExplorerRunInterface $run) use ($state, $questions, $files, $provider_value): array {
      [$provider, $provider_id, $model_id] = $this->createProviderFromValue($provider_value, 'decision');
      $run->set('provider', $provider_id);
      $run->set('model', $model_id);
      $images = [];
      foreach ($files as $file) {
        $image = ExplorerFile::toOperationFile($file);
        if (!$image instanceof ImageFile || $image->getBinary() === '') {
          // The run card shows this message to the user, so it is translated.
          // It is plain text and escaped where it is shown, so the escaped
          // placeholder is decoded.
          $message = Html::decodeEntities((string) $this->t('The file @name is not an image or is empty.', ['@name' => $file->getFilename()]));
          throw new \RuntimeException($message);
        }
        $images[] = $image;
      }
      $input = new DecisionInput($state, $questions, $images);
      // Reject before guardrails and logging run; decision() checks again.
      $provider->validateDecisionInput($input, $model_id);
      $response = $provider->decision($input, $model_id, ['ai_api_explorer'])->getNormalized();
      $output = $response->toArray();
      if (!$output['answers']) {
        // The run card shows this message to the user, so it is translated.
        $message = (string) $this->t('The provider returned no answers.');
        throw new \RuntimeException($message);
      }
      $result = [
        'provider' => $provider_id,
        'model' => $model_id,
        'output' => $output,
      ];
      if (isset($output['usage']['input'], $output['usage']['output'])) {
        $result['usage'] = [
          'input' => $output['usage']['input'],
          'output' => $output['usage']['output'],
        ];
      }
      return $result;
    });
  }

  /**
   * Builds the import dialog.
   */
  protected function buildImport(): array {
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-decision__import']],
      // Filtered markup would drop the dialog element.
      '#prefix' => Markup::create('<dialog id="aie-decision-import" class="aie-dialog" aria-labelledby="aie-decision-import-title">'),
      '#suffix' => Markup::create('</dialog>'),
      'head' => [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#value' => Markup::create('<h2 id="aie-decision-import-title">' . Html::escape((string) $this->t('Import decision')) . '</h2>'
          . '<button type="button" class="aie-icon-btn" data-aie-dialog-close aria-label="' . Html::escape((string) $this->t('Close')) . '">' . ExplorerUi::icon('close', 18) . '</button>'),
        '#attributes' => ['class' => ['aie-dialog__head']],
      ],
      'body' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-dialog__body']],
        'intro' => [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => $this->t('Open the state and questions from a file made with Export JSON, or paste JSON with "state" and "questions", as DecisionInput::toArray() returns it. An archive from Export brings the images with it.'),
        ],
        'file' => [
          '#type' => 'html_tag',
          '#tag' => 'label',
          '#value' => Markup::create('<span>' . Html::escape((string) $this->t('Choose a JSON file')) . '</span> <input type="file" accept=".json,application/json" data-aie-decision-import-file>'),
          '#attributes' => ['class' => ['aie-decision__import-file']],
        ],
        'decision_import' => [
          '#type' => 'textarea',
          '#title' => $this->t('JSON'),
          '#rows' => 8,
          '#attributes' => [
            'class' => ['aie-decision__code'],
            'spellcheck' => 'false',
            'data-aie-decision-import-json' => '',
          ],
        ],
        'preview' => [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => '',
          '#attributes' => [
            'class' => ['aie-decision__import-preview'],
            'data-aie-decision-import-preview' => '',
            'aria-live' => 'polite',
          ],
        ],
        'decision_import_archive' => [
          '#type' => 'managed_file',
          '#title' => $this->t('Archive'),
          '#upload_location' => $this->runManager()->getImportDirectory(),
          '#upload_validators' => [
            'FileExtension' => ['extensions' => ExplorerRunArchive::EXTENSION],
            'FileSizeLimit' => ['fileLimit' => ExplorerRunArchive::MAX_BYTES],
          ],
          '#accept' => '.' . ExplorerRunArchive::EXTENSION,
          '#description' => $this->t('Or open a .tar.gz made with Export, which carries the images as well.'),
        ],
        'decision_import_model' => [
          '#type' => 'checkbox',
          '#title' => $this->t('Also use the model saved in the file'),
          '#default_value' => TRUE,
        ],
      ],
      'foot' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-dialog__foot']],
        // A full submit: the import fills the whole form.
        'submit' => [
          '#type' => 'submit',
          '#value' => $this->t('Import'),
          '#name' => 'aie_decision_import',
          '#button_type' => 'primary',
          '#submit' => ['::submitForm'],
          '#limit_validation_errors' => [['decision_import'], ['decision_import_model'], ['decision_import_archive']],
        ],
      ],
    ];
  }

  /**
   * Imports a decision from JSON into the form.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  protected function importDecision(FormStateInterface $form_state): void {
    $form_state->setRebuild();
    $archive = NULL;
    // The uploaded archive is deleted once its images have been saved as
    // files of their own, further down. It was only the carrier.
    $upload = NULL;
    $uploaded = (array) $form_state->getValue('decision_import_archive');
    $fid = (int) (reset($uploaded) ?: 0);
    if ($fid !== 0) {
      $upload = $this->runManager()->loadOwnUpload($fid);
      $path = $upload instanceof FileInterface ? $this->runManager()->filePath($upload) : NULL;
      if ($path === NULL) {
        $this->messenger()->addError($this->t('The archive could not be read.'));
        return;
      }
      try {
        $archive = ExplorerRunArchive::open($path, self::FORMAT);
      }
      catch (\InvalidArgumentException $exception) {
        $this->messenger()->addError($exception->getMessage());
        $upload->delete();
        return;
      }
      $data = ['format' => self::FORMAT, 'input' => $archive->getInput(), 'settings' => $archive->getSettings()];
    }
    else {
      $data = json_decode((string) $form_state->getValue('decision_import'), TRUE);
    }
    if (!is_array($data)) {
      $this->messenger()->addError($this->t('The JSON is not valid: @error', ['@error' => json_last_error_msg()]));
      $upload?->delete();
      return;
    }
    if (isset($data['format']) && $data['format'] !== self::FORMAT) {
      $this->messenger()->addError($this->t('This file is not a decision: its format is "@format".', ['@format' => is_scalar($data['format']) ? (string) $data['format'] : '?']));
      $upload?->delete();
      return;
    }
    $input = isset($data['format']) ? ($data['input'] ?? NULL) : $data;
    if (!is_array($input) || !array_key_exists('state', $input) || (!is_string($input['state']) && !is_array($input['state']))) {
      $this->messenger()->addError($this->t('The JSON has no state. Use a file from Export JSON, or an object with "state" and "questions".'));
      $upload?->delete();
      return;
    }
    try {
      // A state without questions yet imports too. Questions with the IDs 0,
      // 1 and so on are a list once decoded, which encodes as a JSON list:
      // the cast keeps them an object keyed by ID.
      $questions = empty($input['questions']) ? [] : self::parseQuestions((string) json_encode(is_array($input['questions']) ? (object) $input['questions'] : $input['questions']));
    }
    catch (\InvalidArgumentException $exception) {
      $this->messenger()->addError($this->t('The questions are not valid: @error', ['@error' => $exception->getMessage()]));
      $upload?->delete();
      return;
    }

    $imported = [
      'state' => $input['state'],
      'questions' => $questions,
      'images' => [],
    ];
    $settings = is_array($data['settings'] ?? NULL) ? $data['settings'] : [];
    if ($form_state->getValue('decision_import_model') && is_array($settings['provider'] ?? NULL)) {
      $keys = array_flip(['provider', 'model', 'config', 'use_default']);
      $imported['provider'] = array_intersect_key($settings['provider'], $keys);
    }
    try {
      [$imported['images'], $named] = $this->importImages(is_array($input['files'] ?? NULL) ? array_values($input['files']) : [], $archive);
    }
    catch (\InvalidArgumentException $exception) {
      $this->messenger()->addError($exception->getMessage());
      $upload?->delete();
      return;
    }
    $upload?->delete();

    // The fields show the imported values, not what was typed before.
    $user_input = $form_state->getUserInput();
    unset($user_input['state'], $user_input['questions'], $user_input['decision_import'], $user_input['decision_import_archive']);
    if (isset($imported['provider'])) {
      unset($user_input['provider']);
    }
    foreach (array_keys(self::IMAGES) as $key) {
      unset($user_input[$key]);
    }
    $form_state->setUserInput($user_input);
    $form_state->set('aie_decision_import', $imported);
    $this->messenger()->addStatus($questions
      ? $this->formatPlural(count($questions), 'Imported the state and 1 question.', 'Imported the state and @count questions.')
      : $this->t('Imported the state.'));
    if ($named) {
      $this->messenger()->addWarning($this->t('The file names these images without including them, so pick them again: @names.', ['@names' => implode(', ', $named)]));
    }
  }

  /**
   * Saves the images of an import as files of the current user.
   *
   * Only real images are kept. They get a name and extension from their
   * content, so an import cannot place another kind of file.
   *
   * @param array $files
   *   The files of the import, as DecisionInput::toArray() lists them.
   * @param \Drupal\ai_api_explorer\ExplorerRunArchive|null $archive
   *   The archive the import came from, when it came from one. An entry
   *   that names a file in it is read from there instead of from base64.
   *
   * @return array
   *   The file IDs keyed by slot (reference, target), and the names of
   *   images listed without their content.
   *
   * @throws \InvalidArgumentException
   *   When an archive entry names an image that the archive does not hold,
   *   that cannot be read, or that is not an image this explorer takes. The
   *   images already saved are deleted again, so nothing is half imported.
   */
  protected function importImages(array $files, ?ExplorerRunArchive $archive = NULL): array {
    $images = [];
    $named = [];
    $saved = [];
    $slots = array_values(self::IMAGES);
    try {
      foreach (array_slice($files, 0, count($slots)) as $index => $file) {
        if (!is_array($file)) {
          continue;
        }
        $name = is_string($file['filename'] ?? NULL) ? $file['filename'] : '';
        $label = $name !== '' ? $name : $slots[$index];
        $in_archive = is_string($file['path'] ?? NULL) ? $file['path'] : '';
        // An archive entry with a path promises the image itself, so an
        // image it cannot deliver fails the import. A JSON file may list an
        // image by name only; that one is picked again by hand.
        $from_archive = $archive instanceof ExplorerRunArchive && $in_archive !== '';
        if ($from_archive) {
          if (!$archive->has($in_archive)) {
            throw new \InvalidArgumentException((string) new TranslatableMarkup('The archive names "@name" but does not hold it.', ['@name' => $in_archive]));
          }
          // Throws \InvalidArgumentException itself when it cannot be read.
          $binary = $archive->read($in_archive);
        }
        elseif (!is_string($file['base64'] ?? NULL)) {
          $named[] = $label;
          continue;
        }
        else {
          // A data URL or plain base64, as DecisionInput::fromArray() takes
          // it.
          $encoded = preg_replace('/^data:[^,]*,/', '', $file['base64']);
          $binary = base64_decode((string) $encoded, TRUE);
        }
        $size = is_string($binary) && strlen($binary) <= self::IMPORT_IMAGE_LIMIT ? @getimagesizefromstring($binary) : FALSE;
        if (!$size || !isset(self::IMPORT_IMAGE_TYPES[$size[2]])) {
          if ($from_archive) {
            throw new \InvalidArgumentException((string) new TranslatableMarkup('The file "@name" in the archive is not a PNG, JPEG, GIF or WebP image of at most 10 MB.', ['@name' => $label]));
          }
          $this->messenger()->addWarning($this->t('Skipped @name: it is not a PNG, JPEG, GIF or WebP image of at most 10 MB.', ['@name' => $label]));
          continue;
        }
        [$extension, $mime] = self::IMPORT_IMAGE_TYPES[$size[2]];
        // A name with no letters or digits left, such as "---.png", gets the
        // name of its slot.
        $base = trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '-', pathinfo($name, PATHINFO_FILENAME)), '-') ?: $slots[$index];
        $image = $this->runManager()->saveFile($binary, $base . '.' . $extension, $mime);
        $saved[] = $image;
        $images[$slots[$index]] = (int) $image->id();
      }
    }
    catch (\Throwable $exception) {
      foreach ($saved as $image) {
        $image->delete();
      }
      throw $exception;
    }
    return [$images, $named];
  }

  /**
   * {@inheritdoc}
   */
  protected function exportInput(ExplorerRunInterface $run, array $input): array {
    $files = [];
    foreach ($this->runImages($run) as $file) {
      $files[] = ['filename' => $file->getFilename(), 'mime_type' => (string) $file->getMimeType()];
    }
    // Empty lists are left out, as Decision files have always done.
    return array_filter([
      'state' => $input['state'] ?? '',
      // As the form shows them: an object keyed by ID, also when the IDs
      // are 0, 1 and so on.
      'questions' => json_decode(self::encodeQuestions((array) ($input['questions'] ?? []))),
      'files' => $files,
    ], fn ($value) => $value !== []);
  }

  /**
   * {@inheritdoc}
   */
  protected function runActions(ExplorerRunInterface $run): array {
    return $this->exportRunAction($run) + parent::runActions($run);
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
  protected function runBadge(ExplorerRunInterface $run): string|TranslatableMarkup|null {
    $count = count((array) ($run->getInput()['questions'] ?? []));
    return $count ? $this->formatPlural($count, '1 question', '@count questions') : NULL;
  }

  /**
   * {@inheritdoc}
   */
  protected function runMeta(ExplorerRunInterface $run): array {
    $meta = parent::runMeta($run);
    if ($run->getStatus() === ExplorerRunStatus::Error) {
      return $meta;
    }
    $usage = $run->getUsage();
    if (!isset($usage['input'], $usage['output'])) {
      $meta[] = (string) $this->t('Tokens not reported');
    }
    $output = $run->getOutput();
    $answered = (string) ($output['model'] ?? '');
    if ($answered !== '' && $answered !== $run->getModel()) {
      $meta[] = $this->t('Answered by @model', ['@model' => $answered]);
    }
    return $meta;
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunOutput(ExplorerRunInterface $run): array {
    $input = $run->getInput();
    $output = $run->getOutput();
    $questions = (array) ($input['questions'] ?? []);
    $prefix = 'aie-decision-' . substr((string) $run->uuid(), 0, 8);
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-decision__run']],
    ];
    $files = $this->runImages($run);
    if ($files) {
      $build['images'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-decision__run-images']],
      ];
      $labels = [
        'reference' => $this->t('Reference'),
        'target' => $this->t('Target'),
      ];
      foreach ($files as $slot => $file) {
        $build['images'][$slot] = [
          '#type' => 'html_tag',
          '#tag' => 'figure',
          'image' => [
            '#type' => 'html_tag',
            '#tag' => 'img',
            '#attributes' => [
              'src' => $this->runManager()->fileUrl($file),
              'alt' => $file->getFilename(),
              'loading' => 'lazy',
            ],
          ],
          'caption' => [
            '#type' => 'html_tag',
            '#tag' => 'figcaption',
            '#value' => Html::escape((string) $labels[$slot]),
          ],
        ];
      }
    }

    $answers = [];
    $index = 0;
    foreach ((array) ($output['answers'] ?? []) as $id => $answer) {
      $id = (string) $id;
      $question = is_array($questions[$id] ?? NULL) ? $questions[$id] : [];
      $answer = (array) $answer;
      $card_id = $prefix . '-' . $index;
      $answers['answer_' . $index++] = match ($answer['type'] ?? '') {
        'noul' => $this->buildNoulAnswer($id, $answer, $question, $card_id),
        'choice' => $this->buildChoiceAnswer($id, $answer, $question, $card_id),
        'score' => $this->buildScoreAnswer($id, $answer, $question, $card_id),
        'box' => $this->buildBoxAnswer($id, $answer, $question, $card_id, $files),
        RefusalAnswer::TYPE => $this->buildRefusal($id, $question, $card_id),
        default =>$this->answerCard($id, (string) ($answer['type'] ?? '?'), $question, $card_id),
      };
    }
    $build['answers'] = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['aie-decision__answers'],
      ] + ExplorerUi::viewPane('decision-result', 'answers'),
    ] + $answers;
    $build['json'] = [
      '#type' => 'container',
      '#attributes' => ['hidden' => 'hidden'] + ExplorerUi::viewPane('decision-result', 'json'),
      'code' => ExplorerUi::code(self::encodeJson($output), 'JSON', $prefix . '-json', $this->t('What DecisionResponse::toArray() returns.')),
    ];
    return $build;
  }

  /**
   * Builds the card of a yes / no answer, with a threshold to try.
   *
   * @param string $id
   *   The question ID.
   * @param array $answer
   *   The answer, as NoulAnswer::toArray() returns it.
   * @param array $question
   *   The question definition.
   * @param string $card_id
   *   A unique ID for the card.
   *
   * @return array
   *   The render array.
   */
  protected function buildNoulAnswer(string $id, array $answer, array $question, string $card_id): array {
    $probability = (float) ($answer['noul'] ?? 0.0);
    $card = $this->answerCard($id, 'noul', $question, $card_id);
    $card['verdict'] = $this->verdict(
      match (TRUE) {
        $probability > 0.5 => $this->t('Yes'),
        $probability < 0.5 => $this->t('No'),
        default => $this->t('Undecided'),
      },
      // Code that compares with >= 0.5, as the example does, says yes.
      $probability === 0.5 ? $this->t('50 / 50 · counts as yes at 0.50') : $this->t('@percent% likely', ['@percent' => round(max($probability, 1 - $probability) * 100)]),
    );
    $yes = self::percent($probability);
    $card['split'] = [
      '#type' => 'inline_template',
      '#template' => '<div class="aie-decision__split" role="img" aria-label="{{ label }}"><span class="aie-decision__split-yes" style="width: {{ yes }}%"></span><span class="aie-decision__split-no" style="width: {{ no }}%"></span><span class="aie-decision__mark" style="left: 50%" title="{{ mark }}" data-aie-decision-mark></span></div><div class="aie-decision__split-labels"><span>{{ yes_label }}</span><span>{{ no_label }}</span></div>',
      '#context' => [
        'label' => $this->t('Yes @yes, No @no', [
          '@yes' => self::formatProbability($probability),
          '@no' => self::formatProbability(1 - $probability),
        ]),
        'yes' => $yes,
        'no' => round(100 - $yes, 2),
        'mark' => $this->t('Your threshold'),
        'yes_label' => $this->t('Yes @value', ['@value' => self::formatProbability($probability)]),
        'no_label' => $this->t('No @value', ['@value' => self::formatProbability(1 - $probability)]),
      ],
    ];
    // Only the script moves the threshold, so it shows it.
    $outcome = $probability >= 0.5 ? $this->t('yes') : $this->t('no');
    $card['threshold'] = [
      '#type' => 'inline_template',
      '#template' => '<div class="aie-decision__threshold" data-aie-decision-threshold="{{ probability }}" data-yes="{{ yes }}" data-no="{{ no }}" hidden><label for="{{ id }}">{{ label }}</label><input id="{{ id }}" type="range" min="5" max="95" step="5" value="50"><output for="{{ id }}">0.50</output><span class="aie-decision__threshold-text">{{ text }}</span></div>',
      '#context' => [
        'id' => $card_id . '-threshold',
        'probability' => $probability,
        'yes' => $this->t('yes'),
        'no' => $this->t('no'),
        'label' => $this->t('Your threshold'),
        'text' => $this->t('At this threshold your code would treat the answer as @outcome.', [
          '@outcome' => Markup::create('<b data-aie-decision-outcome>' . Html::escape((string) $outcome) . '</b>'),
        ]),
      ],
    ];
    return $card;
  }

  /**
   * Builds the card of a choice answer, options ranked best first.
   *
   * @param string $id
   *   The question ID.
   * @param array $answer
   *   The answer, as ChoiceAnswer::toArray() returns it.
   * @param array $question
   *   The question definition.
   * @param string $card_id
   *   A unique ID for the card.
   *
   * @return array
   *   The render array.
   */
  protected function buildChoiceAnswer(string $id, array $answer, array $question, string $card_id): array {
    $probabilities = array_map('floatval', (array) ($answer['probabilities'] ?? []));
    arsort($probabilities, SORT_NUMERIC);
    $choice = (string) ($answer['choice'] ?? array_key_first($probabilities));
    $criteria = (array) ($question['criteria'] ?? []);
    $card = $this->answerCard($id, 'choice', $question, $card_id, $answer['confidence'] ?? NULL);
    $card['verdict'] = $this->verdict($choice, self::describeCriterion($criteria[$choice] ?? NULL), TRUE);
    $bars = [];
    foreach (array_slice($probabilities, 0, self::MAX_BARS, TRUE) as $key => $probability) {
      $key = (string) $key;
      $bars[] = [
        'key' => $key,
        'description' => self::describeCriterion($criteria[$key] ?? NULL),
        'percent' => self::percent($probability),
        'value' => self::formatProbability($probability),
        'class' => $key === $choice ? 'aie-decision__hbar aie-decision__hbar--top' : 'aie-decision__hbar',
      ];
    }
    $rest = array_slice($probabilities, self::MAX_BARS, NULL, TRUE);
    $card['bars'] = [
      '#type' => 'inline_template',
      '#template' => '<div class="aie-decision__hbars">{% for bar in bars %}<div class="{{ bar.class }}"><span class="aie-decision__hbar-label"><span class="aie-decision__key">{{ bar.key }}</span>{% if bar.description %}<span class="aie-decision__hbar-text">{{ bar.description }}</span>{% endif %}</span><span class="aie-bar__track" role="img" aria-label="{{ bar.key }}: {{ bar.value }}"><span class="aie-bar__fill" style="width: {{ bar.percent }}%"></span></span><span class="aie-decision__hbar-value">{{ bar.value }}</span></div>{% endfor %}{% if more %}<p class="aie-decision__hint">{{ more }}</p>{% endif %}</div>',
      '#context' => [
        'bars' => $bars,
        'more' => $rest ? $this->formatPlural(count($rest), '1 more option, together @sum', '@count more options, together @sum', [
          '@sum' => self::formatProbability(array_sum($rest)),
        ]) : '',
      ],
    ];
    return $card;
  }

  /**
   * Builds the card of a score answer: the levels and the expected level.
   *
   * @param string $id
   *   The question ID.
   * @param array $answer
   *   The answer, as ScoreAnswer::toArray() returns it.
   * @param array $question
   *   The question definition.
   * @param string $card_id
   *   A unique ID for the card.
   *
   * @return array
   *   The render array.
   */
  protected function buildScoreAnswer(string $id, array $answer, array $question, string $card_id): array {
    $probabilities = array_values(array_map('floatval', (array) ($answer['probabilities'] ?? [])));
    $legend = array_values((array) ($answer['legend'] ?? $question['criteria'] ?? []));
    $levels = count($probabilities);
    $score = (float) ($answer['score'] ?? 0.0);
    $top = $probabilities ? (int) array_search(max($probabilities), $probabilities, TRUE) : 0;
    $card = $this->answerCard($id, 'score', $question, $card_id, $answer['confidence'] ?? NULL);
    $card['verdict'] = $this->verdict(number_format($score, 2), $this->t('of @max · most likely “@level”', [
      '@max' => max(0, $levels - 1),
      '@level' => self::describeCriterion($legend[$top] ?? NULL) ?: $top,
    ]));
    $columns = [];
    $spoken = [];
    foreach ($probabilities as $level => $probability) {
      $columns[] = [
        'level' => $level,
        'description' => self::describeCriterion($legend[$level] ?? NULL),
        'percent' => self::percent($probability),
        'value' => self::formatProbability($probability),
        'class' => $level === $top ? 'aie-decision__col aie-decision__col--top' : 'aie-decision__col',
      ];
      $spoken[] = $this->t('level @level: @value', [
        '@level' => $level,
        '@value' => self::formatProbability($probability),
      ]);
    }
    $card['levels'] = [
      '#type' => 'inline_template',
      '#template' => '<div class="aie-decision__levels" style="--aie-decision-levels: {{ count }}"><div class="aie-decision__cols" role="img" aria-label="{{ spoken }}">{% for column in columns %}<div class="{{ column.class }}"><span class="aie-decision__col-value">{{ column.value }}</span><span class="aie-decision__col-bar" style="height: {{ column.percent }}%"></span></div>{% endfor %}</div><div class="aie-decision__col-labels" aria-hidden="true">{% for column in columns %}<span><b>{{ column.level }}</b>{{ column.description }}</span>{% endfor %}</div><div class="aie-decision__expected" aria-hidden="true"><span class="aie-decision__expected-track" style="left: {{ edge }}%; right: {{ edge }}%"></span><span class="aie-decision__expected-dot" style="left: {{ dot }}%"></span></div><p class="aie-decision__expected-text">{{ expected }}</p></div>',
      '#context' => [
        'count' => max(1, $levels),
        'columns' => $columns,
        'spoken' => implode(', ', array_map('strval', $spoken)),
        'edge' => $levels ? round(50 / $levels, 2) : 0,
        'dot' => $levels ? round((0.5 + $score) / $levels * 100, 2) : 0,
        'expected' => $this->t('Expected level <b>@score</b>, weighted by probability', ['@score' => number_format($score, 2)]),
      ],
    ];
    return $card;
  }

  /**
   * Builds the card of a box answer: the edges, drawn on each image.
   *
   * @param string $id
   *   The question ID.
   * @param array $answer
   *   The answer, as BoxAnswer::toArray() returns it.
   * @param array $question
   *   The question definition.
   * @param string $card_id
   *   A unique ID for the card.
   * @param \Drupal\file\FileInterface[] $files
   *   The images the run sent, keyed by slot.
   *
   * @return array
   *   The render array.
   */
  protected function buildBoxAnswer(string $id, array $answer, array $question, string $card_id, array $files): array {
    $box = BoxAnswer::fromArray($answer);
    $card = $this->answerCard($id, 'box', $question, $card_id, $box->getConfidence());
    $card['verdict'] = $this->verdict(
      $this->t('left @left, top @top, right @right, bottom @bottom', [
        '@left' => self::formatProbability($box->getLeft()),
        '@top' => self::formatProbability($box->getTop()),
        '@right' => self::formatProbability($box->getRight()),
        '@bottom' => self::formatProbability($box->getBottom()),
      ]),
      $this->t('Edges as fractions of the image size'),
    );
    // The explorer cannot tell which image the instructions named, so the box
    // is drawn on each.
    $labels = [
      'reference' => $this->t('Reference'),
      'target' => $this->t('Target'),
    ];
    $images = [];
    foreach ($files as $slot => $file) {
      $size = self::imageSize($file);
      $pixels = $size ? $box->toPixels($size[0], $size[1]) : NULL;
      $images[] = [
        'src' => $this->runManager()->fileUrl($file),
        'alt' => $file->getFilename(),
        'caption' => $pixels ? $this->t('@image: left @left, top @top, right @right, bottom @bottom px', [
          '@image' => $labels[$slot] ?? $slot,
          '@left' => $pixels['left'],
          '@top' => $pixels['top'],
          '@right' => $pixels['right'],
          '@bottom' => $pixels['bottom'],
        ]) : ($labels[$slot] ?? $slot),
      ];
    }
    if ($images) {
      $card['images'] = [
        '#type' => 'inline_template',
        '#template' => '<div class="aie-decision__boxes">{% for image in images %}<figure class="aie-decision__box-figure"><span class="aie-decision__box-frame"><img src="{{ image.src }}" alt="{{ image.alt }}" loading="lazy"><span class="aie-decision__box" style="left: {{ left }}%; top: {{ top }}%; width: {{ width }}%; height: {{ height }}%"></span></span><figcaption>{{ image.caption }}</figcaption></figure>{% endfor %}</div>',
        '#context' => [
          'images' => $images,
          'left' => self::percent($box->getLeft()),
          'top' => self::percent($box->getTop()),
          'width' => round(self::percent($box->getRight()) - self::percent($box->getLeft()), 2),
          'height' => round(self::percent($box->getBottom()) - self::percent($box->getTop()), 2),
        ],
      ];
    }
    return $card;
  }

  /**
   * Reads an image's width and height without raising warnings.
   *
   * @param \Drupal\file\FileInterface $file
   *   The image file.
   *
   * @return int[]|null
   *   The width and height in pixels, or NULL when they cannot be read.
   */
  protected static function imageSize(FileInterface $file): ?array {
    set_error_handler(static fn (): bool => TRUE);
    try {
      $size = getimagesize($file->getFileUri());
    }
    finally {
      restore_error_handler();
    }
    return is_array($size) && $size[0] > 0 && $size[1] > 0 ? [(int) $size[0], (int) $size[1]] : NULL;
  }

  /**
   * Builds the card of a question the model declined to answer.
   *
   * @param string $id
   *   The question ID.
   * @param array $question
   *   The question definition.
   * @param string $card_id
   *   A unique ID for the card.
   *
   * @return array
   *   The render array.
   */
  protected function buildRefusal(string $id, array $question, string $card_id): array {
    $card = $this->answerCard($id, (string) ($question['type'] ?? RefusalAnswer::TYPE), $question, $card_id);
    $card['#attributes']['class'][] = 'aie-decision__answer--refused';
    $card['verdict'] = $this->verdict($this->t('Refused'), $this->t('The model declined this question, so there is no answer.'));
    return $card;
  }

  /**
   * Builds the frame of an answer card: type, question ID and question.
   *
   * @param string $id
   *   The question ID.
   * @param string $type
   *   The question type.
   * @param array $question
   *   The question definition.
   * @param string $card_id
   *   A unique ID for the card.
   * @param mixed $confidence
   *   The confidence of the answer, if it has one.
   *
   * @return array
   *   The render array.
   */
  protected function answerCard(string $id, string $type, array $question, string $card_id, mixed $confidence = NULL): array {
    $card = [
      '#type' => 'html_tag',
      '#tag' => 'article',
      '#attributes' => [
        'class' => ['aie-decision__answer'],
        'aria-labelledby' => $card_id . '-id',
      ],
      'head' => [
        '#type' => 'inline_template',
        '#template' => '<div class="aie-decision__answer-head"><span class="aie-decision__type">{{ type }}</span><span class="aie-decision__qid" id="{{ card_id }}-id">{{ id }}</span>{% if confidence is not null %}<span class="aie-grow"></span><span class="aie-decision__confidence">{{ confidence_label }} <b>{{ confidence }}</b></span>{% endif %}</div>',
        '#context' => [
          'type' => self::typeLabel($type),
          'id' => $id,
          'card_id' => $card_id,
          'confidence' => is_numeric($confidence) ? self::formatProbability((float) $confidence) : NULL,
          'confidence_label' => $this->t('Confidence'),
        ],
      ],
    ];
    if (isset($question['instructions'])) {
      $card['question'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => self::instructionsMarkup($question['instructions']),
        '#attributes' => ['class' => ['aie-decision__question']],
      ];
    }
    return $card;
  }

  /**
   * Builds the verdict line of an answer card.
   *
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup $main
   *   The answer.
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup $sub
   *   What qualifies it.
   * @param bool $key
   *   Whether the answer is a key, shown in a monospace font.
   *
   * @return array
   *   The render array.
   */
  protected function verdict(string|TranslatableMarkup $main, string|TranslatableMarkup $sub, bool $key = FALSE): array {
    return [
      '#type' => 'inline_template',
      '#template' => '<div class="aie-decision__verdict"><span class="{{ class }}">{{ main }}</span>{% if sub %}<span class="aie-decision__verdict-sub">{{ sub }}</span>{% endif %}</div>',
      '#context' => [
        'class' => $key ? 'aie-decision__verdict-main aie-decision__verdict-main--key' : 'aie-decision__verdict-main',
        'main' => $main,
        'sub' => $sub,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunCode(ExplorerRunInterface $run): ?string {
    $input = $run->getInput();
    $questions = (array) ($input['questions'] ?? []);
    $code = (new CodeExample())
      ->use(DecisionInput::class)
      ->line('$state = @0;', $input['state'] ?? '')
      ->line('$questions = @0;', $questions)
      ->blank()
      ->provider($run->getProvider(), $this->runProviderConfiguration($run));
    $files = [];
    foreach ($this->runImages($run) as $slot => $file) {
      $code->file(ImageFile::class, $file->getFilename(), (string) $file->getMimeType(), $slot);
      $files[] = '$' . $slot;
    }
    if ($files) {
      $code->comment('Images are judged with the state, in this order.');
      $code->line('$input = new DecisionInput($state, $questions, [' . implode(', ', $files) . ']);');
    }
    else {
      $code->line('$input = new DecisionInput($state, $questions);');
    }
    $code->line('$response = $provider->decision($input, @0, @1)->getNormalized();', $run->getModel(), ['my_module'])
      ->blank()
      ->comment('Keep thresholds and other policy in your own code.');
    if ($this->runMayRefuse($run)) {
      $code->comment('This model may refuse a question: check $response->isRefused($id) first, because the typed getters throw AiDecisionRefusedException for it.');
    }
    $used = ['state', 'questions', 'provider', 'input', 'response', 'this', 'reference', 'target'];
    foreach ($questions as $id => $question) {
      $variable = self::variableName((string) $id, $used);
      $used[] = $variable;
      $line = match ($question['type'] ?? '') {
        'noul' => '$' . $variable . ' = $response->getNoul(@0)->getProbability() >= 0.5;',
        'choice' => '$' . $variable . ' = $response->getChoice(@0)->getChoice();',
        'score' => '$' . $variable . ' = $response->getScore(@0)->getScore();',
        'box' => '$' . $variable . ' = $response->getBox(@0)->getBox();',
        default => '$' . $variable . ' = $response->getAnswer(@0);',
      };
      $code->line($line, (string) $id);
    }
    return $code->render();
  }

  /**
   * Whether the model of a run may refuse questions, or did.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run.
   *
   * @return bool
   *   TRUE when the run has a refusal or the model declares refusals.
   */
  protected function runMayRefuse(ExplorerRunInterface $run): bool {
    $types = array_column((array) ($run->getOutput()['answers'] ?? []), 'type');
    if (in_array(RefusalAnswer::TYPE, $types, TRUE)) {
      return TRUE;
    }
    try {
      $provider = $this->providerManager->createInstance((string) $run->getProvider());
      $plugin = $provider instanceof ProviderProxy ? $provider->getPlugin() : $provider;
      return $plugin instanceof DecisionInterface && $plugin->getDecisionCapabilities((string) $run->getModel())->has(AiModelCapability::DecisionRefusals);
    }
    catch (\Throwable) {
      // The provider is gone; the example works without the hint.
      return FALSE;
    }
  }

  /**
   * Builds the switch between answers, JSON and code in the results head.
   *
   * @return array
   *   The render array, shown once the script runs.
   */
  protected function answerViewSwitch(): array {
    return ExplorerUi::viewSwitch('decision-result', $this->t('Answer view'), [
      'answers' => $this->t('Answers'),
      'json' => $this->t('JSON'),
      'code' => $this->t('Code'),
    ], ['class' => ['aie-decision__seg']]);
  }

  /**
   * Builds a section title with things next to it.
   *
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup $title
   *   The title.
   * @param array $extra
   *   Render arrays shown after the title.
   *
   * @return array
   *   The render array.
   */
  protected function sectionHead(string|TranslatableMarkup $title, array $extra = []): array {
    return ExplorerUi::sectionTitle($title, $extra, ['class' => ['aie-decision__head']]);
  }

  /**
   * Returns the providers that failed to load and might take decisions.
   *
   * @return string[]
   *   Provider labels keyed by provider ID.
   */
  protected function failedProviders(): array {
    $failed = [];
    try {
      foreach ($this->availability?->getFailures() ?? [] as $id => $failure) {
        // A provider that threw early has not said what it supports.
        if (!$failure['operation_types'] || in_array('decision', $failure['operation_types'], TRUE)) {
          $failed[$id] = $failure['label'];
        }
      }
    }
    catch (\Throwable) {
      // The warning is a courtesy; the explorer works without it.
    }
    return $failed;
  }

  /**
   * Returns the images a run sent, keyed by slot, reference first.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run.
   *
   * @return \Drupal\file\FileInterface[]
   *   The files.
   */
  protected function runImages(ExplorerRunInterface $run): array {
    $fids = array_map('intval', (array) ($run->getInput()['images'] ?? []));
    $files = [];
    foreach ($run->getFiles() as $file) {
      $slot = array_search((int) $file->id(), $fids, TRUE);
      if (is_string($slot)) {
        $files[$slot] = $file;
      }
    }
    $ordered = [];
    foreach (self::IMAGES as $slot) {
      if (isset($files[$slot])) {
        $ordered[$slot] = $files[$slot];
      }
    }
    return $ordered;
  }

  /**
   * Reads a request that is still being written, for the model check.
   *
   * A question without instructions yet, such as one just added, still
   * counts with its type and criteria; other broken questions are left out.
   *
   * @param string $state_raw
   *   The state as typed.
   * @param string $questions_raw
   *   The questions as typed.
   * @param int $images
   *   How many images are picked; placeholders stand in for them, so the
   *   model's image support and file limit are checked.
   *
   * @return array
   *   The number of questions and the request, or NULL when nothing parses.
   */
  protected static function draftInput(string $state_raw, string $questions_raw, int $images = 0): array {
    try {
      $state = self::parseState($state_raw);
    }
    catch (\InvalidArgumentException) {
      // It looks like JSON, so it is meant to have fields.
      $state = [];
    }
    $decoded = json_decode(trim($questions_raw), TRUE);
    if (!is_array($decoded)) {
      return [0, NULL];
    }
    $questions = [];
    foreach ($decoded as $id => $definition) {
      if (!is_array($definition) || trim((string) $id) === '') {
        continue;
      }
      if (($definition['instructions'] ?? '') === '') {
        $definition['instructions'] = '…';
      }
      try {
        $questions[$id] = QuestionFactory::fromArray($definition);
      }
      catch (\InvalidArgumentException) {
        // Left out until it is valid.
      }
    }
    $files = [];
    for ($i = 1; $i <= $images; $i++) {
      $files[] = new ImageFile('image', 'image/png', 'image-' . $i . '.png');
    }
    try {
      return [count($decoded), $questions ? new DecisionInput($state, $questions, $files) : NULL];
    }
    catch (\InvalidArgumentException) {
      return [count($decoded), NULL];
    }
  }

  /**
   * Counts the image slots with a file picked, from the submitted input.
   *
   * Slots of a model that does not read images are disabled in the browser,
   * so they are not sent and not counted.
   *
   * @param array $input
   *   The user input of the form.
   *
   * @return int
   *   The number of picked images.
   */
  protected static function countPickedImages(array $input): int {
    $count = 0;
    foreach (array_keys(self::IMAGES) as $key) {
      $value = is_array($input[$key] ?? NULL) ? $input[$key] : [];
      $choice = (string) ($value['choice'] ?? '');
      $count += (int) match (TRUE) {
        str_starts_with($choice, 'recent:') => TRUE,
        $choice === 'upload' => trim(implode(' ', (array) ($value['upload']['fids'] ?? ''))) !== '',
        $choice === 'media' => !empty($value['media']),
        default => FALSE,
      };
    }
    return $count;
  }

  /**
   * Parses the state: JSON when it looks like JSON, otherwise plain text.
   *
   * @param string $raw
   *   The state as typed.
   *
   * @return string|array
   *   The state.
   *
   * @throws \InvalidArgumentException
   *   When the state looks like JSON but does not decode.
   */
  public static function parseState(string $raw): string|array {
    $trimmed = trim($raw);
    if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
      $decoded = json_decode($trimmed, TRUE);
      if (!is_array($decoded)) {
        throw new \InvalidArgumentException(json_last_error_msg());
      }
      return $decoded;
    }
    return $raw;
  }

  /**
   * Parses the questions: a JSON object of definitions keyed by ID.
   *
   * @param string $raw
   *   The questions as typed.
   *
   * @return array
   *   The question definitions, normalized, keyed by ID.
   *
   * @throws \InvalidArgumentException
   *   When the JSON or a definition is not valid.
   */
  public static function parseQuestions(string $raw): array {
    $trimmed = trim($raw);
    $decoded = json_decode($trimmed, TRUE);
    // The form error shows these messages to the user, so they are
    // translated. They are plain text and escaped where they are shown, so
    // escaped placeholders are decoded. The JSON error comes from PHP.
    if (!is_array($decoded) || ($trimmed[0] ?? '') !== '{') {
      $message = $trimmed === '' || is_array($decoded) ? (string) new TranslatableMarkup('Use a JSON object keyed by question ID.') : json_last_error_msg();
      throw new \InvalidArgumentException($message);
    }
    if (!$decoded) {
      $message = (string) new TranslatableMarkup('Add at least one question.');
      throw new \InvalidArgumentException($message);
    }
    $questions = [];
    foreach ($decoded as $id => $definition) {
      if (trim((string) $id) === '') {
        $message = (string) new TranslatableMarkup('Every question needs an ID.');
        throw new \InvalidArgumentException($message);
      }
      if (!is_array($definition)) {
        $message = Html::decodeEntities((string) new TranslatableMarkup('Question "@id" must be an object with a type and instructions.', ['@id' => $id]));
        throw new \InvalidArgumentException($message);
      }
      try {
        $questions[$id] = QuestionFactory::fromArray($definition)->toArray();
      }
      catch (\InvalidArgumentException $e) {
        $message = Html::decodeEntities((string) new TranslatableMarkup('Question "@id": @message', [
          '@id' => $id,
          '@message' => $e->getMessage(),
        ]));
        throw new \InvalidArgumentException($message, 0, $e);
      }
    }
    return $questions;
  }

  /**
   * Formats a state for the state field.
   *
   * @param mixed $state
   *   Plain text or an array.
   *
   * @return string
   *   The text, or pretty printed JSON.
   */
  protected static function encodeState(mixed $state): string {
    return is_array($state) ? self::encodeJson($state) : (string) $state;
  }

  /**
   * Formats question definitions for the questions field.
   *
   * @param array $questions
   *   The definitions keyed by ID.
   *
   * @return string
   *   Pretty printed JSON.
   */
  protected static function encodeQuestions(array $questions): string {
    $objects = [];
    foreach ($questions as $id => $definition) {
      try {
        // Keeps choice options an object even when the keys look like a list.
        $objects[$id] = QuestionFactory::fromArray((array) $definition)->jsonSerialize();
      }
      catch (\InvalidArgumentException) {
        $objects[$id] = $definition;
      }
    }
    return self::encodeJson((object) $objects);
  }

  /**
   * Encodes a value as JSON indented by two spaces, like the script does.
   *
   * @param mixed $value
   *   The value.
   *
   * @return string
   *   The JSON.
   */
  protected static function encodeJson(mixed $value): string {
    $json = (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);
    // JSON strings cannot hold line breaks, so every leading space indents.
    return (string) preg_replace_callback('/^( {4})+/m', fn (array $match): string => str_repeat(' ', intdiv(strlen($match[0]), 2)), $json);
  }

  /**
   * Returns a short text for a state, for the run card.
   *
   * @param string|array $state
   *   The state.
   *
   * @return string
   *   The text, or the named fields with their values.
   */
  protected static function summarizeState(string|array $state): string {
    if (is_string($state)) {
      return Unicode::truncate(trim(preg_replace('/\s+/', ' ', $state) ?? ''), 200, TRUE, TRUE);
    }
    $parts = [];
    self::collectFields($state, '', $parts);
    return Unicode::truncate(preg_replace('/\s+/', ' ', implode(' · ', $parts)) ?? '', 200, TRUE, TRUE);
  }

  /**
   * Collects the named fields of a state with their values.
   *
   * @param array $state
   *   The state, or a part of it.
   * @param string $prefix
   *   The path of that part.
   * @param string[] $parts
   *   The fields found so far, as "path: value".
   */
  protected static function collectFields(array $state, string $prefix, array &$parts): void {
    foreach ($state as $key => $value) {
      if (count($parts) >= 6) {
        return;
      }
      $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;
      if (is_array($value)) {
        self::collectFields($value, $path, $parts);
      }
      elseif (is_scalar($value)) {
        $parts[] = $path . ': ' . (is_bool($value) ? ($value ? 'true' : 'false') : $value);
      }
    }
  }

  /**
   * Builds the markup of instructions: backtick references as chips.
   *
   * @param mixed $instructions
   *   Text, or structured instructions.
   *
   * @return \Drupal\Core\Render\Markup
   *   Escaped markup.
   */
  protected static function instructionsMarkup(mixed $instructions): Markup {
    if (!is_string($instructions)) {
      return Markup::create('<code class="aie-decision__structured">' . Html::escape(self::encodeJson($instructions)) . '</code>');
    }
    $markup = '';
    foreach (explode('`', $instructions) as $index => $part) {
      if ($part === '') {
        continue;
      }
      $markup .= $index % 2 ? '<code class="aie-decision__ref">' . Html::escape($part) . '</code>' : Html::escape($part);
    }
    return Markup::create($markup);
  }

  /**
   * Returns the text of a criterion: its description, or JSON if structured.
   *
   * @param mixed $criterion
   *   A description, an array or NULL.
   *
   * @return string
   *   The text, empty for none.
   */
  protected static function describeCriterion(mixed $criterion): string {
    if (is_array($criterion)) {
      foreach (['what', 'label', 'description'] as $key) {
        if (isset($criterion[$key]) && is_string($criterion[$key]) && $criterion[$key] !== '') {
          return $criterion[$key];
        }
      }
      return (string) json_encode($criterion, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    return is_scalar($criterion) ? (string) $criterion : '';
  }

  /**
   * Describes a model's known limits.
   *
   * @param \Drupal\ai\OperationType\Decision\Value\DecisionCapabilities $profile
   *   What the model declares.
   * @param bool $reads_images
   *   Whether the model reads images.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup
   *   The limits in one or two sentences.
   */
  protected static function describeLimits(DecisionCapabilities $profile, bool $reads_images): TranslatableMarkup {
    $limits = self::describeMaximums($profile, $reads_images);
    if ($profile->has(AiModelCapability::DecisionChoice) && $profile->minChoiceOptions !== NULL) {
      return new TranslatableMarkup('@limits At least @min options per choice question.', [
        '@limits' => $limits,
        '@min' => $profile->minChoiceOptions,
      ]);
    }
    return $limits;
  }

  /**
   * Describes a model's known maximums.
   *
   * @param \Drupal\ai\OperationType\Decision\Value\DecisionCapabilities $profile
   *   What the model declares.
   * @param bool $reads_images
   *   Whether the model reads images.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup
   *   The maximums in one or two sentences.
   */
  protected static function describeMaximums(DecisionCapabilities $profile, bool $reads_images): TranslatableMarkup {
    $known = [];
    $unknown = [];
    if ($profile->has(AiModelCapability::DecisionChoice)) {
      if ($profile->maxChoiceOptions !== NULL) {
        $known[] = (string) new PluralTranslatableMarkup($profile->maxChoiceOptions, '1 choice option', '@count choice options');
      }
      else {
        $unknown[] = (string) new TranslatableMarkup('choice options');
      }
    }
    if ($profile->has(AiModelCapability::DecisionScore)) {
      if ($profile->maxScoreLevels !== NULL) {
        $known[] = (string) new PluralTranslatableMarkup($profile->maxScoreLevels, '1 score level', '@count score levels');
      }
      else {
        $unknown[] = (string) new TranslatableMarkup('score levels');
      }
    }
    if ($profile->maxQuestions !== NULL) {
      $known[] = (string) new PluralTranslatableMarkup($profile->maxQuestions, '1 question per request', '@count questions per request');
    }
    else {
      $unknown[] = (string) new TranslatableMarkup('questions per request');
    }
    if ($reads_images) {
      if ($profile->maxFiles !== NULL) {
        $known[] = (string) new PluralTranslatableMarkup($profile->maxFiles, '1 image', '@count images');
      }
      else {
        $unknown[] = (string) new TranslatableMarkup('images');
      }
    }
    $args = [
      '@known' => implode(', ', $known),
      '@unknown' => implode(', ', $unknown),
    ];
    if (!$reads_images) {
      return match (TRUE) {
        $known && $unknown => new TranslatableMarkup('Up to @known. Not declared, so checked by the provider: @unknown. Images: not supported.', $args),
        (bool) $known => new TranslatableMarkup('Up to @known. Images: not supported.', $args),
        default => new TranslatableMarkup('Limits not declared, so checked by the provider: @unknown. Images: not supported.', $args),
      };
    }
    return match (TRUE) {
      $known && $unknown => new TranslatableMarkup('Up to @known. Not declared, so checked by the provider: @unknown.', $args),
      (bool) $known => new TranslatableMarkup('Up to @known.', $args),
      default => new TranslatableMarkup('Limits not declared, so checked by the provider: @unknown.', $args),
    };
  }

  /**
   * Returns the labels of the features questions can need, in display order.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup[]
   *   Labels keyed by capability value.
   */
  protected static function needLabels(): array {
    return [
      AiModelCapability::DecisionNoul->value => new TranslatableMarkup('Yes / No questions'),
      AiModelCapability::DecisionChoice->value => new TranslatableMarkup('Choice questions'),
      AiModelCapability::DecisionScore->value => new TranslatableMarkup('Score questions'),
      AiModelCapability::DecisionMultipleQuestions->value => new TranslatableMarkup('Several questions'),
      AiModelCapability::DecisionStructuredState->value => new TranslatableMarkup('Named state fields'),
      AiModelCapability::DecisionStructuredInstructions->value => new TranslatableMarkup('Structured instructions'),
      AiModelCapability::DecisionNoulCriteria->value => new TranslatableMarkup('Yes / No criteria'),
      AiModelCapability::DecisionStructuredNoulCriteria->value => new TranslatableMarkup('Structured yes / no criteria'),
      AiModelCapability::DecisionChoiceDescriptions->value => new TranslatableMarkup('Choice descriptions'),
      AiModelCapability::DecisionStructuredChoiceDescriptions->value => new TranslatableMarkup('Structured choice descriptions'),
      AiModelCapability::DecisionStructuredScoreLevels->value => new TranslatableMarkup('Structured score levels'),
      AiModelCapability::DecisionImageFiles->value => new TranslatableMarkup('Images'),
      AiModelCapability::DecisionBox->value => new TranslatableMarkup('Box questions'),
    ];
  }

  /**
   * Returns the label of a question type.
   *
   * @param string $type
   *   The type: noul, choice, score or box.
   *
   * @return string|\Drupal\Core\StringTranslation\TranslatableMarkup
   *   The label.
   */
  protected static function typeLabel(string $type): string|TranslatableMarkup {
    return match ($type) {
      'noul' => new TranslatableMarkup('Yes / No'),
      'choice' => new TranslatableMarkup('Choice'),
      'score' => new TranslatableMarkup('Score'),
      'box' => new TranslatableMarkup('Box'),
      RefusalAnswer::TYPE => new TranslatableMarkup('Refused'),
      default => $type,
    };
  }

  /**
   * Returns a PHP variable name for a question ID.
   *
   * @param string $id
   *   The question ID.
   * @param string[] $used
   *   Names already taken.
   *
   * @return string
   *   A name without the dollar sign.
   */
  protected static function variableName(string $id, array $used): string {
    $name = strtolower(trim((string) preg_replace('/[^A-Za-z0-9_]+/', '_', $id), '_'));
    if ($name === '' || ctype_digit($name[0])) {
      $name = 'answer_' . $name;
    }
    $name = rtrim($name, '_');
    $candidate = $name;
    for ($suffix = 2; in_array($candidate, $used, TRUE); $suffix++) {
      $candidate = $name . '_' . $suffix;
    }
    return $candidate;
  }

  /**
   * Formats a probability with two decimals.
   */
  protected static function formatProbability(float $value): string {
    return number_format($value, 2);
  }

  /**
   * Turns a probability into a width in percent.
   */
  protected static function percent(float $value): float {
    return round(max(0.0, min(1.0, $value)) * 100, 2);
  }

  /**
   * {@inheritdoc}
   */
  protected function supportsArchiveExport(): bool {
    return TRUE;
  }

  /**
   * {@inheritdoc}
   *
   * This explorer brings its own Import dialog, so the shared one is left
   * out and the archive field is added to that dialog instead.
   */
  protected function supportsImportExport(): bool {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  protected function archiveFileKeys(): array {
    return ['images.reference' => 'image', 'images.target' => 'image'];
  }

  /**
   * {@inheritdoc}
   *
   * The JSON export lists the images by name, and may carry them as base64.
   * The archive keeps the same shape and adds the path of each image in the
   * archive, so one reader takes both.
   */
  protected function exportArchiveInput(ExplorerRunInterface $run, array $input, array &$files): array {
    $exported = $this->exportInput($run, $input);
    $entries = [];
    $index = 0;
    foreach ($this->runImages($run) as $file) {
      $contents = self::fileContents($file);
      if ($contents === NULL) {
        continue;
      }
      $path = ExplorerRunArchive::INPUT_DIRECTORY . $index++ . '-' . self::archiveFileName($file);
      $files[$path] = $contents;
      $entries[] = [
        'path' => $path,
        'filename' => (string) $file->getFilename(),
        'mime_type' => (string) $file->getMimeType(),
      ];
    }
    $exported['files'] = $entries;
    return $exported;
  }

}
