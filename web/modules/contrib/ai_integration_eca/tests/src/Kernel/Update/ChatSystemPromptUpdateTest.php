<?php

namespace Drupal\Tests\ai_integration_eca\Kernel\Update;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Component\Serialization\Yaml;

/**
 * Kernel tests for the post update moving the Chat system prompt.
 *
 * @group ai
 *
 * @see ai_integration_eca_post_update_chat_system_prompt()
 */
#[Group('ai')]
#[RunTestsInSeparateProcesses]
class ChatSystemPromptUpdateTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ai',
    'ai_integration_eca',
    'eca',
    'eca_log',
    'file',
    'key',
    'modeler_api',
    'system',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    require_once $this->root . '/' . \Drupal::service('extension.list.module')->getPath('ai_integration_eca') . '/ai_integration_eca.post_update.php';
  }

  /**
   * The legacy keys move into the new field and leave the provider settings.
   */
  public function testSystemPromptIsMoved(): void {
    $this->createModel('legacy', [
      'Activity_chat' => [
        'plugin' => 'ai_integration_eca_execute_chat',
        'label' => 'Chat',
        'configuration' => [
          'model' => 'echoai__ai',
          'token_result' => 'chat_output',
          'config' => "system_name: charles\nsystem_prompt: 'You are an English butler.'\ntemperature: 0.5\n",
          'prompt' => 'Describe [node:title]',
        ],
        'successors' => [],
      ],
    ]);

    $message = ai_integration_eca_post_update_chat_system_prompt();

    $configuration = $this->actionConfiguration('legacy', 'Activity_chat');
    $this->assertSame('You are an English butler.', $configuration['system_prompt']);
    $this->assertSame(Yaml::encode(['temperature' => 0.5]), $configuration['config']);
    $this->assertArrayNotHasKey('system_name', Yaml::decode($configuration['config']));
    $this->assertStringContainsString('eca.eca.legacy / Activity_chat', $message);
  }

  /**
   * A model configuration holding nothing else is emptied out.
   */
  public function testModelConfigurationIsEmptiedWhenNothingIsLeft(): void {
    $this->createModel('only_prompt', [
      'Activity_chat' => [
        'plugin' => 'ai_integration_eca_execute_chat',
        'label' => 'Chat',
        'configuration' => [
          'model' => 'echoai__ai',
          'config' => "system_name: system\nsystem_prompt: 'You are a helpful assistant.'\n",
          'prompt' => 'Hello',
        ],
        'successors' => [],
      ],
    ]);

    ai_integration_eca_post_update_chat_system_prompt();

    $configuration = $this->actionConfiguration('only_prompt', 'Activity_chat');
    $this->assertSame('You are a helpful assistant.', $configuration['system_prompt']);
    $this->assertSame('', $configuration['config']);
  }

  /**
   * A prompt already entered in the new field is not overwritten.
   */
  public function testExistingSystemPromptWins(): void {
    $this->createModel('both', [
      'Activity_chat' => [
        'plugin' => 'ai_integration_eca_execute_chat',
        'label' => 'Chat',
        'configuration' => [
          'model' => 'echoai__ai',
          'system_prompt' => 'The one in the field.',
          'config' => "system_prompt: 'The one in the YAML.'\n",
          'prompt' => 'Hello',
        ],
        'successors' => [],
      ],
    ]);

    ai_integration_eca_post_update_chat_system_prompt();

    $configuration = $this->actionConfiguration('both', 'Activity_chat');
    $this->assertSame('The one in the field.', $configuration['system_prompt']);
    $this->assertSame('', $configuration['config']);
  }

  /**
   * Actions without a legacy key, and other plugins, are left alone.
   */
  public function testUnaffectedActionsAreUntouched(): void {
    $config = "# Keep this comment.\ntemperature: 0.5\n";
    $this->createModel('untouched', [
      'Activity_chat' => [
        'plugin' => 'ai_integration_eca_execute_chat',
        'label' => 'Chat',
        'configuration' => [
          'model' => 'echoai__ai',
          'config' => $config,
          'prompt' => 'Hello',
        ],
        'successors' => [],
      ],
      'Activity_other' => [
        'plugin' => 'eca_write_log_message',
        'label' => 'Log',
        'configuration' => [
          'channel' => 'ai_eca',
          'severity' => 7,
          'message' => 'Not a chat action.',
        ],
        'successors' => [],
      ],
    ]);

    $message = ai_integration_eca_post_update_chat_system_prompt();

    // The comment and the layout of an untouched field survive.
    $this->assertSame($config, $this->actionConfiguration('untouched', 'Activity_chat')['config']);
    // An action of another plugin is passed over, whatever it holds.
    $this->assertSame('Not a chat action.', $this->actionConfiguration('untouched', 'Activity_other')['message']);
    $this->assertSame('No Chat action carried a system prompt in its model configuration.', $message);
  }

  /**
   * Model configuration that is not valid YAML is reported, not rewritten.
   */
  public function testUnparsableConfigurationIsReported(): void {
    $config = "system_prompt: 'unbalanced\n\tand indented with a tab";
    $this->createModel('broken', [
      'Activity_chat' => [
        'plugin' => 'ai_integration_eca_execute_chat',
        'label' => 'Chat',
        'configuration' => [
          'model' => 'echoai__ai',
          'config' => $config,
          'prompt' => 'Hello',
        ],
        'successors' => [],
      ],
    ]);

    $message = ai_integration_eca_post_update_chat_system_prompt();

    $this->assertSame($config, $this->actionConfiguration('broken', 'Activity_chat')['config']);
    $this->assertStringContainsString('not valid YAML', $message);
    $this->assertStringContainsString('eca.eca.broken / Activity_chat', $message);
  }

  /**
   * The BPMN diagram embedded in the model gets the same change.
   */
  public function testEmbeddedDiagramIsRewritten(): void {
    $this->requireModelerApiSettings();
    $this->createModel('diagram', [
      'Activity_chat' => [
        'plugin' => 'ai_integration_eca_execute_chat',
        'label' => 'Chat',
        'configuration' => [
          'model' => 'echoai__ai',
          'config' => "system_name: charles\nsystem_prompt: 'You are an English butler.'\ntemperature: 0.5\n",
          'prompt' => 'Describe [node:title]',
        ],
        'successors' => [],
      ],
    ], [
      'modeler_id' => 'bpmn_io',
      'data' => $this->diagram(),
    ]);

    ai_integration_eca_post_update_chat_system_prompt();

    $diagram = \Drupal::configFactory()->get('eca.eca.diagram')->get('third_party_settings.modeler_api.data');
    $this->assertDiagramWasRewritten($diagram);
  }

  /**
   * A diagram stored in a data model of its own gets the same change.
   */
  public function testSeparatelyStoredDiagramIsRewritten(): void {
    $this->requireModelerApiSettings();
    $diagram = $this->diagram();
    \Drupal::configFactory()->getEditable('modeler_api.data_model.eca_bpmn_io_separate')
      ->setData([
        'langcode' => 'en',
        'status' => TRUE,
        'dependencies' => [],
        'id' => 'eca_bpmn_io_separate',
        'data' => $diagram,
      ])
      ->save();
    $this->createModel('separate', [
      'Activity_chat' => [
        'plugin' => 'ai_integration_eca_execute_chat',
        'label' => 'Chat',
        'configuration' => [
          'model' => 'echoai__ai',
          'config' => "system_name: charles\nsystem_prompt: 'You are an English butler.'\ntemperature: 0.5\n",
          'prompt' => 'Describe [node:title]',
        ],
        'successors' => [],
      ],
    ], [
      'modeler_id' => 'bpmn_io',
      'data' => 'hash:' . hash('md5', $diagram),
    ]);

    ai_integration_eca_post_update_chat_system_prompt();

    $stored = \Drupal::configFactory()->get('modeler_api.data_model.eca_bpmn_io_separate')->get('data');
    $this->assertDiagramWasRewritten($stored);
    // The hash kept next to the model follows the rewritten diagram, or the
    // modeler would read the diagram as corrupted and throw it away.
    $this->assertSame(
      'hash:' . hash('md5', $stored),
      \Drupal::configFactory()->get('eca.eca.separate')->get('third_party_settings.modeler_api.data')
    );
  }

  /**
   * Asserts that a diagram carries the migrated configuration.
   *
   * @param string $diagram
   *   The diagram to check.
   */
  protected function assertDiagramWasRewritten(string $diagram): void {
    $this->assertStringContainsString('<camunda:string>You are an English butler.</camunda:string>', $diagram);
    $this->assertStringContainsString('name="system_prompt"', $diagram);
    $this->assertStringNotContainsString('system_name: charles', $diagram);
    $this->assertStringContainsString(rtrim(Yaml::encode(['temperature' => 0.5])), $diagram);
    // The new field sits in front of the prompt, where the action form has it.
    $this->assertLessThan(
      strpos($diagram, 'name="prompt"'),
      strpos($diagram, 'name="system_prompt"')
    );
  }

  /**
   * Skips a test when an ECA model has no room for the Modeler API settings.
   *
   * The diagram lives in the third-party settings of the model, which only
   * carry a schema once ECA hands its storage to the Modeler API. Before that
   * there is no diagram next to the model to rewrite, so there is nothing for
   * these tests to assert.
   */
  protected function requireModelerApiSettings(): void {
    $typedConfig = \Drupal::service('config.typed');
    $definition = $typedConfig->getDefinition('eca.eca.schema_probe');
    $type = str_replace(
      '[%key]',
      'modeler_api',
      $definition['mapping']['third_party_settings']['sequence']['type'] ?? ''
    );
    if (!array_key_exists($type, $typedConfig->getDefinitions())) {
      $this->markTestSkipped('The installed ECA version stores no Modeler API settings on a model.');
    }
  }

  /**
   * Creates an ECA configuration object holding the given actions.
   *
   * The raw configuration is written directly, because that is the shape the
   * update works on and it keeps the test independent of what saving an ECA
   * entity does on the side.
   *
   * @param string $id
   *   The ID of the model.
   * @param array $actions
   *   The actions of the model.
   * @param array|null $modelerSettings
   *   The third-party settings of the Modeler API, if any.
   */
  protected function createModel(string $id, array $actions, ?array $modelerSettings = NULL): void {
    $data = [
      'langcode' => 'en',
      'status' => TRUE,
      'dependencies' => [],
      'id' => $id,
      'weight' => 0,
      'events' => [],
      'conditions' => [],
      'gateways' => [],
      'actions' => $actions,
    ];
    if ($modelerSettings !== NULL) {
      $data['third_party_settings']['modeler_api'] = $modelerSettings;
    }
    \Drupal::configFactory()->getEditable('eca.eca.' . $id)->setData($data)->save();
  }

  /**
   * Reads the configuration of a single action back.
   *
   * @param string $id
   *   The ID of the model.
   * @param string $actionId
   *   The ID of the action.
   *
   * @return array
   *   The action configuration.
   */
  protected function actionConfiguration(string $id, string $actionId): array {
    return \Drupal::configFactory()->get('eca.eca.' . $id)->get('actions')[$actionId]['configuration'];
  }

  /**
   * Returns a BPMN diagram holding a Chat action with the legacy keys.
   *
   * @return string
   *   The diagram.
   */
  protected function diagram(): string {
    return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<bpmn2:definitions xmlns:bpmn2="http://www.omg.org/spec/BPMN/20100524/MODEL" xmlns:camunda="http://camunda.org/schema/1.0/bpmn" id="sample-diagram" targetNamespace="http://bpmn.io/schema/bpmn">
  <bpmn2:process id="Process_test" name="Test" isExecutable="true">
    <bpmn2:task id="Activity_chat" name="Chat" camunda:modelerTemplate="org.drupal.action.ai_integration_eca_execute_chat">
      <bpmn2:extensionElements>
        <camunda:properties>
          <camunda:property name="pluginid" value="ai_integration_eca_execute_chat" />
        </camunda:properties>
        <camunda:field name="model">
          <camunda:string>echoai__ai</camunda:string>
        </camunda:field>
        <camunda:field name="config">
          <camunda:string>system_name: charles
system_prompt: 'You are an English butler.'
temperature: 0.5</camunda:string>
        </camunda:field>
        <camunda:field name="prompt">
          <camunda:string>Describe [node:title]</camunda:string>
        </camunda:field>
      </bpmn2:extensionElements>
    </bpmn2:task>
  </bpmn2:process>
</bpmn2:definitions>
XML;
  }

}
