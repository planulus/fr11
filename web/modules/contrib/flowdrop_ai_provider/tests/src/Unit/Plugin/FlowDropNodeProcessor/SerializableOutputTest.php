<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ai_provider\Unit\Plugin\FlowDropNodeProcessor;

use Drupal\ai\Dto\TokenUsageDto;
use Drupal\ai\OperationType\Decision\DecisionInput;
use Drupal\ai\OperationType\Decision\DecisionInterface;
use Drupal\ai\OperationType\Decision\DecisionOutput;
use Drupal\ai\OperationType\Decision\DecisionResponse;
use Drupal\ai\OperationType\Decision\Value\ChoiceAnswer;
use Drupal\ai\OperationType\Decision\Value\NoulAnswer;
use Drupal\ai\OperationType\ExtractiveQuestionAnswering\ExtractiveQuestionAnsweringInterface;
use Drupal\ai\OperationType\ExtractiveQuestionAnswering\ExtractiveQuestionAnsweringItem;
use Drupal\ai\OperationType\ExtractiveQuestionAnswering\ExtractiveQuestionAnsweringOutput;
use Drupal\ai\OperationType\GenericType\AudioFile;
use Drupal\ai\OperationType\GenericType\ImageFile;
use Drupal\ai\OperationType\Moderation\ModerationInterface;
use Drupal\ai\OperationType\Moderation\ModerationOutput;
use Drupal\ai\OperationType\Moderation\ModerationResponse;
use Drupal\ai\OperationType\TextClassification\TextClassificationInput;
use Drupal\ai\OperationType\TextClassification\TextClassificationInterface;
use Drupal\ai\OperationType\TextClassification\TextClassificationItem;
use Drupal\ai\OperationType\TextClassification\TextClassificationOutput;
use Drupal\ai\OperationType\TextToImage\TextToImageInterface;
use Drupal\ai\OperationType\TextToImage\TextToImageOutput;
use Drupal\ai\OperationType\TextToSpeech\TextToSpeechInterface;
use Drupal\ai\OperationType\TextToSpeech\TextToSpeechOutput;
use Drupal\ai\OperationType\TranslateText\TranslateTextInterface;
use Drupal\ai\OperationType\TranslateText\TranslateTextOutput;
use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop_ai_provider\Cost\CostCalculatorInterface;
use Drupal\flowdrop_ai_provider\Cost\NullCostCalculator;
use Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor\Decision;
use Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor\ExtractiveQuestionAnswering;
use Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor\Moderation;
use Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor\TextClassification;
use Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor\TextToImage;
use Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor\TextToSpeech;
use Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor\TranslateText;
use Drupal\flowdrop_ai_provider\Service\AiModelService;
use Drupal\flowdrop_ai_provider\Service\SecureFileLoader;
use Drupal\flowdrop_ai_provider\Service\TokenUsageBuilder;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Tests that node processors reduce AI responses to serializable output.
 *
 * FlowDrop 2.x rejects node output that is not JSON-serializable, so each
 * processor must unwrap the ai module's response objects itself.
 *
 * @group flowdrop_ai_provider
 */
class SerializableOutputTest extends TestCase {

  /**
   * Mock AI model service.
   */
  protected AiModelService|MockObject $aiModelService;

  /**
   * Mock AI provider manager.
   */
  protected PluginManagerInterface|MockObject $aiProviderManager;

  /**
   * Mock logger channel factory.
   */
  protected LoggerChannelFactoryInterface|MockObject $loggerFactory;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->aiModelService = $this->createMock(AiModelService::class);
    $this->aiProviderManager = $this->createMock(PluginManagerInterface::class);

    $this->loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $this->loggerFactory->method('get')
      ->willReturn($this->createMock(LoggerChannelInterface::class));

    $this->aiModelService->method('getModel')
      ->willReturn(['provider' => 'openai']);
  }

  /**
   * Asserts a processor output survives the runtime's serializability check.
   *
   * @param array $output
   *   The output returned by a processor.
   */
  protected function assertSerializable(array $output): void {
    foreach ($output as $key => $value) {
      $this->assertFalse(
        is_object($value),
        sprintf('Output key "%s" holds an object and would be rejected.', $key)
      );
    }
    $this->assertIsString(json_encode($output, JSON_THROW_ON_ERROR));
  }

  /**
   * Builds a ParameterBag mock resolving the given values.
   *
   * @param array $values
   *   Parameter name to value.
   */
  protected function params(array $values): ParameterBagInterface|MockObject {
    $params = $this->createMock(ParameterBagInterface::class);
    $params->method('getString')
      ->willReturnCallback(fn(string $key, string $default = '') => (string) ($values[$key] ?? $default));
    $params->method('getInt')
      ->willReturnCallback(fn(string $key, int $default = 0) => (int) ($values[$key] ?? $default));
    $params->method('getArray')
      ->willReturnCallback(fn(string $key, array $default = []) => (array) ($values[$key] ?? $default));
    $params->method('get')
      ->willReturnCallback(fn(string $key, $default = NULL) => $values[$key] ?? $default);

    return $params;
  }

  /**
   * Tests that generated images are reduced to base64 arrays.
   */
  public function testTextToImageReturnsSerializableImages(): void {
    $provider = $this->createMock(TextToImageInterface::class);
    $provider->method('textToImage')->willReturn(
      new TextToImageOutput([new ImageFile('rawbytes', 'image/png', 'out.png')], NULL, NULL)
    );
    $this->aiProviderManager->method('createInstance')->willReturn($provider);

    $processor = new TextToImage([], 'text_to_image', [], $this->loggerFactory, $this->aiModelService, $this->aiProviderManager);
    $output = $processor->process($this->params(['prompt' => 'a cat', 'model' => 'dall-e-3']));

    $this->assertSerializable($output);
    $this->assertSame('data:image/png;base64,' . base64_encode('rawbytes'), $output['images'][0]['base64']);
    $this->assertSame('image/png', $output['images'][0]['mime_type']);
  }

  /**
   * Tests that generated audio is reduced to base64 arrays.
   */
  public function testTextToSpeechReturnsSerializableAudio(): void {
    $provider = $this->createMock(TextToSpeechInterface::class);
    $provider->method('textToSpeech')->willReturn(
      new TextToSpeechOutput([new AudioFile('wavbytes', 'audio/wav', 'out.wav')], NULL, NULL)
    );
    $this->aiProviderManager->method('createInstance')->willReturn($provider);

    $processor = new TextToSpeech([], 'text_to_speech', [], $this->loggerFactory, $this->aiModelService, $this->aiProviderManager);
    $output = $processor->process($this->params(['text' => 'hello', 'model' => 'tts-1']));

    $this->assertSerializable($output);
    $this->assertSame('data:audio/wav;base64,' . base64_encode('wavbytes'), $output['audio_files'][0]['base64']);
  }

  /**
   * Tests that the moderation verdict object is unwrapped.
   */
  public function testModerationUnwrapsResponseObject(): void {
    // TranslatableMarkup needs the container to render, so stub __toString().
    $message = $this->createMock(TranslatableMarkup::class);
    $message->method('__toString')->willReturn('Flagged.');

    $provider = $this->createMock(ModerationInterface::class);
    $provider->method('moderation')->willReturn(new ModerationOutput(
      new ModerationResponse(TRUE, ['violence' => 0.9], $message),
      NULL,
      NULL
    ));
    $this->aiProviderManager->method('createInstance')->willReturn($provider);

    $processor = new Moderation([], 'moderation', [], $this->loggerFactory, $this->aiModelService, $this->aiProviderManager);
    $output = $processor->process($this->params(['text' => 'something', 'model' => 'omni-moderation']));

    $this->assertSerializable($output);
    $this->assertTrue($output['flagged']);
    $this->assertSame(['violence' => 0.9], $output['information']);
  }

  /**
   * Tests that a string-normalized response is read as a string.
   */
  public function testTranslateTextReadsStringNormalized(): void {
    $provider = $this->createMock(TranslateTextInterface::class);
    $provider->method('translateText')->willReturn(
      new TranslateTextOutput('Hallo Welt', NULL, NULL)
    );
    $this->aiProviderManager->method('createInstance')->willReturn($provider);

    $processor = new TranslateText([], 'translate_text', [], $this->loggerFactory, $this->aiModelService, $this->aiProviderManager);
    $output = $processor->process($this->params([
      'text' => 'Hello world',
      'source_language' => 'en',
      'target_language' => 'de',
      'model' => 'gpt-4',
    ]));

    $this->assertSerializable($output);
    $this->assertSame('Hallo Welt', $output['translated_text']);
  }

  /**
   * Tests that text classification items are unwrapped and ranked.
   */
  public function testTextClassificationUnwrapsItems(): void {
    $provider = $this->createMock(TextClassificationInterface::class);
    $provider->expects($this->once())
      ->method('textClassification')
      ->with($this->callback(fn(TextClassificationInput $input) => $input->getText() === 'I love it'
        && $input->getLabels() === ['positive', 'negative']))
      ->willReturn(new TextClassificationOutput([
        new TextClassificationItem('negative', 0.1),
        new TextClassificationItem('positive', 0.9),
      ], NULL, NULL));
    $this->aiProviderManager->method('createInstance')->willReturn($provider);

    $processor = new TextClassification([], 'text_classification', [], $this->loggerFactory, $this->aiModelService, $this->aiProviderManager);
    $output = $processor->process($this->params([
      'text' => 'I love it',
      'labels' => ['positive', '', 'negative'],
      'model' => 'bart-large-mnli',
    ]));

    $this->assertSerializable($output);
    $this->assertSame('positive', $output['top_label']);
    $this->assertCount(2, $output['classifications']);
    $this->assertSame(0.9, $output['classifications'][1]['confidence']);
  }

  /**
   * Tests that extractive answers are unwrapped and the best one surfaced.
   */
  public function testExtractiveQuestionAnsweringUnwrapsItems(): void {
    $provider = $this->createMock(ExtractiveQuestionAnsweringInterface::class);
    $provider->method('extractiveQuestionAnswering')->willReturn(new ExtractiveQuestionAnsweringOutput([
      new ExtractiveQuestionAnsweringItem('Paris', 0.95, 0, 5),
      new ExtractiveQuestionAnsweringItem('France', 0.2, 20, 26),
    ], NULL, NULL));
    $this->aiProviderManager->method('createInstance')->willReturn($provider);

    $processor = new ExtractiveQuestionAnswering([], 'extractive_question_answering', [], $this->loggerFactory, $this->aiModelService, $this->aiProviderManager);
    $output = $processor->process($this->params([
      'question' => 'What is the capital?',
      'context' => 'Paris is the capital of France.',
      'model' => 'roberta-squad',
    ]));

    $this->assertSerializable($output);
    $this->assertSame('Paris', $output['answer']);
    $this->assertSame(['answer' => 'France', 'score' => 0.2, 'start' => 20, 'end' => 26], $output['answers'][1]);
  }

  /**
   * Tests that decision answers are unwrapped and JSON questions decoded.
   */
  public function testDecisionUnwrapsResponse(): void {
    // The Decision operation type is in drupal/ai since 1.6.0-beta1, and this
    // module still allows drupal/ai ^1.5. Remove this guard once drupal/ai
    // ^1.6 is required.
    if (!interface_exists(DecisionInterface::class)) {
      $this->markTestSkipped('Requires drupal/ai with the Decision operation type (1.6+).');
    }

    $provider = $this->createMock(DecisionInterface::class);
    $provider->expects($this->once())
      ->method('decision')
      ->with($this->callback(fn(DecisionInput $input) => array_keys($input->getQuestions()) === ['spam', 'tone'] && $input->getFiles() === []))
      ->willReturn(new DecisionOutput(new DecisionResponse([
        'spam' => new NoulAnswer(0.1),
        'tone' => new ChoiceAnswer('friendly', ['friendly' => 0.8, 'hostile' => 0.2], 0.8),
      ], 'judge-1', new TokenUsageDto(10, 2, 12)), NULL, NULL));
    $this->aiProviderManager->method('createInstance')->willReturn($provider);

    $cost = [
      'input' => 0.1,
      'output' => 0.2,
      'cached' => 0.0,
      'cache_write' => 0.0,
      'total' => 0.3,
      'currency' => 'USD',
    ];
    $calculator = $this->createMock(CostCalculatorInterface::class);
    $calculator->expects($this->once())
      ->method('calculate')
      ->with('openai', 'judge-1', $this->callback(fn(array $usage) => $usage['input'] === 10))
      ->willReturn($cost);

    $processor = new Decision([], 'decision', [], $this->loggerFactory, $this->aiModelService, $this->aiProviderManager, $this->createMock(SecureFileLoader::class), new TokenUsageBuilder($calculator));
    $output = $processor->process($this->params([
      'state' => 'Thanks for your help!',
      'questions' => json_encode([
        'spam' => ['type' => 'noul', 'instructions' => 'Is this message spam?'],
        'tone' => [
          'type' => 'choice',
          'instructions' => 'What is the tone?',
          'criteria' => ['friendly' => NULL, 'hostile' => NULL],
        ],
      ]),
      'model' => 'judge-1',
    ]));

    $this->assertSerializable($output);
    $this->assertSame(['type' => 'noul', 'noul' => 0.1], $output['answers']['spam']);
    $this->assertSame('friendly', $output['answers']['tone']['choice']);
    // The usage has the same keys as on the Chat node, and is priced.
    $this->assertSame([
      'input' => 10,
      'output' => 2,
      'total' => 12,
      'reasoning' => NULL,
      'cached' => NULL,
      'cache_write' => NULL,
      'cost' => $cost,
    ], $output['usage']);
  }

  /**
   * Tests that a decision without questions is rejected before the provider.
   */
  public function testDecisionRequiresQuestions(): void {
    $this->aiProviderManager->expects($this->never())->method('createInstance');

    $processor = new Decision([], 'decision', [], $this->loggerFactory, $this->aiModelService, $this->aiProviderManager, $this->createMock(SecureFileLoader::class), new TokenUsageBuilder(new NullCostCalculator()));

    $this->expectException(\InvalidArgumentException::class);
    $processor->process($this->params(['state' => 'x', 'questions' => '', 'model' => 'judge-1']));
  }

}
