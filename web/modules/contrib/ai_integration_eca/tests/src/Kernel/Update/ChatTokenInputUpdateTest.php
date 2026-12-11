<?php

namespace Drupal\Tests\ai_integration_eca\Kernel\Update;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for the post update removing the dead Chat token input.
 *
 * @group ai
 *
 * @see ai_integration_eca_post_update_remove_chat_token_input()
 */
#[Group('ai')]
#[RunTestsInSeparateProcesses]
class ChatTokenInputUpdateTest extends KernelTestBase {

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
    // The raw config written by these tests has no schema for the dead token
    // input key, so strict schema checking is disabled before the kernel
    // boots. Assigning instead of redeclaring the property keeps this
    // compatible with Drupal 12 (typed bool) and Drupal 10/11 (untyped).
    $this->strictConfigSchema = FALSE;
    parent::setUp();
    require_once $this->root . '/' . \Drupal::service('extension.list.module')->getPath('ai_integration_eca') . '/ai_integration_eca.post_update.php';
  }

  /**
   * The dead token input key is removed and the other keys are untouched.
   */
  public function testChatTokenInputIsRemoved(): void {
    $this->createModel('chat', [
      'Activity_chat' => [
        'plugin' => 'ai_integration_eca_execute_chat',
        'label' => 'Chat',
        'configuration' => [
          'model' => 'echoai__ai',
          'token_input' => 'input',
          'token_result' => 'chat_output',
          'config' => '',
          'prompt' => 'Describe [node:title]',
          'schema' => '',
        ],
        'successors' => [],
      ],
    ]);

    $message = ai_integration_eca_post_update_remove_chat_token_input();

    $configuration = $this->actionConfiguration('chat', 'Activity_chat');
    $this->assertArrayNotHasKey('token_input', $configuration);
    $this->assertSame('echoai__ai', $configuration['model']);
    $this->assertSame('chat_output', $configuration['token_result']);
    $this->assertSame('Describe [node:title]', $configuration['prompt']);
    $this->assertStringContainsString('eca.eca.chat / Activity_chat', $message);
  }

  /**
   * An action of another plugin keeps its token input.
   */
  public function testOtherActionIsUntouched(): void {
    $this->createModel('moderation', [
      'Activity_moderation' => [
        'plugin' => 'ai_integration_eca_execute_moderation',
        'label' => 'Moderation',
        'configuration' => [
          'model' => 'echoai__ai',
          'token_input' => 'input',
          'token_result' => 'mod_output',
        ],
        'successors' => [],
      ],
    ]);

    $message = ai_integration_eca_post_update_remove_chat_token_input();

    $this->assertSame('input', $this->actionConfiguration('moderation', 'Activity_moderation')['token_input']);
    $this->assertSame('No Chat or Text to Image action carried a token input.', $message);
  }

  /**
   * A model with no token input anywhere is reported as unchanged.
   */
  public function testNoTokenInputReportsNoChange(): void {
    $this->createModel('none', [
      'Activity_chat' => [
        'plugin' => 'ai_integration_eca_execute_chat',
        'label' => 'Chat',
        'configuration' => [
          'model' => 'echoai__ai',
          'token_result' => 'chat_output',
          'prompt' => 'Describe [node:title]',
        ],
        'successors' => [],
      ],
    ]);

    $message = ai_integration_eca_post_update_remove_chat_token_input();

    $this->assertSame('No Chat or Text to Image action carried a token input.', $message);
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
          'token_input' => 'input',
          'token_result' => 'chat_output',
          'prompt' => 'Describe [node:title]',
        ],
        'successors' => [],
      ],
    ], [
      'modeler_id' => 'bpmn_io',
      'data' => $this->diagram(),
    ]);

    ai_integration_eca_post_update_remove_chat_token_input();

    $diagram = \Drupal::configFactory()->get('eca.eca.diagram')->get('third_party_settings.modeler_api.data');
    $this->assertStringNotContainsString('name="token_input"', $diagram);
    $this->assertStringContainsString('name="prompt"', $diagram);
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
          'token_input' => 'input',
          'token_result' => 'chat_output',
          'prompt' => 'Describe [node:title]',
        ],
        'successors' => [],
      ],
    ], [
      'modeler_id' => 'bpmn_io',
      'data' => 'hash:' . hash('md5', $diagram),
    ]);

    ai_integration_eca_post_update_remove_chat_token_input();

    $stored = \Drupal::configFactory()->get('modeler_api.data_model.eca_bpmn_io_separate')->get('data');
    $this->assertStringNotContainsString('name="token_input"', $stored);
    // The hash kept next to the model follows the rewritten diagram, or the
    // modeler would read the diagram as corrupted and throw it away.
    $this->assertSame(
      'hash:' . hash('md5', $stored),
      \Drupal::configFactory()->get('eca.eca.separate')->get('third_party_settings.modeler_api.data')
    );
  }

  /**
   * The Text to Image action loses its dead token input too.
   */
  public function testTextToImageTokenInputIsRemoved(): void {
    $this->createModel('text_to_image', [
      'Activity_image' => [
        'plugin' => 'ai_integration_eca_execute_text_to_image',
        'label' => 'Text to Image',
        'configuration' => [
          'model' => 'echoai__ai',
          'token_input' => 'input',
          'token_result' => 'image_output',
          'prompt' => 'A red balloon',
        ],
        'successors' => [],
      ],
    ]);

    $message = ai_integration_eca_post_update_remove_chat_token_input();

    $configuration = $this->actionConfiguration('text_to_image', 'Activity_image');
    $this->assertArrayNotHasKey('token_input', $configuration);
    $this->assertSame('image_output', $configuration['token_result']);
    $this->assertStringContainsString('eca.eca.text_to_image / Activity_image', $message);
  }

  /**
   * Only the Chat task loses its field in a diagram mixing both plugins.
   */
  public function testMixedDiagramOnlyRemovesChatField(): void {
    $this->requireModelerApiSettings();
    $this->createModel('mixed', [
      'Activity_chat' => [
        'plugin' => 'ai_integration_eca_execute_chat',
        'label' => 'Chat',
        'configuration' => [
          'model' => 'echoai__ai',
          'token_input' => 'input',
          'token_result' => 'chat_output',
          'prompt' => 'Describe [node:title]',
        ],
        'successors' => [],
      ],
      'Activity_moderation' => [
        'plugin' => 'ai_integration_eca_execute_moderation',
        'label' => 'Moderation',
        'configuration' => [
          'model' => 'echoai__ai',
          'token_input' => 'input',
          'token_result' => 'mod_output',
        ],
        'successors' => [],
      ],
    ], [
      'modeler_id' => 'bpmn_io',
      'data' => $this->mixedDiagram(),
    ]);

    ai_integration_eca_post_update_remove_chat_token_input();

    $diagram = \Drupal::configFactory()->get('eca.eca.mixed')->get('third_party_settings.modeler_api.data');
    // Exactly one token input field is left: the one on the Moderation task.
    $this->assertSame(1, substr_count($diagram, 'name="token_input"'));
    // It is the Moderation task's field, which sits behind the Moderation
    // element, not the Chat one.
    $this->assertLessThan(strpos($diagram, 'name="token_input"'), strpos($diagram, 'Activity_moderation'));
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
   * Returns a BPMN diagram holding a Chat action with a token input field.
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
        <camunda:field name="token_input">
          <camunda:string>input</camunda:string>
        </camunda:field>
        <camunda:field name="token_result">
          <camunda:string>chat_output</camunda:string>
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

  /**
   * Returns a BPMN diagram holding a Chat and a Moderation action.
   *
   * Both actions carry a token input field.
   *
   * @return string
   *   The diagram.
   */
  protected function mixedDiagram(): string {
    return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<bpmn2:definitions xmlns:bpmn2="http://www.omg.org/spec/BPMN/20100524/MODEL" xmlns:camunda="http://camunda.org/schema/1.0/bpmn" id="sample-diagram" targetNamespace="http://bpmn.io/schema/bpmn">
  <bpmn2:process id="Process_test" name="Test" isExecutable="true">
    <bpmn2:task id="Activity_chat" name="Chat" camunda:modelerTemplate="org.drupal.action.ai_integration_eca_execute_chat">
      <bpmn2:extensionElements>
        <camunda:properties>
          <camunda:property name="pluginid" value="ai_integration_eca_execute_chat" />
        </camunda:properties>
        <camunda:field name="token_input">
          <camunda:string>input</camunda:string>
        </camunda:field>
        <camunda:field name="token_result">
          <camunda:string>chat_output</camunda:string>
        </camunda:field>
        <camunda:field name="prompt">
          <camunda:string>Describe [node:title]</camunda:string>
        </camunda:field>
      </bpmn2:extensionElements>
    </bpmn2:task>
    <bpmn2:task id="Activity_moderation" name="Moderation" camunda:modelerTemplate="org.drupal.action.ai_integration_eca_execute_moderation">
      <bpmn2:extensionElements>
        <camunda:properties>
          <camunda:property name="pluginid" value="ai_integration_eca_execute_moderation" />
        </camunda:properties>
        <camunda:field name="token_input">
          <camunda:string>input</camunda:string>
        </camunda:field>
        <camunda:field name="token_result">
          <camunda:string>mod_output</camunda:string>
        </camunda:field>
      </bpmn2:extensionElements>
    </bpmn2:task>
  </bpmn2:process>
</bpmn2:definitions>
XML;
  }

}
