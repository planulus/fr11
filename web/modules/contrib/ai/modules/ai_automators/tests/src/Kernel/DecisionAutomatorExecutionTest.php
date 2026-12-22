<?php

namespace Drupal\Tests\ai_automators\Kernel;

use Drupal\ai\Exception\AiBadRequestException;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Form\FormState;
use Drupal\ai\Enum\AiModelCapability as Capability;
use Drupal\ai\OperationType\Decision\Value\DecisionCapabilities;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\ai\Entity\AiGuardrail;
use Drupal\ai\Entity\AiGuardrailSet;
use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\ai\Exception\AiBrokenOutputException;
use Drupal\ai_decision_test\Plugin\AiProvider\TestDecisionProvider;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\AbstractLogger;

/**
 * Executes field rules against real fields with a provider-independent fixture.
 *
 * @group ai_automators
 */
#[RunTestsInSeparateProcesses]
#[Group('ai_automators')]
class DecisionAutomatorExecutionTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'file', 'key', 'token', 'text', 'filter',
    'options', 'entity_test', 'ai', 'ai_automators', 'ai_decision_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('entity_test');
    $this->installConfig(['ai']);
    $this->field('field_source', 'string_long', -1);
  }

  /**
   * Creates a real configurable field.
   */
  protected function field(string $name, string $type, int $cardinality = 1, array $settings = []): FieldConfig {
    FieldStorageConfig::create([
      'field_name' => $name,
      'entity_type' => 'entity_test',
      'type' => $type,
      'cardinality' => $cardinality,
      'settings' => $settings,
    ])->save();
    $field = FieldConfig::create([
      'field_name' => $name,
      'entity_type' => 'entity_test',
      'bundle' => 'entity_test',
    ]);
    $field->save();
    return $field;
  }

  /**
   * Builds the unchanged AI Automators configuration contract.
   */
  protected function settings(string $rule): array {
    return [
      'base_field' => 'field_source',
      'prompt' => 'Judge {{ context }}',
      'ai_provider' => 'decision_test',
      'ai_model' => 'test-model',
      'rule' => $rule,
      'field_name' => 'field_result',
      'id' => 'test_rule',
    ];
  }

  /**
   * Registers a logger that records notices with their placeholders filled.
   *
   * @return \Psr\Log\AbstractLogger
   *   The logger; its public "notices" property lists the messages.
   */
  protected function noticeLogger(): AbstractLogger {
    $logger = new class() extends AbstractLogger {

      /**
       * Logged notices.
       *
       * @var string[]
       */
      public array $notices = [];

      /**
       * {@inheritdoc}
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        if ($level === 'notice' || $level === 5) {
          $this->notices[] = strtr((string) $message, array_map('strval', array_filter($context, 'is_scalar')));
        }
      }

    };
    $this->container->get('logger.factory')->addLogger($logger);
    return $logger;
  }

  /**
   * Saves a guardrail set that stops on a RegEx match in one phase.
   */
  protected function blockingSet(string $pattern, string $phase): void {
    AiGuardrail::create([
      'id' => 'block',
      'label' => 'Block',
      'description' => '',
      'guardrail' => 'regexp_guardrail',
      'guardrail_settings' => ['regexp_pattern' => $pattern],
    ])->save();
    AiGuardrailSet::create([
      'id' => 'block',
      'label' => 'Block',
      'description' => '',
      'stop_threshold' => 1,
      'pre_generate_guardrails' => ['plugin_id' => $phase === 'pre' ? ['block'] : []],
      'post_generate_guardrails' => ['plugin_id' => $phase === 'post' ? ['block'] : []],
    ])->save();
  }

  /**
   * Boolean requests use each delta, respect cardinality and retain metadata.
   */
  public function testBooleanDeltasCardinalityAndMetadata(): void {
    $field = $this->field('field_result', 'boolean', 2);
    $entity = EntityTest::create(['name' => 'Title', 'field_source' => ['First item', 'Second item', 'Third item']]);
    $captured = [];
    $this->container->get('event_dispatcher')->addListener(PreGenerateResponseEvent::EVENT_NAME, static function ($event) use (&$captured): void {
      $captured[] = $event->getInput();
    });
    $this->container->get('state')->set('ai_decision_test.answers', [
      ['answer' => ['type' => 'noul', 'noul' => 0.1]],
      ['answer' => ['type' => 'noul', 'noul' => 0.9]],
      ['answer' => ['type' => 'noul', 'noul' => 0.9]],
    ]);
    $this->container->get('ai_automator.rule_runner')->generateResponse($entity, $field, $this->settings('decision_boolean'));
    $requests = $this->container->get('state')->get('ai_decision_test.requests');
    // Items beyond the field cardinality are not asked.
    $this->assertSame(['First item', 'Second item'], array_column(array_column($requests, 'state'), 'content'));
    $this->assertSame('Judge Second item', $requests[1]['questions']['answer']['instructions']);
    $this->assertSame([FALSE, TRUE], array_map('boolval', array_column($entity->get('field_result')->getValue(), 'value')));
    $context = $captured[0]->getRequestMetadataValue('entity_context');
    $this->assertSame('entity_test', $context['entity_type']);
    $this->assertSame('test_rule', $context['automator_id']);
  }

  /**
   * Boolean answers between the false and true thresholds keep the value.
   */
  public function testBooleanAbstainsBetweenThresholds(): void {
    $state = $this->container->get('state');
    $runner = $this->container->get('ai_automator.rule_runner');
    $field = $this->field('field_result', 'boolean');
    // [probability, true threshold, false threshold, current, expected]. Both
    // thresholds must be passed strictly. The false threshold defaults to 0.5,
    // capped at the true threshold.
    $cases = [
      [0.71, 0.7, 0.3, FALSE, TRUE],
      [0.7, 0.7, 0.3, TRUE, TRUE],
      [0.5, 0.7, 0.3, TRUE, TRUE],
      [0.3, 0.7, 0.3, TRUE, TRUE],
      [0.29, 0.7, 0.3, TRUE, FALSE],
      [0.5, 0.5, NULL, TRUE, TRUE],
      [0.49, 0.5, NULL, TRUE, FALSE],
      [0.6, 0.8, NULL, TRUE, TRUE],
      [0.25, 0.3, NULL, TRUE, FALSE],
    ];
    foreach ($cases as [$probability, $true, $false, $current, $expected]) {
      $settings = $this->settings('decision_boolean') + ['decision_threshold' => $true];
      if ($false !== NULL) {
        $settings['decision_false_threshold'] = $false;
      }
      $entity = EntityTest::create(['field_source' => ['Item'], 'field_result' => $current]);
      $state->set('ai_decision_test.answers', [['answer' => ['type' => 'noul', 'noul' => $probability]]]);
      $runner->generateResponse($entity, $field, $settings);
      $this->assertSame($expected, (bool) $entity->get('field_result')->value, "Probability $probability, thresholds $true/" . ($false ?? 'default'));
    }
  }

  /**
   * One undecided boolean keeps every current value of a multi-value field.
   */
  public function testBooleanAbstentionKeepsMultiValueField(): void {
    $state = $this->container->get('state');
    $field = $this->field('field_result', 'boolean', -1);
    $entity = EntityTest::create([
      'field_source' => ['First', 'Undecided', 'Last'],
      'field_result' => [FALSE, TRUE, TRUE],
    ]);
    $state->set('ai_decision_test.answers', [
      ['answer' => ['type' => 'noul', 'noul' => 0.9]],
      ['answer' => ['type' => 'noul', 'noul' => 0.5]],
      ['answer' => ['type' => 'noul', 'noul' => 0.1]],
    ]);
    $this->container->get('ai_automator.rule_runner')->generateResponse($entity, $field, $this->settings('decision_boolean'));
    $this->assertSame([FALSE, TRUE, TRUE], array_map('boolval', array_column($entity->get('field_result')->getValue(), 'value')));
    $this->assertCount(2, $state->get('ai_decision_test.requests'));
  }

  /**
   * The false threshold cannot exceed the true threshold.
   */
  public function testBooleanFormRejectsInvertedThresholds(): void {
    $field = $this->field('field_result', 'boolean');
    $entity = EntityTest::create(['field_source' => 'Input']);
    $plugin = $this->container->get('plugin.manager.ai_automator')->createInstance('decision_boolean');
    foreach ([[0.6, TRUE], [0.5, FALSE]] as [$false, $error]) {
      $form_state = (new FormState())->setValues([
        'automator_ai_provider' => 'decision_test',
        'automator_ai_model' => 'test-model',
        'automator_decision_threshold' => 0.5,
        'automator_decision_false_threshold' => $false,
      ]);
      $form = $plugin->extraAdvancedFormFields($entity, $field, $form_state);
      $plugin->validateConfigValues($form, $form_state);
      $this->assertSame($error, array_key_exists('automator_decision_false_threshold', $form_state->getErrors()), "False threshold $false");
    }
  }

  /**
   * Multi-select results rank globally and preserve exact keys during storage.
   */
  public function testMultiSelectRankingAndExactKeys(): void {
    $field = $this->field('field_result', 'list_string', 2, [
      'allowed_values' => [
        'A&amp;B' => 'An entity-like key',
        'other' => 'Other',
        'third' => 'Third',
      ],
    ]);
    $entity = EntityTest::create(['name' => 'Title', 'field_source' => ['First', 'Second']]);
    $queue = [];
    foreach ([[0.8, 0.7, 0.1], [0.85, 0.2, 0.95]] as $values) {
      $answers = [];
      foreach ($values as $index => $probability) {
        $answers['option_' . $index] = ['type' => 'noul', 'noul' => $probability];
      }
      $queue[] = $answers;
    }
    $this->container->get('state')->set('ai_decision_test.answers', $queue);
    $this->container->get('ai_automator.rule_runner')->generateResponse($entity, $field, $this->settings('decision_list_string'));
    $this->assertSame(['third', 'A&amp;B'], array_column($entity->get('field_result')->getValue(), 'value'));
    $plugin = $this->container->get('plugin.manager.ai_automator')->createInstance('decision_list_string');
    $this->assertFalse($plugin->verifyValue($entity, 'A&B', $field, []));
  }

  /**
   * A tie at exactly the threshold does not qualify; a value above it does.
   */
  public function testTiesAtThresholdDoNotQualify(): void {
    $state = $this->container->get('state');
    $runner = $this->container->get('ai_automator.rule_runner');
    $boolean = $this->field('field_result', 'boolean');
    foreach ([[0.5, FALSE], [0.51, TRUE]] as [$probability, $expected]) {
      $entity = EntityTest::create(['name' => 'Title', 'field_source' => ['Item']]);
      $state->set('ai_decision_test.answers', [['answer' => ['type' => 'noul', 'noul' => $probability]]]);
      $runner->generateResponse($entity, $boolean, $this->settings('decision_boolean'));
      $this->assertSame($expected, (bool) $entity->get('field_result')->value, "Probability $probability");
    }

    $list = $this->field('field_options', 'list_string', 3, [
      'allowed_values' => ['tie' => 'Tie', 'above' => 'Above', 'below' => 'Below'],
    ]);
    $entity = EntityTest::create(['name' => 'Title', 'field_source' => ['Item']]);
    $state->set('ai_decision_test.answers', [
      [
        'option_0' => ['type' => 'noul', 'noul' => 0.5],
        'option_1' => ['type' => 'noul', 'noul' => 0.51],
        'option_2' => ['type' => 'noul', 'noul' => 0.2],
      ],
    ]);
    $runner->generateResponse($entity, $list, ['field_name' => 'field_options'] + $this->settings('decision_list_string'));
    $this->assertSame(['above'], array_column($entity->get('field_options')->getValue(), 'value'));
  }

  /**
   * Dynamic allowed values receive the entity and retain numeric string keys.
   */
  public function testDynamicAllowedValues(): void {
    $field = $this->field('field_result', 'list_integer', 1, [
      'allowed_values_function' => static::class . '::dynamicOptions',
    ]);
    $entity = EntityTest::create(['name' => 'Specific entity', 'field_source' => ['Input']]);
    $this->container->get('state')->set('ai_decision_test.answers', [
      ['choice' => ['type' => 'choice', 'choice' => '0', 'probabilities' => [0 => 0.9, 2 => 0.1], 'confidence' => 0.8]],
    ]);
    $this->container->get('ai_automator.rule_runner')->generateResponse($entity, $field, $this->settings('decision_list_integer'));
    $request = $this->container->get('state')->get('ai_decision_test.requests')[0];
    $this->assertSame('Specific entity', $request['questions']['choice']['criteria'][0]);
    $this->assertSame(0, (int) $entity->get('field_result')->value);
  }

  /**
   * Supplies entity-dependent options without static caching.
   */
  public static function dynamicOptions(FieldStorageDefinitionInterface $definition, ?FieldableEntityInterface $entity, bool &$cacheable): array {
    $cacheable = FALSE;
    return [0 => $entity ? $entity->label() : 'Default', 2 => 'Alternative'];
  }

  /**
   * Numeric fields keep source order and include their configured boundaries.
   */
  public function testScoreCardinalityAndBounds(): void {
    $field = $this->field('field_result', 'integer');
    $field->setSetting('min', 0)->setSetting('max', 1)->save();
    $entity = EntityTest::create(['field_source' => ['First', 'Second']]);
    $answer = [
      'type' => 'score',
      'score' => 1,
      'legend' => ['Low', 'High'],
      'probabilities' => [0, 1],
      'confidence' => 1,
    ];
    $this->container->get('state')->set('ai_decision_test.answers', [['score' => $answer], ['score' => $answer]]);
    $settings = $this->settings('decision_integer') + ['decision_levels' => "Low\nHigh"];
    $this->container->get('ai_automator.rule_runner')->generateResponse($entity, $field, $settings);
    $this->assertCount(1, $entity->get('field_result'));
    $this->assertSame(1, (int) $entity->get('field_result')->value);
  }

  /**
   * A score below the minimum confidence keeps all current values.
   */
  public function testScoreMinimumConfidence(): void {
    $state = $this->container->get('state');
    $runner = $this->container->get('ai_automator.rule_runner');
    $field = $this->field('field_result', 'float', -1);
    $settings = $this->settings('decision_float') + [
      'decision_levels' => "Low\nHigh",
      'decision_min_confidence' => 0.5,
    ];
    $answer = static fn (float $confidence): array => [
      'score' => [
        'type' => 'score',
        'score' => 0.6,
        'legend' => ['Low', 'High'],
        'probabilities' => [0.4, 0.6],
        'confidence' => $confidence,
      ],
    ];
    $stored = static fn (EntityTest $entity): array => array_map('floatval', array_column($entity->get('field_result')->getValue(), 'value'));

    // The minimum is inclusive.
    $entity = EntityTest::create(['field_source' => ['Clear']]);
    $state->set('ai_decision_test.answers', [$answer(0.5)]);
    $runner->generateResponse($entity, $field, $settings);
    $this->assertSame([0.6], $stored($entity));

    // Values map to source items by position, so one abstention keeps the
    // whole field instead of dropping that item and shifting the rest. No
    // further items are asked once one abstains.
    $entity = EntityTest::create(['field_source' => ['First', 'Vague', 'Last'], 'field_result' => [1.5, 2.5, 3.5]]);
    $state->set('ai_decision_test.requests', []);
    $state->set('ai_decision_test.answers', [$answer(0.9), $answer(0.49), $answer(0.9)]);
    $runner->generateResponse($entity, $field, $settings);
    $this->assertSame([1.5, 2.5, 3.5], $stored($entity));
    $this->assertCount(2, $state->get('ai_decision_test.requests'));
  }

  /**
   * Source items beyond the field cardinality are not asked.
   */
  public function testScoreStopsAtCardinality(): void {
    $state = $this->container->get('state');
    $field = $this->field('field_result', 'float');
    $settings = $this->settings('decision_float') + [
      'decision_levels' => "Low\nHigh",
      'decision_min_confidence' => 0.5,
    ];
    $answer = static fn (float $confidence): array => [
      'score' => [
        'type' => 'score',
        'score' => 0.6,
        'legend' => ['Low', 'High'],
        'probabilities' => [0.4, 0.6],
        'confidence' => $confidence,
      ],
    ];
    // The second item would abstain, but its value could never be stored.
    $entity = EntityTest::create(['field_source' => ['Clear', 'Vague']]);
    $state->set('ai_decision_test.answers', [$answer(0.9), $answer(0.1)]);
    $this->container->get('ai_automator.rule_runner')->generateResponse($entity, $field, $settings);
    $this->assertSame(0.6, (float) $entity->get('field_result')->value);
    $this->assertCount(1, $state->get('ai_decision_test.requests'));
  }

  /**
   * A single choice below the minimum confidence is not stored.
   */
  public function testChoiceMinimumConfidence(): void {
    $state = $this->container->get('state');
    $runner = $this->container->get('ai_automator.rule_runner');
    $field = $this->field('field_result', 'list_string', 1, [
      'allowed_values' => ['billing' => 'Billing', 'support' => 'Support'],
    ]);
    $settings = $this->settings('decision_list_string') + ['decision_min_confidence' => 0.5];
    foreach ([[0.49, NULL], [0.5, 'billing']] as [$confidence, $expected]) {
      $entity = EntityTest::create(['field_source' => ['Ticket']]);
      $state->set('ai_decision_test.answers', [
        [
          'choice' => [
            'type' => 'choice',
            'choice' => 'billing',
            'probabilities' => ['billing' => 0.6, 'support' => 0.4],
            'confidence' => $confidence,
          ],
        ],
      ]);
      $runner->generateResponse($entity, $field, $settings);
      $this->assertSame($expected, $entity->get('field_result')->value, "Confidence $confidence");
    }

    // Only the first source item can be stored. When it abstains, the current
    // value stays rather than taking a later item's choice.
    $entity = EntityTest::create(['field_source' => ['Vague', 'Clear'], 'field_result' => 'support']);
    $state->set('ai_decision_test.requests', []);
    $choice = static fn (float $confidence): array => [
      'choice' => [
        'type' => 'choice',
        'choice' => 'billing',
        'probabilities' => ['billing' => 0.6, 'support' => 0.4],
        'confidence' => $confidence,
      ],
    ];
    $state->set('ai_decision_test.answers', [$choice(0.1), $choice(0.9)]);
    $runner->generateResponse($entity, $field, $settings);
    $this->assertSame('support', $entity->get('field_result')->value);
    $this->assertCount(1, $state->get('ai_decision_test.requests'));
  }

  /**
   * A post-generation block leaves the previous field value intact.
   */
  public function testPostBlockPreventsFieldWrites(): void {
    $field = $this->field('field_result', 'list_string', 1, [
      'allowed_values' => ['billing' => 'Billing', 'support' => 'Support'],
    ]);
    $entity = EntityTest::create(['field_source' => ['Input'], 'field_result' => 'support']);
    $this->container->get('state')->set('ai_decision_test.answers', [
      [
        'choice' => [
          'type' => 'choice',
          'choice' => 'billing',
          'probabilities' => ['billing' => 0.9, 'support' => 0.1],
          'confidence' => 0.8,
        ],
      ],
    ]);
    $this->blockingSet('/billing/', 'post');
    $logger = $this->noticeLogger();
    $settings = $this->settings('decision_list_string') + ['guardrail_set_id' => 'block'];
    $this->container->get('ai_automator.rule_runner')->generateResponse($entity, $field, $settings);
    $this->assertSame('support', $entity->get('field_result')->value);
    $this->assertCount(1, $this->container->get('state')->get('ai_decision_test.requests'));
    $this->assertCount(1, $logger->notices);
    $this->assertStringStartsWith('Decision request to model test-model of provider decision_test was blocked by guardrails after generation for entity_test new, field field_result: ', $logger->notices[0]);
    $this->assertStringEndsWith(' The field keeps its current values.', $logger->notices[0]);
  }

  /**
   * A pre-generation block keeps the field without calling the provider.
   */
  public function testPreBlockKeepsFieldWithoutRequest(): void {
    $field = $this->field('field_result', 'boolean');
    $entity = EntityTest::create(['field_source' => ['A forbidden text'], 'field_result' => TRUE]);
    $this->blockingSet('/forbidden/', 'pre');
    $logger = $this->noticeLogger();
    $settings = $this->settings('decision_boolean') + ['guardrail_set_id' => 'block'];
    $this->container->get('ai_automator.rule_runner')->generateResponse($entity, $field, $settings);
    $this->assertTrue((bool) $entity->get('field_result')->value);
    $this->assertSame([], $this->container->get('state')->get('ai_decision_test.requests', []));
    $this->assertCount(1, $logger->notices);
    $this->assertStringContainsString('was blocked by guardrails before generation for entity_test new, field field_result: ', $logger->notices[0]);
  }

  /**
   * A block by the provider's own filter keeps the field for every rule.
   */
  public function testProviderBlockKeepsField(): void {
    $state = $this->container->get('state');
    $runner = $this->container->get('ai_automator.rule_runner');
    $logger = $this->noticeLogger();
    $blocked = 'Text ' . TestDecisionProvider::BLOCK_MARKER;

    // Boolean: a block on the second item keeps every value, and later items
    // are not asked.
    $field = $this->field('field_result', 'boolean', -1);
    $entity = EntityTest::create(['field_source' => ['First', $blocked, 'Last'], 'field_result' => [FALSE, TRUE, TRUE]]);
    $state->set('ai_decision_test.answers', [['answer' => ['type' => 'noul', 'noul' => 0.9]]]);
    $runner->generateResponse($entity, $field, $this->settings('decision_boolean'));
    $this->assertSame([FALSE, TRUE, TRUE], array_map('boolval', array_column($entity->get('field_result')->getValue(), 'value')));
    $this->assertCount(2, $state->get('ai_decision_test.requests'));

    // Single-value list.
    $choice = $this->field('field_choice', 'list_string', 1, [
      'allowed_values' => ['billing' => 'Billing', 'support' => 'Support'],
    ]);
    $entity = EntityTest::create(['field_source' => [$blocked], 'field_choice' => 'support']);
    $runner->generateResponse($entity, $choice, ['field_name' => 'field_choice'] + $this->settings('decision_list_string'));
    $this->assertSame('support', $entity->get('field_choice')->value);

    // Multi-value list.
    $options = $this->field('field_options', 'list_string', -1, [
      'allowed_values' => ['a' => 'A', 'b' => 'B'],
    ]);
    $entity = EntityTest::create(['field_source' => [$blocked], 'field_options' => ['b']]);
    $runner->generateResponse($entity, $options, ['field_name' => 'field_options'] + $this->settings('decision_list_string'));
    $this->assertSame(['b'], array_column($entity->get('field_options')->getValue(), 'value'));

    // Score.
    $score = $this->field('field_score', 'float');
    $entity = EntityTest::create(['field_source' => [$blocked], 'field_score' => 2.5]);
    $runner->generateResponse($entity, $score, ['field_name' => 'field_score', 'decision_levels' => "Low\nHigh"] + $this->settings('decision_float'));
    $this->assertSame(2.5, (float) $entity->get('field_score')->value);

    $this->assertCount(4, $logger->notices);
    $this->assertSame('Decision request to model test-model of provider decision_test was blocked for entity_test new, field field_options: Decision test blocked the request (safety): the input violates the provider policy. The field keeps its current values.', $logger->notices[2]);
  }

  /**
   * Failures other than a block still leave the rule as an exception.
   */
  public function testOtherErrorsAreNotSwallowed(): void {
    $field = $this->field('field_result', 'boolean');
    $entity = EntityTest::create(['field_source' => ['Input']]);
    // A choice answer to the rule's noul question is broken output.
    $this->container->get('state')->set('ai_decision_test.answers', [
      [
        'answer' => [
          'type' => 'choice',
          'choice' => 'a',
          'probabilities' => ['a' => 1.0],
          'confidence' => 1.0,
        ],
      ],
    ]);
    $this->expectException(AiBrokenOutputException::class);
    $this->container->get('ai_automator.rule_runner')->generateResponse($entity, $field, $this->settings('decision_boolean'));
  }

  /**
   * Forms allow a non-Jev scale and still enforce numeric value consistency.
   */
  public function testScoreFormAndExecutionAboveTenLevels(): void {
    $field = $this->field('field_result', 'integer');
    $entity = EntityTest::create(['field_source' => 'Input']);
    $plugin = $this->container->get('plugin.manager.ai_automator')->createInstance('decision_integer');
    $levels = array_map(static fn (int $i): string => 'Level ' . $i, range(0, 10));
    $form_state = (new FormState())->setValues([
      'automator_ai_provider' => 'decision_test',
      'automator_ai_model' => 'test-model',
      'automator_decision_levels' => implode("\n", $levels),
    ]);
    $form = $plugin->extraAdvancedFormFields($entity, $field, $form_state);
    $plugin->validateConfigValues($form, $form_state);
    $this->assertSame([], $form_state->getErrors());
    $this->assertArrayNotHasKey('error', $form['ajax_prefix']['decision_capabilities']);
    $this->container->get('state')->set('ai_decision_test.answers', [[
      'score' => [
        'type' => 'score',
        'score' => 0,
        'legend' => $levels,
        'probabilities' => [1, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0],
        'confidence' => 1,
      ],
    ],
    ]);
    $settings = $this->settings('decision_integer') + ['decision_levels' => implode("\n", $levels)];
    $this->container->get('ai_automator.rule_runner')->generateResponse($entity, $field, $settings);
    $this->assertSame(0, (int) $entity->get('field_result')->value);
    $form_state->setValue('automator_decision_level_values', "0\n1");
    $plugin->validateConfigValues($form, $form_state);
    $this->assertArrayHasKey('automator_decision_level_values', $form_state->getErrors());
  }

  /**
   * Structural level errors appear on the levels field, not the provider.
   */
  public function testScoreStructuralErrorStaysOnLevelsField(): void {
    $field = $this->field('field_result', 'integer');
    $entity = EntityTest::create(['field_source' => 'Input']);
    $plugin = $this->container->get('plugin.manager.ai_automator')->createInstance('decision_integer');
    $form_state = (new FormState())->setValues([
      'automator_ai_provider' => 'decision_test',
      'automator_ai_model' => 'test-model',
      'automator_decision_levels' => 'Only level',
    ]);
    $form = $plugin->extraAdvancedFormFields($entity, $field, $form_state);
    $plugin->validateConfigValues($form, $form_state);
    $errors = $form_state->getErrors();
    $this->assertArrayHasKey('automator_decision_levels', $errors);
    $this->assertArrayNotHasKey('automator_ai_provider', $errors);
  }

  /**
   * Multi-value rules require their generated field shapes before inference.
   */
  public function testMultiValueFormRejectsMissingFeatures(): void {
    $field = $this->field('field_result', 'list_string', -1, ['allowed_values' => ['a' => 'A', 'b' => 'B']]);
    $entity = EntityTest::create(['field_source' => 'Input']);
    $this->container->get('state')->set('ai_decision_test.capabilities', [
      'test-model' => new DecisionCapabilities([
        Capability::DecisionNoul, Capability::DecisionStructuredState,
        Capability::DecisionMultipleQuestions, Capability::DecisionStructuredInstructions,
      ]),
    ]);
    $plugin = $this->container->get('plugin.manager.ai_automator')->createInstance('decision_list_string');
    $values = ['automator_ai_provider' => 'decision_test', 'automator_ai_model' => 'test-model'];
    $form_state = (new FormState())->setValues($values);
    $form = $plugin->extraAdvancedFormFields($entity, $field, $form_state);
    $this->assertStringContainsString('decision_noul_criteria', $form['ajax_prefix']['decision_capabilities']['error']['#plain_text']);
    $plugin->validateConfigValues($form, $form_state);
    $this->assertStringContainsString('decision_noul_criteria', (string) $form_state->getErrors()['automator_ai_provider']);
    $this->assertSame($values, $form_state->getValues());
    $this->assertSame([], $this->container->get('state')->get('ai_decision_test.requests', []));
  }

  /**
   * Static counts are checked in forms; dynamic counts are checked at runtime.
   */
  public function testStaticAndDynamicChoiceLimits(): void {
    $profile = new DecisionCapabilities([
      Capability::DecisionChoice,
      Capability::DecisionChoiceDescriptions,
      Capability::DecisionStructuredState,
    ], maxChoiceOptions: 1);
    $this->container->get('state')->set('ai_decision_test.capabilities', ['test-model' => $profile]);
    $field = $this->field('field_result', 'list_integer', 1, ['allowed_values' => [0 => 'First', 2 => 'Second']]);
    $entity = EntityTest::create(['field_source' => 'Input']);
    $plugin = $this->container->get('plugin.manager.ai_automator')->createInstance('decision_list_integer');
    $form_state = (new FormState())->setValues([
      'automator_ai_provider' => 'decision_test',
      'automator_ai_model' => 'test-model',
    ]);
    $form = $plugin->extraAdvancedFormFields($entity, $field, $form_state);
    $this->assertStringContainsString('2 choice options; the maximum is 1', $form['ajax_prefix']['decision_capabilities']['error']['#plain_text']);
    $storage = $field->getFieldStorageDefinition();
    $storage->setSetting('allowed_values', [])->setSetting('allowed_values_function', static::class . '::dynamicOptions')->save();
    $form = $plugin->extraAdvancedFormFields($entity, $field, $form_state);
    $this->assertArrayNotHasKey('error', $form['ajax_prefix']['decision_capabilities']);
    $plugin->validateConfigValues($form, $form_state);
    $this->assertSame([], $form_state->getErrors());
    try {
      $plugin->generate($entity, $field, $this->settings('decision_list_integer'));
      $this->fail('Actual dynamic options must enforce the declared limit.');
    }
    catch (AiBadRequestException $e) {
      $this->assertStringContainsString('2 choice options', $e->getMessage());
    }
    $this->assertSame([], $this->container->get('state')->get('ai_decision_test.requests', []));
  }

  /**
   * A refusal keeps the whole field for every rule and is logged.
   */
  public function testRefusalsKeepField(): void {
    $state = $this->container->get('state');
    $runner = $this->container->get('ai_automator.rule_runner');
    $logger = $this->noticeLogger();
    $refusal = ['type' => 'refusal'];

    // Boolean: a refused item keeps every value, and later items are not
    // asked.
    $field = $this->field('field_result', 'boolean', -1);
    $entity = EntityTest::create(['field_source' => ['First', 'Refused', 'Last'], 'field_result' => [FALSE, TRUE, TRUE]]);
    $state->set('ai_decision_test.answers', [
      ['answer' => ['type' => 'noul', 'noul' => 0.9]],
      ['answer' => $refusal],
      ['answer' => ['type' => 'noul', 'noul' => 0.1]],
    ]);
    $runner->generateResponse($entity, $field, $this->settings('decision_boolean'));
    $this->assertSame([FALSE, TRUE, TRUE], array_map('boolval', array_column($entity->get('field_result')->getValue(), 'value')));
    $this->assertCount(2, $state->get('ai_decision_test.requests'));

    // Single-value list.
    $choice = $this->field('field_choice', 'list_string', 1, [
      'allowed_values' => ['billing' => 'Billing', 'support' => 'Support'],
    ]);
    $entity = EntityTest::create(['field_source' => ['Ticket'], 'field_choice' => 'support']);
    $state->set('ai_decision_test.answers', [['choice' => $refusal]]);
    $runner->generateResponse($entity, $choice, ['field_name' => 'field_choice'] + $this->settings('decision_list_string'));
    $this->assertSame('support', $entity->get('field_choice')->value);

    // Multi-value list: a refused option is unknown, not "does not apply".
    $options = $this->field('field_options', 'list_string', -1, [
      'allowed_values' => ['a' => 'A', 'b' => 'B'],
    ]);
    $entity = EntityTest::create(['field_source' => ['Item'], 'field_options' => ['b']]);
    $state->set('ai_decision_test.answers', [
      [
        'option_0' => ['type' => 'noul', 'noul' => 0.9],
        'option_1' => $refusal,
      ],
    ]);
    $runner->generateResponse($entity, $options, ['field_name' => 'field_options'] + $this->settings('decision_list_string'));
    $this->assertSame(['b'], array_column($entity->get('field_options')->getValue(), 'value'));

    // Score.
    $score = $this->field('field_score', 'float');
    $entity = EntityTest::create(['field_source' => ['Item'], 'field_score' => 2.5]);
    $state->set('ai_decision_test.answers', [['score' => $refusal]]);
    $runner->generateResponse($entity, $score, ['field_name' => 'field_score', 'decision_levels' => "Low\nHigh"] + $this->settings('decision_float'));
    $this->assertSame(2.5, (float) $entity->get('field_score')->value);

    $this->assertCount(4, $logger->notices);
    $this->assertSame('Decision model test-model of provider decision_test refused option_1 for entity_test new; the field keeps its current values.', $logger->notices[2]);
  }

}
