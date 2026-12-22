<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Kernel\Explorer;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\ai\Enum\AiModelCapability as Capability;
use Drupal\ai\Event\AiExceptionEvent;
use Drupal\ai\Exception\AiMissingFeatureException;
use Drupal\ai\OperationType\Decision\DecisionInput;
use Drupal\ai\OperationType\Decision\Value\ChoiceQuestion;
use Drupal\ai\OperationType\Decision\Value\DecisionCapabilities;
use Drupal\ai\OperationType\Decision\Value\NoulQuestion;
use Drupal\ai_api_explorer\CodeExample\CodeExample;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\Entity\ExplorerRunStatus;
use Drupal\ai_api_explorer\Form\AiApiExplorerForm;
use Drupal\ai_api_explorer\Plugin\AiApiExplorer\DecisionGenerator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Tests the Decision explorer with the shared Decision test provider.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class DecisionGeneratorTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'file',
    'key',
    'ai',
    'ai_api_explorer',
    'ai_decision_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('ai_api_explorer_run');
    $this->installConfig(['system', 'ai', 'ai_api_explorer']);
    // Runs stay in the form state, so no user is needed.
    $this->config('ai_api_explorer.settings')->set('history.enabled', FALSE)->save();
  }

  /**
   * Builds a provider element value selecting a decision_test model.
   */
  private function selection(string $model): array {
    return ['use_default' => FALSE, 'provider' => 'decision_test', 'model' => $model, 'config' => []];
  }

  /**
   * Builds the explorer form through the form builder so #process runs.
   *
   * The values are both the processed values and the input, as they are
   * during an AJAX rebuild.
   *
   * @param string $model
   *   The selected decision_test model.
   * @param array $values
   *   The state and the questions.
   */
  private function buildExplorerForm(string $model, array $values): array {
    $form_state = (new FormState())
      ->setValues($values + ['provider' => $this->selection($model)])
      ->setUserInput($values + ['provider' => ['provider_model' => 'decision_test__' . $model]])
      ->addBuildInfo('args', ['decision_generator']);
    return $this->container->get('form_builder')->buildForm(AiApiExplorerForm::class, $form_state);
  }

  /**
   * Renders the output of a run.
   */
  private function renderOutput(ExplorerRunInterface $run): Crawler {
    $build = $this->call('buildRunOutput', $run);
    return new Crawler((string) $this->container->get('renderer')->renderInIsolation($build));
  }

  /**
   * Runs the explorer and returns the run.
   *
   * @param array $values
   *   Form values: state, questions and provider.
   *
   * @return \Drupal\ai_api_explorer\Entity\ExplorerRunInterface
   *   The run.
   */
  private function runExplorer(array $values): ExplorerRunInterface {
    $explorer = $this->container->get('plugin.manager.ai_api_explorer')->createInstance('decision_generator');
    $form_state = (new FormState())
      ->setValues($values + ['state' => 'Text', 'provider' => $this->selection('test-model')])
      ->setTriggeringElement(['#name' => 'aie_run']);
    $form = [];
    $explorer->submitForm($form, $form_state);
    $runs = $this->container->get('ai_api_explorer.run_manager')->getRuns('decision_generator', $form_state);
    $this->assertCount(1, $runs);
    return $runs[0];
  }

  /**
   * Calls a protected method of the explorer.
   */
  private function call(string $method, mixed ...$arguments): mixed {
    $explorer = $this->container->get('plugin.manager.ai_api_explorer')->createInstance('decision_generator');
    return (new \ReflectionMethod($explorer, $method))->invoke($explorer, ...$arguments);
  }

  /**
   * The explorer plugin exists and activates once a provider is usable.
   */
  public function testExplorerPlugin(): void {
    $manager = $this->container->get('plugin.manager.ai_api_explorer');
    $definitions = $manager->getDefinitions();
    $this->assertArrayHasKey('decision_generator', $definitions);
    $this->assertSame('ai_api_explorer', $definitions['decision_generator']['provider']);

    /** @var \Drupal\ai_api_explorer\AiApiExplorerInterface $plugin */
    $plugin = $manager->createInstance('decision_generator');
    $this->assertTrue($plugin->isActive());
    $this->container->get('state')->set('ai_decision_test.unavailable', TRUE);
    $this->assertFalse($plugin->isActive());
  }

  /**
   * Tests reading the state and the questions.
   */
  public function testParse(): void {
    $this->assertSame('Plain text', DecisionGenerator::parseState('Plain text'));
    $this->assertSame(['a' => ['b' => 1]], DecisionGenerator::parseState(' {"a": {"b": 1}} '));
    $this->assertSame([1, 2], DecisionGenerator::parseState('[1, 2]'));
    try {
      DecisionGenerator::parseState('{"a": ');
      $this->fail('Broken JSON must not pass as text.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertSame('Syntax error', $e->getMessage());
    }

    $questions = DecisionGenerator::parseQuestions('{"q": {"type": "choice", "instructions": "Pick", "criteria": {"0": "Zero", "1": null}}}');
    $this->assertSame([
      'q' => ['type' => 'choice', 'instructions' => 'Pick', 'criteria' => ['0' => 'Zero', '1' => NULL]],
    ], $questions);
    foreach (['', '[]', '{}', '{"q": "text"}', '{"q": {"type": "noul", "instructions": ""}}'] as $raw) {
      try {
        DecisionGenerator::parseQuestions($raw);
        $this->fail("Questions $raw must not parse.");
      }
      catch (\InvalidArgumentException) {
        // Expected.
      }
    }
    // The message is plain text: the form error escapes it when it shows it.
    try {
      DecisionGenerator::parseQuestions('{"a&b": "text"}');
      $this->fail('A question that is not an object must not parse.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertSame('Question "a&b" must be an object with a type and instructions.', $e->getMessage());
    }
  }

  /**
   * Models are filtered per declaration and invalid selections are kept.
   */
  public function testCapabilityFeedbackAndFiltering(): void {
    $state = $this->container->get('state');
    $state->set('ai_decision_test.models', ['basic' => 'Basic', 'criteria' => 'Criteria']);
    $state->set('ai_decision_test.capabilities', [
      'basic' => new DecisionCapabilities([Capability::DecisionNoul]),
      'criteria' => new DecisionCapabilities([Capability::DecisionNoul, Capability::DecisionNoulCriteria]),
      'manual' => new DecisionCapabilities([Capability::DecisionNoul]),
    ]);
    $manager = $this->container->get('ai.provider');
    $provider = $manager->createInstance('decision_test');
    $required = [Capability::DecisionNoul, Capability::DecisionNoulCriteria];
    $this->assertSame(['criteria' => 'Criteria'], $provider->getConfiguredModels('decision', $required));
    $this->assertFalse($provider->isUsable('decision', ['unknown']));
    // The proxy adds manually configured models after provider filtering; the
    // manager's capability listing does not.
    $this->config('ai.settings')->set('models', ['decision_test' => ['decision' => ['manual' => ['label' => 'Manual']]]])->save();
    $this->assertArrayHasKey('manual', $provider->getConfiguredModels('decision', $required));
    $this->assertSame(['criteria' => 'Criteria'], $manager->getModelsWithCapabilities('decision_test', 'decision', $required));

    $question = ['q' => ['type' => 'noul', 'instructions' => 'Q', 'criteria' => ['true' => 'Yes', 'false' => 'No']]];
    $values = [
      'state' => 'Text',
      'questions' => json_encode($question),
    ];
    $element = $this->buildExplorerForm('basic', $values)['setup']['model']['provider'];
    $this->assertStringContainsString('incompatible', (string) $element['provider_model']['#options']['decision_test__basic']);
    $this->assertArrayHasKey('decision_test__criteria', $element['provider_model']['#options']);
    $this->assertArrayNotHasKey('decision_test__manual', $element['provider_model']['#options']);
    $this->assertStringContainsString('Custom noul criteria', (string) $element['capabilities']['missing']['#markup']);
    $needs = $element['capabilities']['details']['needs']['#context']['needs'];
    $this->assertSame(['Yes / No questions', 'Yes / No criteria'], array_map(fn (array $need) => (string) $need['label'], $needs));
    $this->assertSame('aie-decision__need aie-decision__need--missing', $needs[1]['class']);

    $capabilities = $this->buildExplorerForm('criteria', $values)['setup']['model']['provider']['capabilities'];
    $this->assertArrayNotHasKey('missing', $capabilities);
    $this->assertArrayNotHasKey('error', $capabilities['details']);
    $this->assertStringContainsString('Limits not declared, so checked by the provider: questions per request. Images: not supported.', (string) $capabilities['details']['limits']['#value']);
    $this->assertSame('0', $capabilities['details']['#attributes']['data-aie-decision-image-support']);
    $this->assertSame([], $state->get('ai_decision_test.requests', []));

    // Submitting an incompatible model fails validation without inference.
    $form_state = (new FormState())->setValues([
      'provider' => ['provider_model' => 'decision_test__basic'],
      'state' => 'Text',
      'questions' => json_encode($question),
      'aie_run' => 'Ask',
    ])->addBuildInfo('args', ['decision_generator']);
    $this->container->get('form_builder')->submitForm(AiApiExplorerForm::class, $form_state);
    $errors = array_map('strval', $form_state->getErrors());
    $this->assertStringContainsString('does not support: Custom noul criteria', implode(' ', $errors));
    $this->assertSame([], $state->get('ai_decision_test.requests', []));
  }

  /**
   * A question without instructions yet still counts for the model check.
   */
  public function testDraftQuestionsCount(): void {
    $values = [
      'state' => '{"a": 1}',
      'questions' => json_encode([
        'q' => ['type' => 'noul', 'instructions' => 'Q'],
        'new' => ['type' => 'score', 'instructions' => '', 'criteria' => ['Low', 'High']],
      ]),
    ];
    $element = $this->buildExplorerForm('test-model', $values)['setup']['model']['provider'];
    $this->assertSame(
      ['decision_structured_state', 'decision_multiple_questions', 'decision_noul', 'decision_score'],
      array_map(fn (Capability $capability) => $capability->value, $element['#capabilities']),
    );
  }

  /**
   * The site default is resolved when asking.
   */
  public function testDefaultResolved(): void {
    $this->config('ai.settings')->set('default_providers.decision', [
      'provider_id' => 'decision_test',
      'model_id' => 'test-model',
    ])->save();
    $run = $this->runExplorer([
      'provider' => ['use_default' => TRUE, 'provider' => '', 'model' => '', 'config' => []],
      'questions' => json_encode(['q' => ['type' => 'noul', 'instructions' => 'Check']]),
    ]);
    $this->assertSame(ExplorerRunStatus::Success, $run->getStatus(), (string) $run->getError());
    $this->assertSame('decision_test', $run->getProvider());
    $this->assertSame('test-model', $run->getModel());
    $this->assertSame(['input' => 10, 'output' => 2], $run->getUsage());
    $this->assertStringContainsString("decision(\$input, 'test-model', ['my_module'])", (string) $this->call('buildRunCode', $run));
    $this->assertCount(1, $this->container->get('state')->get('ai_decision_test.requests'));
  }

  /**
   * A yes / no tie at exactly 0.5 is undecided and counts as yes.
   */
  public function testNoulAnswerLabels(): void {
    $this->container->get('state')->set('ai_decision_test.answers', [
      [
        'tie' => ['type' => 'noul', 'noul' => 0.5],
        'above' => ['type' => 'noul', 'noul' => 0.8],
        'below' => ['type' => 'noul', 'noul' => 0.2],
      ],
    ]);
    $run = $this->runExplorer([
      'questions' => json_encode(array_fill_keys(['tie', 'above', 'below'], [
        'type' => 'noul',
        'instructions' => 'Check',
      ])),
    ]);
    $html = $this->renderOutput($run);
    $this->assertSame(['Undecided', 'Yes', 'No'], $html->filter('.aie-decision__verdict-main')->each(fn (Crawler $verdict) => $verdict->text()));
    $this->assertSame(['50 / 50 · counts as yes at 0.50', '80% likely', '80% likely'], $html->filter('.aie-decision__verdict-sub')->each(fn (Crawler $sub) => $sub->text()));
    // The threshold starts at 0.5, where a tie counts as yes in the example.
    $this->assertSame(['yes', 'yes', 'no'], $html->filter('[data-aie-decision-outcome]')->each(fn (Crawler $outcome) => $outcome->text()));
  }

  /**
   * PHP examples safely quote IDs, models and provider configuration values.
   */
  public function testCodeExampleEscaping(): void {
    $this->container->get('state')->set('ai_decision_test.models', ["model'\\id" => 'Odd']);
    $run = $this->runExplorer([
      'provider' => [
        'use_default' => FALSE,
        'provider' => 'decision_test',
        'model' => "model'\\id",
        'config' => ['quote' => "can't\\escape"],
      ],
      'questions' => json_encode([
        "can't\\escape" => ['type' => 'noul', 'instructions' => 'Check'],
        123 => ['type' => 'noul', 'instructions' => 'Check'],
        '<tag>' => ['type' => 'noul', 'instructions' => 'Check'],
      ]),
    ]);
    $this->assertSame(ExplorerRunStatus::Success, $run->getStatus(), (string) $run->getError());
    $php = (string) $this->call('buildRunCode', $run);
    $this->assertNull(CodeExample::parseError($php), $php);
    $this->assertStringContainsString("\$provider->setConfiguration([\n  'quote' => 'can\\'t\\\\escape',\n]);", $php);
    $this->assertStringContainsString("decision(\$input, 'model\\'\\\\id', ['my_module'])", $php);
    $this->assertStringContainsString("\$can_t_escape = \$response->getNoul('can\\'t\\\\escape')", $php);
    $this->assertStringContainsString("\$answer_123 = \$response->getNoul('123')", $php);
    $this->assertStringContainsString("\$tag = \$response->getNoul('<tag>')", $php);
    $this->assertStringNotContainsString('$123', $php);
  }

  /**
   * Provider-owned validation reaches the existing proxy exception path.
   */
  public function testMissingFeatureExceptionEvent(): void {
    $this->container->get('state')->set('ai_decision_test.capabilities', ['test-model' => new DecisionCapabilities([Capability::DecisionNoul])]);
    $captured = NULL;
    $this->container->get('event_dispatcher')->addListener(AiExceptionEvent::class, static function ($event) use (&$captured): void {
      $captured = $event;
    });
    $input = new DecisionInput('Text', ['q' => new NoulQuestion('Q', ['true' => 'Yes', 'false' => 'No'])]);
    try {
      $this->container->get('ai.provider')->createInstance('decision_test')->decision($input, 'test-model');
      $this->fail('Unsupported criteria must be rejected.');
    }
    catch (AiMissingFeatureException $e) {
      $this->assertSame($e, $captured->exception);
      $this->assertSame($input, $captured->getInput());
    }
    $this->assertSame([], $this->container->get('state')->get('ai_decision_test.requests', []));
  }

  /**
   * A declared provider can execute choices larger than Jev's ceiling.
   */
  public function testLargeChoiceWithAnotherProvider(): void {
    $options = array_map(static fn (int $i): string => 'option_' . $i, range(1, 256));
    $probabilities = array_fill_keys($options, 0.0);
    $probabilities['option_1'] = 1.0;
    // One answer for the call below, one for the explorer's run.
    $answer = [
      'q' => ['type' => 'choice', 'choice' => 'option_1', 'probabilities' => $probabilities, 'confidence' => 1],
    ];
    $this->container->get('state')->set('ai_decision_test.answers', [$answer, $answer]);
    $input = new DecisionInput('Text', ['q' => ChoiceQuestion::fromOptions('Pick', $options)]);
    $output = $this->container->get('ai.provider')->createInstance('decision_test')->decision($input, 'test-model');
    $this->assertSame('option_1', $output->getNormalized()->getChoice('q')->getChoice());
    $this->assertCount(256, $this->container->get('state')->get('ai_decision_test.requests')[0]['questions']['q']['criteria']);

    // The explorer shows the best options as bars and sums up the rest.
    $run = $this->runExplorer([
      'questions' => json_encode([
        'q' => ['type' => 'choice', 'instructions' => 'Pick', 'criteria' => array_fill_keys($options, NULL)],
      ]),
    ]);
    $html = $this->renderOutput($run);
    $this->assertCount(12, $html->filter('.aie-decision__hbar'));
    $this->assertSame('option_1', $html->filter('.aie-decision__hbar--top .aie-decision__key')->text());
    $this->assertSame('244 more options, together 0.00', $html->filter('.aie-decision__hbars .aie-decision__hint')->text());
  }

  /**
   * A refused question shows as refused next to the other answers.
   */
  public function testRefusedAnswer(): void {
    $this->container->get('state')->set('ai_decision_test.answers', [
      [
        'refused' => ['type' => 'refusal'],
        'answered' => ['type' => 'noul', 'noul' => 0.8],
      ],
    ]);
    $run = $this->runExplorer([
      'questions' => json_encode(array_fill_keys(['refused', 'answered'], ['type' => 'noul', 'instructions' => 'Check'])),
    ]);
    $this->assertSame(ExplorerRunStatus::Success, $run->getStatus(), (string) $run->getError());
    $html = $this->renderOutput($run);
    $this->assertSame(['Refused', 'Yes'], $html->filter('.aie-decision__verdict-main')->each(fn (Crawler $verdict) => $verdict->text()));
    $this->assertCount(1, $html->filter('.aie-decision__answer--refused'));
    $this->assertCount(1, $html->filter('[data-aie-decision-threshold]'));
    // The test model declares refusals, so the example shows how to check.
    $this->assertStringContainsString('isRefused', (string) $this->call('buildRunCode', $run));
  }

  /**
   * Box answers show their edges, drawn on each image, and the getter.
   */
  public function testBoxAnswer(): void {
    $state = $this->container->get('state');
    $state->set('ai_decision_test.models', ['box' => 'Box', 'vision' => 'Images without box']);
    $vision = [Capability::DecisionNoul, Capability::DecisionMultipleQuestions, Capability::DecisionImageFiles];
    $state->set('ai_decision_test.capabilities', [
      'box' => new DecisionCapabilities([...$vision, Capability::DecisionBox]),
      'vision' => new DecisionCapabilities($vision),
    ]);
    $state->set('ai_decision_test.answers', [
      [
        'present' => ['type' => 'noul', 'noul' => 0.9],
        'where' => [
          'type' => 'box',
          'box' => ['top' => 0.25, 'bottom' => 0.75, 'left' => 0.5, 'right' => 1.0],
          'confidence' => 0.9,
        ],
      ],
    ]);
    $questions = json_encode([
      'present' => ['type' => 'noul', 'instructions' => 'Is there a mug in the photo?'],
      'where' => ['type' => 'box', 'instructions' => 'the mug in the photo'],
    ]);

    // The check cannot see the images, so it does not report one missing.
    $capabilities = $this->buildExplorerForm('box', ['state' => 'Kitchen', 'questions' => $questions])['setup']['model']['provider']['capabilities'];
    $this->assertArrayNotHasKey('missing', $capabilities);
    $this->assertArrayNotHasKey('error', $capabilities['details']);
    $needs = $capabilities['details']['needs']['#context']['needs'];
    $this->assertContains('Box questions', array_map(fn (array $need) => (string) $need['label'], $needs));

    // Asking without an image fails validation without inference.
    $form_state = (new FormState())->setValues([
      'provider' => ['provider_model' => 'decision_test__box'],
      'state' => 'Kitchen',
      'questions' => $questions,
      'aie_run' => 'Ask',
    ])->addBuildInfo('args', ['decision_generator']);
    $this->container->get('form_builder')->submitForm(AiApiExplorerForm::class, $form_state);
    $this->assertStringContainsString('A box question needs an image', implode(' ', array_map('strval', $form_state->getErrors())));
    $this->assertSame([], $state->get('ai_decision_test.requests', []));

    $image = imagecreatetruecolor(300, 200);
    ob_start();
    imagepng($image);
    $file = $this->container->get('file.repository')->writeData((string) ob_get_clean(), 'public://kitchen.png');
    $values = [
      'state' => 'Kitchen',
      'questions' => $questions,
      'image_target' => ['fid' => $file->id()],
      'provider' => $this->selection('box'),
    ];
    $run = $this->runExplorer($values);
    $this->assertSame(ExplorerRunStatus::Success, $run->getStatus(), (string) $run->getError());
    $html = $this->renderOutput($run);
    $this->assertSame('left 0.50, top 0.25, right 1.00, bottom 0.75', $html->filter('.aie-decision__verdict-main')->eq(1)->text());
    $this->assertSame('left: 50%; top: 25%; width: 50%; height: 50%', $html->filter('.aie-decision__box')->attr('style'));
    $this->assertSame('Target: left 150, top 50, right 300, bottom 150 px', $html->filter('.aie-decision__box-figure figcaption')->text());
    $this->assertStringContainsString("\$where = \$response->getBox('where')->getBox();", (string) $this->call('buildRunCode', $run));

    // A model that reads images but has no box support is rejected before
    // inference.
    $this->container->get('ai_api_explorer.run_manager')->clear('decision_generator');
    $run = $this->runExplorer(['provider' => $this->selection('vision')] + $values);
    $this->assertSame(ExplorerRunStatus::Error, $run->getStatus());
    $this->assertStringContainsString('decision_box', (string) $run->getError());
    $this->assertCount(1, $state->get('ai_decision_test.requests'));
  }

  /**
   * Picked images count for the model list and check, before asking.
   */
  public function testPickedImagesCount(): void {
    $state = $this->container->get('state');
    $state->set('ai_decision_test.models', ['text' => 'Text', 'one' => 'One image']);
    $state->set('ai_decision_test.capabilities', [
      'text' => new DecisionCapabilities([Capability::DecisionNoul]),
      'one' => new DecisionCapabilities([Capability::DecisionNoul, Capability::DecisionImageFiles], maxFiles: 1),
    ]);
    $values = [
      'state' => 'Text',
      'questions' => json_encode(['q' => ['type' => 'noul', 'instructions' => 'Same?']]),
      'image_reference' => ['choice' => 'recent:1'],
      'image_target' => ['choice' => 'upload', 'upload' => ['fids' => '2']],
    ];
    $element = $this->buildExplorerForm('one', $values)['setup']['model']['provider'];
    $this->assertContains(Capability::DecisionImageFiles, $element['#capabilities']);
    $this->assertArrayNotHasKey('decision_test__text', $element['provider_model']['#options']);
    $this->assertStringContainsString('supplied 2 files; the maximum is 1', (string) $element['capabilities']['details']['error']['#value']);

    // A slot without a file does not count.
    $values['image_target'] = ['choice' => 'upload', 'upload' => ['fids' => '']];
    $details = $this->buildExplorerForm('one', $values)['setup']['model']['provider']['capabilities']['details'];
    $this->assertArrayNotHasKey('error', $details);
    $this->assertSame([], $state->get('ai_decision_test.requests', []));
  }

  /**
   * The model check shows a declared minimum of choice options.
   */
  public function testChoiceMinimum(): void {
    $state = $this->container->get('state');
    $state->set('ai_decision_test.models', ['pair' => 'Pair']);
    $state->set('ai_decision_test.capabilities', [
      'pair' => new DecisionCapabilities([Capability::DecisionChoice], 8, minChoiceOptions: 2),
    ]);
    $details = $this->buildExplorerForm('pair', [
      'state' => 'Text',
      'questions' => json_encode(['q' => ['type' => 'choice', 'instructions' => 'Pick', 'criteria' => ['only' => NULL]]]),
    ])['setup']['model']['provider']['capabilities']['details'];
    $this->assertStringContainsString('Up to 8 choice options. Not declared, so checked by the provider: questions per request. Images: not supported. At least 2 options per choice question.', (string) $details['limits']['#value']);
    $this->assertStringContainsString('the minimum is 2', (string) $details['error']['#value']);
  }

}
