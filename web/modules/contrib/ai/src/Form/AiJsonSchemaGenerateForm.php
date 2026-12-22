<?php

declare(strict_types=1);

namespace Drupal\ai\Form;

use Drupal\Component\Utility\Html;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\CloseDialogCommand;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\Utility\Error;
use Drupal\ai\Ajax\JsonSchemaSetValueCommand;
use Drupal\ai\Service\JsonSchemaGenerator\JsonSchemaGeneratorInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Writes a JSON schema with AI, shown in a dialog from an ai_json_schema field.
 *
 * Two steps: describe the answer, then check the generated schema as a list
 * of fields or as JSON, ask for changes, and use it.
 */
final class AiJsonSchemaGenerateForm extends FormBase {

  /**
   * The ID of the wrapper the AJAX buttons replace.
   */
  private const WRAPPER = 'ai-json-schema-generate';

  public function __construct(
    protected JsonSchemaGeneratorInterface $generator,
    protected EntityTypeBundleInfoInterface $bundleInfo,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = new static(
      $container->get('ai.json_schema_generator'),
      $container->get('entity_type.bundle.info'),
    );
    $form->setLoggerFactory($container->get('logger.factory'));
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ai_json_schema_generate';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#prefix'] = '<div id="' . self::WRAPPER . '">';
    $form['#suffix'] = '</div>';
    $form['#attached']['library'][] = 'ai/json_schema_generate';
    $form['#attributes']['class'][] = 'ai-json-schema-generate';

    $form['target'] = [
      '#type' => 'hidden',
      '#default_value' => (string) $this->getRequest()->query->get('target', ''),
    ];
    // Whether the field that opened this offers its last answer as a start.
    if ($form_state->get('has_answer') === NULL) {
      $form_state->set('has_answer', (bool) $this->getRequest()->query->get('answer'));
    }
    $form['messages'] = ['#type' => 'status_messages', '#weight' => -100];
    $schema = $form_state->get('schema');
    if ($schema) {
      return $this->buildResult($form, $form_state, $schema);
    }
    return $this->buildDescribe($form, $form_state);
  }

  /**
   * Builds the step that asks what the answer should contain.
   */
  protected function buildDescribe(array $form, FormStateInterface $form_state): array {
    $form['intro'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Describe the answer you want in plain words. AI writes the JSON schema, and you check it before it is used.'),
      '#attributes' => ['class' => ['ai-json-schema-generate__intro']],
    ];
    $form['description'] = [
      '#type' => 'textarea',
      '#title' => $this->t('What should the answer contain?'),
      '#description' => $this->t('Name each field, say what kind of value it holds and which ones are always needed.'),
      '#rows' => 5,
      '#required' => TRUE,
      '#default_value' => $form_state->get('description') ?? '',
    ];
    $options = [
      'description' => $this->t('Only the description'),
      'current' => $this->t('The current schema'),
    ];
    if ($form_state->get('has_answer')) {
      $options['answer'] = $this->t('The last answer');
    }
    $options['example'] = $this->t('An example answer');
    $bundles = $this->bundleOptions();
    if ($bundles) {
      $options['bundle'] = $this->t('The fields of a content type');
    }
    $form['start_from'] = [
      '#type' => 'select',
      '#title' => $this->t('Start from'),
      '#options' => $options,
      '#default_value' => $form_state->get('start_from') ?? 'description',
    ];
    $form['example'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Example answer'),
      '#description' => $this->t('Paste an answer you want, such as JSON the model returned before.'),
      '#rows' => 5,
      '#default_value' => $form_state->get('example') ?? '',
      '#states' => ['visible' => [':input[name="start_from"]' => ['value' => 'example']]],
    ];
    if ($bundles) {
      $form['bundle'] = [
        '#type' => 'select',
        '#title' => $this->t('Content type'),
        '#options' => $bundles,
        '#default_value' => $form_state->get('bundle'),
        '#states' => ['visible' => [':input[name="start_from"]' => ['value' => 'bundle']]],
      ];
    }
    // Filled in the browser with the value of the field that opened this.
    $form['current_schema'] = [
      '#type' => 'hidden',
      '#default_value' => $form_state->get('current_schema') ?? '',
      '#attributes' => ['data-ai-json-schema-generate-current' => ''],
    ];
    if ($form_state->get('has_answer')) {
      // Filled in the browser with the answer the field offers.
      $form['answer'] = [
        '#type' => 'hidden',
        '#default_value' => $form_state->get('answer') ?? '',
        '#attributes' => ['data-ai-json-schema-generate-answer' => ''],
      ];
    }
    $model = $this->generator->getModelLabel();
    $form['model'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $model ? $this->t('Uses @model, the default chat model.', ['@model' => $model]) : $this->t('No chat model is set up. Choose a default chat model in the AI settings.'),
      '#attributes' => ['class' => ['ai-json-schema-generate__model']],
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['generate'] = [
      '#type' => 'submit',
      '#value' => $this->t('Generate schema'),
      '#button_type' => 'primary',
      '#name' => 'generate',
      '#submit' => ['::generate'],
      '#ajax' => $this->ajax(),
      '#disabled' => !$model,
    ];
    return $form;
  }

  /**
   * Builds the step that shows the generated schema.
   */
  protected function buildResult(array $form, FormStateInterface $form_state, array $schema): array {
    $form['recap'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['ai-json-schema-generate__recap']],
      'text' => [
        '#type' => 'html_tag',
        '#tag' => 'span',
        '#value' => $form_state->get('description'),
      ],
      'edit' => [
        '#type' => 'submit',
        '#value' => $this->t('Edit'),
        '#name' => 'edit',
        '#submit' => ['::edit'],
        '#limit_validation_errors' => [],
        '#ajax' => $this->ajax(),
        '#attributes' => ['class' => ['button--small', 'link']],
      ],
    ];
    $form['views'] = [
      '#type' => 'html_tag',
      '#tag' => 'div',
      '#value' => Markup::create('<button type="button" aria-pressed="true" data-ai-json-schema-view="fields">' . $this->t('Fields') . '</button><button type="button" aria-pressed="false" data-ai-json-schema-view="json">' . $this->t('JSON') . '</button>'),
      '#attributes' => [
        'class' => ['ai-json-schema-generate__views'],
        'role' => 'group',
        'aria-label' => (string) $this->t('Show the schema as'),
      ],
    ];
    $rows = [];
    foreach ($this->generator->describeFields($schema) as $field) {
      $rows[] = [
        'class' => $field['depth'] ? ['ai-json-schema-generate__child'] : [],
        'data' => [
          [
            'data' => [
              '#type' => 'inline_template',
              '#template' => '<span class="ai-json-schema-generate__name" style="padding-left: {{ indent }}px">{{ name }}</span>{% if description %}<small>{{ description }}</small>{% endif %}',
              '#context' => [
                'indent' => $field['depth'] * 16,
                'name' => $field['name'],
                'description' => $field['description'],
              ],
            ],
          ],
          // The generator escapes the values in the label.
          ['data' => ['#markup' => $field['type']]],
          $field['required'] ? $this->t('Required') : $this->t('Can be empty'),
        ],
      ];
    }
    $form['fields'] = [
      '#type' => 'table',
      '#header' => [$this->t('Field'), $this->t('Type'), $this->t('Value')],
      '#rows' => $rows,
      '#attributes' => [
        'class' => ['ai-json-schema-generate__fields'],
        'data-ai-json-schema-panel' => 'fields',
      ],
    ];
    $form['json'] = [
      '#type' => 'html_tag',
      '#tag' => 'pre',
      '#value' => Html::escape($this->generator->encode($schema)),
      '#attributes' => [
        'class' => ['ai-json-schema-generate__json'],
        'data-ai-json-schema-panel' => 'json',
        'hidden' => 'hidden',
      ],
    ];
    $problems = $this->generator->validate($schema);
    $form['check'] = [
      '#type' => 'container',
      '#attributes' => [
        'class' => [
          'ai-json-schema-generate__check',
          $problems ? 'ai-json-schema-generate__check--invalid' : 'ai-json-schema-generate__check--valid',
        ],
      ],
      'result' => [
        '#type' => 'html_tag',
        '#tag' => 'strong',
        '#value' => $problems
          ? $this->t('Not valid for @rules yet', ['@rules' => $this->generator->getRulesLabel()])
          : $this->t('Valid for @rules', ['@rules' => $this->generator->getRulesLabel()]),
      ],
    ];
    if ($problems) {
      $form['check']['problems'] = [
        '#theme' => 'item_list',
        '#items' => $this->markupItems($problems),
      ];
    }
    $changes = (array) $form_state->get('changes');
    if ($changes) {
      $form['check']['changes'] = [
        '#theme' => 'item_list',
        '#title' => $this->formatPlural(count($changes), 'Changed to fit the rules', 'Changed to fit the rules (@count)'),
        '#items' => $this->markupItems($changes),
        '#attributes' => ['class' => ['ai-json-schema-generate__changes']],
      ];
    }
    $form['note'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Follows @rules, which most providers accept. Strict structured output needs every field listed as required, so fields that can be empty accept null instead.', ['@rules' => $this->generator->getRulesLabel()]),
      '#attributes' => ['class' => ['description']],
    ];
    $form['change'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Change something'),
      '#placeholder' => $this->t('For example: add a SKU and make colors required'),
    ];
    $form['update'] = [
      '#type' => 'submit',
      '#value' => $this->t('Update'),
      '#name' => 'update',
      '#submit' => ['::update'],
      '#ajax' => $this->ajax(),
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['retry'] = [
      '#type' => 'submit',
      '#value' => $this->t('Try again'),
      '#name' => 'retry',
      '#submit' => ['::generate'],
      '#ajax' => $this->ajax(),
    ];
    $form['actions']['use'] = [
      '#type' => 'submit',
      '#value' => $this->t('Use this schema'),
      '#button_type' => 'primary',
      '#name' => 'use',
      '#submit' => ['::useSchema'],
      '#ajax' => [
        'callback' => '::useCallback',
        'wrapper' => self::WRAPPER,
      ],
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
  }

  /**
   * Generates a schema from the description, or again with the same input.
   */
  public function generate(array &$form, FormStateInterface $form_state): void {
    if (($form_state->getTriggeringElement()['#name'] ?? '') === 'generate') {
      foreach (['description', 'start_from', 'example', 'answer', 'bundle', 'current_schema'] as $key) {
        $form_state->set($key, $form_state->getValue($key));
      }
    }
    $start_from = $form_state->get('start_from');
    $this->runGenerator($form_state, [
      'current_schema' => $start_from === 'current' ? $form_state->get('current_schema') : NULL,
      'example' => match ($start_from) {
        'example' => $form_state->get('example'),
        'answer' => $form_state->get('answer'),
        default => NULL,
      },
      'bundle' => $start_from === 'bundle' ? $form_state->get('bundle') : NULL,
    ]);
  }

  /**
   * Asks for a change to the generated schema.
   */
  public function update(array &$form, FormStateInterface $form_state): void {
    if (trim((string) $form_state->getValue('change')) === '') {
      $this->messenger()->addError($this->t('Say what to change first.'));
      $form_state->setRebuild();
      return;
    }
    $this->runGenerator($form_state, [
      'previous' => $form_state->get('schema'),
      'change' => (string) $form_state->getValue('change'),
    ]);
  }

  /**
   * Goes back to the description.
   */
  public function edit(array &$form, FormStateInterface $form_state): void {
    $form_state->set('schema', NULL);
    $form_state->setRebuild();
  }

  /**
   * Keeps the schema for the callback that hands it to the field.
   */
  public function useSchema(array &$form, FormStateInterface $form_state): void {
    $form_state->setRebuild();
  }

  /**
   * Returns the form for AJAX refreshes.
   */
  public function refresh(array &$form, FormStateInterface $form_state): array {
    return $form;
  }

  /**
   * Puts the schema into the field that opened the dialog and closes it.
   */
  public function useCallback(array &$form, FormStateInterface $form_state): AjaxResponse {
    $response = new AjaxResponse();
    $schema = $form_state->get('schema');
    $target = (string) $form_state->getValue('target');
    if ($schema && preg_match('/^[A-Za-z0-9_-]+$/', $target)) {
      $response->addCommand(new JsonSchemaSetValueCommand($target, $this->generator->encode($schema)));
    }
    $response->addCommand(new CloseDialogCommand('#drupal-modal'));
    return $response;
  }

  /**
   * Calls the generator and keeps its schema, or shows its error.
   */
  protected function runGenerator(FormStateInterface $form_state, array $context): void {
    $form_state->setRebuild();
    try {
      $changes = [];
      $schema = $this->generator->generate((string) $form_state->get('description'), array_filter($context), $changes);
      $form_state->set('schema', $schema);
      $form_state->set('changes', $changes);
    }
    catch (\Throwable $exception) {
      // The message helps the developer in the dialog; the log keeps the
      // trace, which also covers a provider that is misconfigured.
      Error::logException($this->logger('ai'), $exception);
      $this->messenger()->addError($this->t('The schema could not be written: @message', ['@message' => $exception->getMessage()]));
    }
  }

  /**
   * Returns list items for texts that the generator already escaped.
   *
   * @param string[] $texts
   *   Texts as safe HTML.
   *
   * @return array
   *   Render arrays, so the texts are not escaped a second time.
   */
  protected function markupItems(array $texts): array {
    return array_map(fn (string $text): array => ['#markup' => $text], array_values($texts));
  }

  /**
   * Returns the AJAX settings of the buttons that refresh the dialog.
   */
  protected function ajax(): array {
    return [
      'callback' => '::refresh',
      'wrapper' => self::WRAPPER,
    ];
  }

  /**
   * Returns the content types whose fields can seed a schema.
   *
   * @return array
   *   Labels keyed by "node:bundle".
   */
  protected function bundleOptions(): array {
    $options = [];
    foreach ($this->bundleInfo->getBundleInfo('node') as $bundle => $info) {
      $options['node:' . $bundle] = (string) $info['label'];
    }
    return $options;
  }

}
