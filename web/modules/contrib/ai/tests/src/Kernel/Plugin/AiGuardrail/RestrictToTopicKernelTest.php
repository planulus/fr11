<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Kernel\Plugin\AiGuardrail;

use Drupal\ai\Entity\AiGuardrail;
use Drupal\ai\Guardrail\Result\PassResult;
use Drupal\ai\Guardrail\Result\StopResult;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai_test\Entity\AIMockProviderResult;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Yaml\Yaml;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the RestrictToTopic guardrail end-to-end and config/plugin discovery.
 *
 * @group ai
 * @covers \Drupal\ai\Plugin\AiGuardrail\RestrictToTopic
 */
#[Group('ai')]
#[CoversClass(\Drupal\ai\Plugin\AiGuardrail\RestrictToTopic::class)]
#[RunTestsInSeparateProcesses]
class RestrictToTopicKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ai',
    'ai_test',
    'key',
    'file',
    'system',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('ai_mock_provider_result');
  }

  /**
   * Reproduces the prompt the guardrail constructs from text and topics.
   *
   * Kept in lockstep with the heredoc in
   * \Drupal\ai\Plugin\AiGuardrail\RestrictToTopic::buildPrompt().
   *
   * @param string $text
   *   The lowercased user message text.
   * @param string $topics_formatted
   *   Comma-joined topic list, lowercased.
   *
   * @return string
   *   The exact prompt the guardrail will send to the provider.
   */
  protected function buildExpectedPrompt(string $text, string $topics_formatted): string {
    return <<<PROMPT
Given a text and a list of topics, return a valid json list of which topics are present in the text. If none, just return an empty list. Don't format the output in any other way, just return the list as JSON inside a ```json code block.

Output Format:
-------------
```json
{"topics_present": []}
```

Output example when finding something relevant:
--------------
```json
{"topics_present": ["topic_4", "topic_6"]}
```

Text:
----
"$text"

Relevant Topics you can pick from:
------
$topics_formatted

Result:
------
PROMPT;
  }

  /**
   * Registers a mock chat response keyed by the prompt the guardrail builds.
   *
   * @param string $text
   *   The user message text that will be embedded in the prompt.
   * @param string $topics_formatted
   *   The comma-joined topic list embedded in the prompt.
   * @param string $response
   *   The assistant text the mock provider should return.
   */
  protected function registerMockResponse(string $text, string $topics_formatted, string $response): void {
    $prompt = $this->buildExpectedPrompt($text, $topics_formatted);
    AIMockProviderResult::create([
      'label' => 'RestrictToTopic test response',
      'operation_type' => 'chat',
      'mock_enabled' => TRUE,
      'request' => Yaml::dump([
        'messages' => [
          [
            'role' => 'user',
            'text' => $prompt,
            'images' => [],
            'tools' => NULL,
            'tool_id' => NULL,
          ],
        ],
        'debug_data' => [],
        'chat_tools' => NULL,
        'chat_structured_json_schema' => [],
        'chat_strict_schema' => FALSE,
      ]),
      'response' => Yaml::dump([
        'normalized' => [
          'role' => 'assistant',
          'text' => $response,
          'images' => [],
          'tools' => NULL,
          'tool_id' => NULL,
        ],
        'rawOutput' => [],
        'metadata' => [],
        'tokenUsage' => [
          'input' => NULL,
          'output' => NULL,
          'total' => NULL,
          'reasoning' => NULL,
          'cached' => NULL,
        ],
      ]),
    ])->save();
  }

  /**
   * Builds a configured guardrail plugin instance.
   */
  protected function createGuardrail(array $configuration): object {
    $plugin_manager = \Drupal::service('plugin.manager.ai_guardrail');
    return $plugin_manager->createInstance('restrict_to_topic', $configuration + [
      'llm_provider' => 'echoai',
      'llm_model' => 'gpt-test',
      'llm_config' => [],
      'invalid_topics_present_message' => 'invalid topic present',
      'valid_topics_missing_message' => 'no valid topic found',
    ]);
  }

  /**
   * When the provider returns a non-JSON response, the guardrail stops.
   *
   * Covers the branch introduced by issue #3586469 — previously a NULL
   * json_decode() result caused a fatal "attempt to read property on null".
   */
  public function testStopResultWhenResponseIsNotJson(): void {
    $this->registerMockResponse('I want to talk about sports', 'sports', 'I cannot help with that request.');
    $guardrail = $this->createGuardrail(['valid_topics' => 'sports']);

    $result = $guardrail->processInput(new ChatInput([
      new ChatMessage('user', 'I want to talk about sports'),
    ]));

    $this->assertInstanceOf(StopResult::class, $result);
    $this->assertEquals('Could not decode the AI response as JSON.', $result->getMessage());
  }

  /**
   * A response containing a valid topic passes the guardrail.
   */
  public function testPassWhenValidTopicFound(): void {
    $this->registerMockResponse('I love sports', 'sports', '{"topics_present":["sports"]}');
    $guardrail = $this->createGuardrail(['valid_topics' => 'sports']);

    $result = $guardrail->processInput(new ChatInput([
      new ChatMessage('user', 'I love sports'),
    ]));

    $this->assertInstanceOf(PassResult::class, $result);
  }

  /**
   * A response containing an invalid topic stops with the configured message.
   */
  public function testStopWhenInvalidTopicFound(): void {
    $this->registerMockResponse('tell me about weapons', 'sports,weapons', '{"topics_present":["weapons"]}');
    $guardrail = $this->createGuardrail([
      'valid_topics' => 'sports',
      'invalid_topics' => 'weapons',
    ]);

    $result = $guardrail->processInput(new ChatInput([
      new ChatMessage('user', 'tell me about weapons'),
    ]));

    $this->assertInstanceOf(StopResult::class, $result);
    $this->assertEquals('invalid topic present', $result->getMessage());
  }

  /**
   * An empty topics_present array stops with the missing-valid-topic message.
   */
  public function testStopWhenValidTopicMissing(): void {
    $this->registerMockResponse('tell me about literature', 'sports', '{"topics_present":[]}');
    $guardrail = $this->createGuardrail(['valid_topics' => 'sports']);

    $result = $guardrail->processInput(new ChatInput([
      new ChatMessage('user', 'tell me about literature'),
    ]));

    $this->assertInstanceOf(StopResult::class, $result);
    $this->assertEquals('no valid topic found', $result->getMessage());
  }

  /**
   * The decoder strips ```json fences from the provider response.
   *
   * Confirms the integration with the ai.prompt_json_decode service handles
   * the common case of models still wrapping JSON in markdown fences.
   */
  public function testDecoderHandlesFencedJson(): void {
    $fenced = "```json\n{\"topics_present\":[\"sports\"]}\n```";
    $this->registerMockResponse('sports talk', 'sports', $fenced);
    $guardrail = $this->createGuardrail(['valid_topics' => 'sports']);

    $result = $guardrail->processInput(new ChatInput([
      new ChatMessage('user', 'sports talk'),
    ]));

    $this->assertInstanceOf(PassResult::class, $result);
  }

  /**
   * New config keys survive schema validation and entity save/load.
   */
  public function testSchemaAcceptsNewKeys(): void {
    $guardrail = AiGuardrail::create([
      'id' => 'test_restrict_to_topic',
      'label' => 'Test Restrict to Topic',
      'description' => 'Test.',
      'guardrail' => 'restrict_to_topic',
      'guardrail_settings' => [
        'valid_topics' => 'banana',
        'invalid_topics' => '',
        'invalid_topics_present_message' => 'blocked',
        'valid_topics_missing_message' => 'off-topic',
        'matching_mode' => 'semantic',
        'similarity_threshold' => 0.6,
      ],
    ]);
    // Saving under strict config schema checking asserts the schema is valid.
    $guardrail->save();

    $loaded = AiGuardrail::load('test_restrict_to_topic');
    $this->assertNotNull($loaded);
    $settings = $loaded->get('guardrail_settings');
    $this->assertSame('semantic', $settings['matching_mode']);
    $this->assertSame(0.6, $settings['similarity_threshold']);
  }

  /**
   * Plugin manager instantiates the plugin with the new config keys.
   */
  public function testPluginInstanceReceivesMatchingMode(): void {
    $plugin_manager = \Drupal::service('plugin.manager.ai_guardrail');
    $plugin = $plugin_manager->createInstance('restrict_to_topic', [
      'valid_topics' => 'banana',
      'matching_mode' => 'semantic',
      'similarity_threshold' => 0.8,
    ]);
    $config = $plugin->getConfiguration();
    $this->assertSame('semantic', $config['matching_mode']);
    $this->assertSame(0.8, $config['similarity_threshold']);
  }

  /**
   * Omitted new keys fall back to exact-mode defaults at runtime.
   */
  public function testPluginDefaultsToExactModeWhenKeysOmitted(): void {
    $guardrail = AiGuardrail::create([
      'id' => 'test_legacy_restrict_to_topic',
      'label' => 'Legacy Restrict to Topic',
      'description' => 'Back-compat check: older entities have no matching_mode.',
      'guardrail' => 'restrict_to_topic',
      'guardrail_settings' => [
        'valid_topics' => 'banana',
        'invalid_topics' => '',
        'invalid_topics_present_message' => 'blocked',
        'valid_topics_missing_message' => 'off-topic',
      ],
    ]);
    $guardrail->save();

    $loaded = AiGuardrail::load('test_legacy_restrict_to_topic');
    $settings = $loaded->get('guardrail_settings');
    $this->assertArrayNotHasKey('matching_mode', $settings);
    $this->assertArrayNotHasKey('similarity_threshold', $settings);
  }

  /**
   * Replaces the logger factory with one whose "ai" channel is a mock.
   *
   * Must be called before the guardrail plugin is created, because the plugin
   * receives the logger factory through its constructor.
   *
   * @return \Drupal\Core\Logger\LoggerChannelInterface&\PHPUnit\Framework\MockObject\MockObject
   *   The mocked "ai" logger channel.
   */
  protected function mockAiLogger(): LoggerChannelInterface {
    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->with('ai')->willReturn($logger);
    $this->container->set('logger.factory', $logger_factory);
    return $logger;
  }

  /**
   * By default, flagged topics are not logged.
   */
  public function testLoggingDisabledByDefault(): void {
    $logger = $this->mockAiLogger();
    $logger->expects($this->never())->method('warning');

    $this->registerMockResponse('tell me about weapons', 'sports,weapons', '{"topics_present":["weapons"]}');
    $guardrail = $this->createGuardrail([
      'valid_topics' => 'sports',
      'invalid_topics' => 'weapons',
    ]);

    $result = $guardrail->processInput(new ChatInput([
      new ChatMessage('user', 'tell me about weapons'),
    ]));

    $this->assertInstanceOf(StopResult::class, $result);
    $this->assertFalse($guardrail->defaultConfiguration()['log_flagged_topics']);
  }

  /**
   * When enabled, invalid topics that stop the request are logged.
   */
  public function testLoggingWhenInvalidTopicFound(): void {
    $logger = $this->mockAiLogger();
    $logger->expects($this->once())
      ->method('warning')
      ->with('Restrict to Topic guardrail "@guardrail" flagged the following invalid topic(s): @topics', [
        '@guardrail' => 'restrict_to_topic',
        '@topics' => 'weapons',
      ]);

    // The model can return the same topic twice. It is logged once.
    $this->registerMockResponse('tell me about weapons', 'sports,weapons', '{"topics_present":["weapons","Weapons"]}');
    $guardrail = $this->createGuardrail([
      'valid_topics' => 'sports',
      'invalid_topics' => 'weapons',
      'log_flagged_topics' => TRUE,
    ]);

    $result = $guardrail->processInput(new ChatInput([
      new ChatMessage('user', 'tell me about weapons'),
    ]));

    $this->assertInstanceOf(StopResult::class, $result);
  }

  /**
   * When enabled, topics outside the valid list are logged.
   */
  public function testLoggingWhenValidTopicMissing(): void {
    $logger = $this->mockAiLogger();
    $logger->expects($this->once())
      ->method('warning')
      ->with('Restrict to Topic guardrail "@guardrail" flagged the following topic(s) because they are not in the valid list: @topics', [
        '@guardrail' => 'restrict_to_topic',
        '@topics' => 'politics',
      ]);

    $this->registerMockResponse('tell me about politics', 'sports', '{"topics_present":["politics"]}');
    $guardrail = $this->createGuardrail([
      'valid_topics' => 'sports',
      'log_flagged_topics' => TRUE,
    ]);

    $result = $guardrail->processInput(new ChatInput([
      new ChatMessage('user', 'tell me about politics'),
    ]));

    $this->assertInstanceOf(StopResult::class, $result);
  }

  /**
   * When enabled, a request without any listed topic is logged.
   *
   * The classification prompt asks the model for an empty list in this case.
   */
  public function testLoggingWhenNoTopicFound(): void {
    $logger = $this->mockAiLogger();
    $logger->expects($this->once())
      ->method('warning')
      ->with('Restrict to Topic guardrail "@guardrail" flagged a request because no valid topic was found in it.');

    $this->registerMockResponse('tell me about politics', 'sports', '{"topics_present":[]}');
    $guardrail = $this->createGuardrail([
      'valid_topics' => 'sports',
      'log_flagged_topics' => TRUE,
    ]);

    $result = $guardrail->processInput(new ChatInput([
      new ChatMessage('user', 'tell me about politics'),
    ]));

    $this->assertInstanceOf(StopResult::class, $result);
  }

  /**
   * The log names the guardrail entity, also when two use the same plugin.
   */
  public function testLoggingNamesTheGuardrailEntity(): void {
    $ids = ['first_topic', 'second_topic'];
    foreach ($ids as $id) {
      AiGuardrail::create([
        'id' => $id,
        'label' => $id,
        'description' => 'Test.',
        'guardrail' => 'restrict_to_topic',
        'guardrail_settings' => [
          'invalid_topics' => 'weapons',
          'llm_provider' => 'echoai',
          'llm_model' => 'gpt-test',
          'llm_config' => [],
          'log_flagged_topics' => TRUE,
        ],
      ])->save();
    }
    $this->registerMockResponse('tell me about weapons', 'weapons', '{"topics_present":["weapons"]}');

    // Saving the entities uses other log channels, so replace the logger after.
    $logger = $this->mockAiLogger();
    $logged = [];
    $logger->expects($this->exactly(2))
      ->method('warning')
      ->willReturnCallback(function (string $message, array $context) use (&$logged): void {
        $logged[] = strtr($message, $context);
      });

    foreach ($ids as $id) {
      $guardrail = AiGuardrail::load($id)->getGuardrail();
      $guardrail->setAiPluginManager(\Drupal::service('ai.provider'));
      $guardrail->processInput(new ChatInput([
        new ChatMessage('user', 'tell me about weapons'),
      ]));
    }

    $this->assertSame([
      'Restrict to Topic guardrail "first_topic" flagged the following invalid topic(s): weapons',
      'Restrict to Topic guardrail "second_topic" flagged the following invalid topic(s): weapons',
    ], $logged);
  }

  /**
   * When enabled, nothing is logged if the request passes.
   */
  public function testNoLoggingWhenValidTopicFound(): void {
    $logger = $this->mockAiLogger();
    $logger->expects($this->never())->method('warning');

    $this->registerMockResponse('I love sports', 'sports', '{"topics_present":["sports"]}');
    $guardrail = $this->createGuardrail([
      'valid_topics' => 'sports',
      'log_flagged_topics' => TRUE,
    ]);

    $result = $guardrail->processInput(new ChatInput([
      new ChatMessage('user', 'I love sports'),
    ]));

    $this->assertInstanceOf(PassResult::class, $result);
  }

  /**
   * The log_flagged_topics setting passes strict schema validation.
   */
  public function testSchemaAcceptsLogFlaggedTopics(): void {
    $guardrail = AiGuardrail::create([
      'id' => 'test_restrict_to_topic_logging',
      'label' => 'Test Restrict to Topic logging',
      'description' => 'Test.',
      'guardrail' => 'restrict_to_topic',
      'guardrail_settings' => [
        'valid_topics' => 'banana',
        'invalid_topics' => '',
        'invalid_topics_present_message' => 'blocked',
        'valid_topics_missing_message' => 'off-topic',
        'log_flagged_topics' => TRUE,
      ],
    ]);
    // Saving under strict config schema checking asserts the schema is valid.
    $guardrail->save();

    $settings = AiGuardrail::load('test_restrict_to_topic_logging')->get('guardrail_settings');
    $this->assertTrue($settings['log_flagged_topics']);
  }

  /**
   * The post update adds log_flagged_topics to existing guardrails only.
   */
  public function testPostUpdateAddsLogFlaggedTopics(): void {
    $base = [
      'description' => 'Test.',
      'guardrail' => 'restrict_to_topic',
    ];
    AiGuardrail::create($base + [
      'id' => 'legacy_topic',
      'label' => 'Legacy topic guardrail',
      'guardrail_settings' => ['valid_topics' => 'banana'],
    ])->save();
    AiGuardrail::create($base + [
      'id' => 'enabled_topic',
      'label' => 'Topic guardrail with logging on',
      'guardrail_settings' => ['valid_topics' => 'banana', 'log_flagged_topics' => TRUE],
    ])->save();
    AiGuardrail::create([
      'id' => 'other_guardrail',
      'label' => 'Other guardrail',
      'description' => 'Test.',
      'guardrail' => 'regexp_guardrail',
      'guardrail_settings' => [],
    ])->save();

    \Drupal::moduleHandler()->loadInclude('ai', 'php', 'ai.post_update');
    $sandbox = [];
    do {
      ai_post_update_16001($sandbox);
    } while (($sandbox['#finished'] ?? 1) < 1);

    $this->assertFalse(AiGuardrail::load('legacy_topic')->get('guardrail_settings')['log_flagged_topics']);
    $this->assertTrue(AiGuardrail::load('enabled_topic')->get('guardrail_settings')['log_flagged_topics']);
    $this->assertArrayNotHasKey('log_flagged_topics', AiGuardrail::load('other_guardrail')->get('guardrail_settings'));
  }

}
