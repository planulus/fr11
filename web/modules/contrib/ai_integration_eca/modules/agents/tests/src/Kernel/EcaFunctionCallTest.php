<?php

namespace Drupal\Tests\ai_integration_eca_agents\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Component\Serialization\Json;
use Drupal\ai\Exception\AiFunctionCallingExecutionError;
use Drupal\ai\Service\FunctionCalling\ExecutableFunctionCallInterface;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;

/**
 * Tests the function call plugins that expose ECA to an agent.
 *
 * @group ai_integration_eca_agents
 */
#[Group('ai_integration_eca_agents')]
#[RunTestsInSeparateProcesses]
class EcaFunctionCallTest extends AiEcaAgentsKernelTestBase {

  /**
   * The function call plugin manager.
   *
   * @var \Drupal\ai\PluginManager\AiFunctionCallPluginManager
   */
  protected $functionCallManager;

  /**
   * {@inheritdoc}
   *
   * The same as the base class, but without the modules that ship an example
   * model, so that this test starts without any ECA model.
   */
  protected static $modules = [
    'ai',
    'ai_agents',
    'ai_integration_eca',
    'ai_integration_eca_agents',
    'eca',
    'eca_base',
    'eca_content',
    'eca_ui',
    'eca_user',
    'field',
    'filter',
    'modeler_api',
    'node',
    'text',
    'user',
    'serialization',
    'schemata',
    'schemata_json_schema',
    'system',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->functionCallManager = \Drupal::service('plugin.manager.ai.function_calls');

    // The tools require a user that is allowed to work with ECA.
    Role::create([
      'id' => 'eca_admin',
      'label' => 'ECA admin',
      'is_admin' => FALSE,
      'permissions' => ['administer eca'],
    ])->save();
    $user = User::create([
      'name' => 'eca_admin',
      'status' => 1,
      'roles' => ['eca_admin'],
    ]);
    $user->save();
    \Drupal::currentUser()->setAccount($user);
  }

  /**
   * The shipped agent keeps the id that the legacy agent plugin had.
   *
   * Contrib and site configuration may refer to the agent by id, for instance
   * through the "AI: Trigger Agent" action, so this may not be renamed.
   */
  public function testAgentId(): void {
    $values = $this->config('ai_agents.ai_agent.eca')->get();

    $this->assertSame('eca', $values['id']);
    $this->assertSame('ECA Agent', $values['label']);
    $this->assertSame([
      'ai_integration_eca:get_model_schema',
      'ai_integration_eca:list_models',
      'ai_integration_eca:list_components',
      'ai_integration_eca:get_component_details',
      'ai_integration_eca:create_model',
    ], array_keys($values['tools']));
  }

  /**
   * The schema tool returns the JSON Schema of a model.
   */
  public function testGetModelSchema(): void {
    $output = $this->runTool('ai_integration_eca:get_model_schema');
    $schema = Json::decode($this->extractJson($output));

    $this->assertSame('object', $schema['type']);
    $this->assertSame('ECA Model Schema', $schema['title']);
    $this->assertArrayHasKey('events', $schema['properties']);
    $this->assertArrayHasKey('actions', $schema['properties']);
    $this->assertContains('model_id', $schema['required']);
  }

  /**
   * The components tool lists every component and can filter them.
   */
  public function testListComponents(): void {
    $all = Json::decode($this->extractJson($this->runTool('ai_integration_eca:list_components')));

    $this->assertArrayHasKey('events', $all);
    $this->assertArrayHasKey('conditions', $all);
    $this->assertArrayHasKey('actions', $all);
    $this->assertNotEmpty($all['events']);

    // A teaser does not expose the configuration of a component.
    $this->assertArrayNotHasKey('configuration', reset($all['events']));

    // Filtering on a type only returns that type.
    $filtered = Json::decode($this->extractJson($this->runTool('ai_integration_eca:list_components', [
      'component_types' => ['events'],
    ])));
    $this->assertSame(['events'], array_keys($filtered));

    // Searching narrows the list down.
    $searched = Json::decode($this->extractJson($this->runTool('ai_integration_eca:list_components', [
      'component_types' => ['events'],
      'search' => 'content_entity:insert',
    ])));
    $this->assertCount(1, $searched['events']);
    $this->assertSame('content_entity:insert', $searched['events'][0]['plugin_id']);
  }

  /**
   * An unknown component type is reported back to the agent.
   */
  public function testListComponentsRejectsUnknownType(): void {
    $this->expectException(AiFunctionCallingExecutionError::class);
    $this->expectExceptionMessage('Unknown component types: sausages.');

    $this->runTool('ai_integration_eca:list_components', [
      'component_types' => ['sausages'],
    ]);
  }

  /**
   * The details tool returns configuration keys and reports unknown ids.
   */
  public function testGetComponentDetails(): void {
    $output = $this->runTool('ai_integration_eca:get_component_details', [
      'component_ids' => ['content_entity:insert', 'this_does_not_exist'],
    ]);

    $details = Json::decode($this->extractJson($output));
    $this->assertCount(1, $details['events']);
    $this->assertSame('content_entity:insert', $details['events'][0]['plugin_id']);
    $this->assertNotEmpty($details['events'][0]['configuration']);

    $this->assertStringContainsString('this_does_not_exist', $output);
  }

  /**
   * The models tool summarizes the models and details a single one.
   */
  public function testListModels(): void {
    $this->assertStringContainsString(
      'There are no ECA models on this website yet.',
      $this->runTool('ai_integration_eca:list_models')
    );

    $this->createModel('my_first_model');

    $summary = Json::decode($this->extractJson($this->runTool('ai_integration_eca:list_models')));
    $this->assertCount(1, $summary);
    $this->assertSame('my_first_model', $summary[0]['model_id']);
    // The summary is a teaser, so it holds no elements.
    $this->assertArrayNotHasKey('events', $summary[0]);

    $output = $this->runTool('ai_integration_eca:list_models', [
      'model_ids' => ['my_first_model', 'nope'],
    ]);
    $full = Json::decode($this->extractJson($output));
    $this->assertCount(1, $full[0]['events']);
    $this->assertSame('content_entity:insert', $full[0]['events'][0]['plugin_id']);
    $this->assertStringContainsString('nope', $output);
  }

  /**
   * A valid payload results in a new, disabled model.
   */
  public function testCreateModel(): void {
    $output = $this->runTool('ai_integration_eca:create_model', [
      'model' => Json::encode($this->modelPayload('a_created_model')),
    ]);

    $this->assertStringContainsString('was created', $output);
    $this->assertStringContainsString('disabled', $output);

    /** @var \Drupal\eca\Entity\Eca $eca */
    $eca = \Drupal::entityTypeManager()->getStorage('eca')->load('a_created_model');
    $this->assertNotNull($eca);
    $this->assertFalse($eca->status());
    $this->assertCount(1, $eca->getUsedEvents());
    $this->assertCount(1, $eca->getActions());
  }

  /**
   * The create tool refuses to touch a model that already exists.
   */
  public function testCreateModelIsCreateOnly(): void {
    $this->createModel('already_there');

    try {
      $this->runTool('ai_integration_eca:create_model', [
        'model' => Json::encode($this->modelPayload('already_there', 'A different label')),
      ]);
      $this->fail('The tool should refuse to overwrite an existing model.');
    }
    catch (AiFunctionCallingExecutionError $e) {
      $this->assertStringContainsString('already exists', $e->getMessage());
      $this->assertStringContainsString('can only create new models', $e->getMessage());
    }

    /** @var \Drupal\eca\Entity\Eca $eca */
    $eca = \Drupal::entityTypeManager()->getStorage('eca')->load('already_there');
    $this->assertNotSame('A different label', $this->getModelLabel($eca));
  }

  /**
   * A configuration that arrives as a JSON string is still understood.
   */
  public function testCreateModelAcceptsEncodedConfiguration(): void {
    $payload = $this->modelPayload('encoded_configuration');
    $payload['events'][0]['configuration'] = Json::encode($payload['events'][0]['configuration']);
    $payload['actions'][0]['configuration'] = Json::encode($payload['actions'][0]['configuration']);

    $this->runTool('ai_integration_eca:create_model', [
      'model' => Json::encode($payload),
    ]);

    /** @var \Drupal\eca\Entity\Eca $eca */
    $eca = \Drupal::entityTypeManager()->getStorage('eca')->load('encoded_configuration');
    $this->assertNotNull($eca);
    $actions = $eca->getActions();
    $this->assertSame('A node was created.', $actions['action_log']['configuration']['message']);
  }

  /**
   * A configuration that is not an object is reported back to the agent.
   */
  public function testCreateModelRejectsScalarConfiguration(): void {
    $payload = $this->modelPayload('scalar_configuration');
    $payload['actions'][0]['configuration'] = 42;

    try {
      $this->runTool('ai_integration_eca:create_model', [
        'model' => Json::encode($payload),
      ]);
      $this->fail('The tool should refuse a scalar configuration.');
    }
    catch (AiFunctionCallingExecutionError $e) {
      $this->assertStringContainsString('has to be an object', $e->getMessage());
      $this->assertStringContainsString('action_log', $e->getMessage());
    }

    $this->assertNull(\Drupal::entityTypeManager()->getStorage('eca')->load('scalar_configuration'));
  }

  /**
   * Broken JSON is reported back to the agent instead of blowing up.
   */
  public function testCreateModelRejectsInvalidJson(): void {
    $this->expectException(AiFunctionCallingExecutionError::class);
    $this->expectExceptionMessage('The model could not be parsed as JSON');

    $this->runTool('ai_integration_eca:create_model', [
      'model' => '{"model_id": "broken",',
    ]);
  }

  /**
   * A model that violates the schema is reported back with the violations.
   */
  public function testCreateModelReportsViolations(): void {
    $payload = $this->modelPayload('invalid_model');
    unset($payload['events']);

    try {
      $this->runTool('ai_integration_eca:create_model', [
        'model' => Json::encode($payload),
      ]);
      $this->fail('The tool should refuse a model without events.');
    }
    catch (AiFunctionCallingExecutionError $e) {
      $this->assertStringContainsString('not valid and was not created', $e->getMessage());
      $this->assertStringContainsString('events', $e->getMessage());
    }

    $this->assertNull(\Drupal::entityTypeManager()->getStorage('eca')->load('invalid_model'));
  }

  /**
   * A gateway with a broken successor is reported, not fatal.
   *
   * A gateway is identified by "gateway_id" and has no "element_id", so
   * building the violation message used to fail on a NULL, which killed the
   * whole agent run instead of giving it something to fix.
   */
  public function testCreateModelReportsBrokenGateway(): void {
    $payload = $this->modelPayload('broken_gateway');
    $payload['events'][0]['successors'] = [['element_id' => 'gateway_one']];
    $payload['gateways'] = [
      [
        'gateway_id' => 'gateway_one',
        'type' => 0,
        'successors' => [
          ['element_id' => 'action_that_does_not_exist'],
        ],
      ],
    ];

    try {
      $this->runTool('ai_integration_eca:create_model', [
        'model' => Json::encode($payload),
      ]);
      $this->fail('The tool should refuse a gateway that points nowhere.');
    }
    catch (AiFunctionCallingExecutionError $e) {
      $this->assertStringContainsString('action_that_does_not_exist', $e->getMessage());
      $this->assertStringContainsString('gateway_one', $e->getMessage());
    }

    $this->assertNull(\Drupal::entityTypeManager()->getStorage('eca')->load('broken_gateway'));
  }

  /**
   * A successor without an id is reported, not fatal.
   */
  public function testCreateModelReportsSuccessorWithoutId(): void {
    $payload = $this->modelPayload('successor_without_id');
    $payload['events'][0]['successors'] = [['condition' => 'nope']];

    try {
      $this->runTool('ai_integration_eca:create_model', [
        'model' => Json::encode($payload),
      ]);
      $this->fail('The tool should refuse a successor without an element id.');
    }
    catch (AiFunctionCallingExecutionError $e) {
      $this->assertStringContainsString('not valid and was not created', $e->getMessage());
    }

    $this->assertNull(\Drupal::entityTypeManager()->getStorage('eca')->load('successor_without_id'));
  }

  /**
   * Every tool refuses to run for a user without the ECA permissions.
   */
  public function testToolsRequirePermission(): void {
    $user = User::create(['name' => 'nobody', 'status' => 1]);
    $user->save();
    \Drupal::currentUser()->setAccount($user);

    foreach ([
      'ai_integration_eca:get_model_schema',
      'ai_integration_eca:list_models',
      'ai_integration_eca:list_components',
      'ai_integration_eca:get_component_details',
      'ai_integration_eca:create_model',
    ] as $plugin_id) {
      try {
        $this->runTool($plugin_id, [
          'component_ids' => ['content_entity:insert'],
          'model' => Json::encode($this->modelPayload('nope')),
        ]);
        $this->fail(sprintf('The tool %s should refuse to run.', $plugin_id));
      }
      catch (AiFunctionCallingExecutionError $e) {
        $this->assertStringContainsString('does not have permission', $e->getMessage());
      }
    }
  }

  /**
   * Run a tool and return its readable output.
   *
   * @param string $plugin_id
   *   The function call plugin id.
   * @param array $values
   *   The context values to set. Values for contexts that the plugin does not
   *   define are ignored.
   *
   * @return string
   *   Returns the readable output of the tool.
   */
  protected function runTool(string $plugin_id, array $values = []): string {
    /** @var \Drupal\ai\Service\FunctionCalling\ExecutableFunctionCallInterface $tool */
    $tool = $this->functionCallManager->createInstance($plugin_id);
    $this->assertInstanceOf(ExecutableFunctionCallInterface::class, $tool);

    $definitions = $tool->getContextDefinitions();
    foreach ($values as $name => $value) {
      if (isset($definitions[$name])) {
        $tool->setContextValue($name, $value);
      }
    }
    $tool->execute();

    return $tool->getReadableOutput();
  }

  /**
   * Extract the JSON block out of the readable output of a tool.
   *
   * @param string $output
   *   The readable output.
   *
   * @return string
   *   Returns the JSON that was found.
   */
  protected function extractJson(string $output): string {
    $this->assertMatchesRegularExpression('/```json\n(.*)\n```/s', $output);
    preg_match('/```json\n(.*)\n```/s', $output, $matches);

    return $matches[1];
  }

  /**
   * A minimal but valid model payload.
   *
   * @param string $id
   *   The model id.
   * @param string $label
   *   The model label.
   *
   * @return array
   *   Returns the payload.
   */
  protected function modelPayload(string $id, string $label = 'A test model'): array {
    return [
      'model_id' => $id,
      'label' => $label,
      'events' => [
        [
          'element_id' => 'event_insert',
          'plugin_id' => 'content_entity:insert',
          'label' => 'Insert content entity',
          'configuration' => ['type' => 'node article'],
          'successors' => [
            ['element_id' => 'action_log'],
          ],
        ],
      ],
      'actions' => [
        [
          'element_id' => 'action_log',
          'plugin_id' => 'action_message_action',
          'label' => 'Show a message',
          'configuration' => ['message' => 'A node was created.'],
          'successors' => [],
        ],
      ],
    ];
  }

  /**
   * Create a model through the repository.
   *
   * @param string $id
   *   The model id.
   */
  protected function createModel(string $id): void {
    \Drupal::service('ai_integration_eca_agents.services.eca_repository')
      ->build($this->modelPayload($id));
  }

  /**
   * Read the label of a model.
   *
   * @param \Drupal\eca\Entity\Eca $eca
   *   The model.
   *
   * @return string
   *   Returns the label.
   */
  protected function getModelLabel($eca): string {
    return (string) $eca->getThirdPartySetting('modeler_api', 'label');
  }

}
