<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Kernel\PluginManager;

use Drupal\KernelTests\KernelTestBase;
use Drupal\ai\Enum\AiModelCapability as Capability;
use Drupal\ai\OperationType\Decision\Value\DecisionCapabilities;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the provider manager's model capability checks.
 *
 * @group ai
 */
#[RunTestsInSeparateProcesses]
#[Group('ai')]
class AiProviderPluginManagerCapabilitiesTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'file', 'key', 'ai', 'ai_test', 'ai_decision_test'];

  /**
   * The provider manager.
   *
   * @var \Drupal\ai\AiProviderPluginManager
   */
  protected $manager;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['ai']);
    $this->manager = $this->container->get('ai.provider');
    // Echo lists its own models for every capability; manual models only
    // declare what their stored settings enable.
    $this->config('ai.settings')->set('models', [
      'echoai' => [
        'chat' => [
          'vision-manual' => ['label' => 'Vision manual', 'chat_with_image_vision' => TRUE],
          'plain-manual' => ['label' => 'Plain manual'],
          'gpt-test' => ['label' => 'Relabelled'],
        ],
      ],
    ])->save();
  }

  /**
   * Manual models must declare required capabilities; labels are kept.
   */
  public function testModelsWithCapabilities(): void {
    $vision = [Capability::ChatWithImageVision];
    // The proxy adds every manual model, whatever is required.
    $proxied = $this->manager->createInstance('echoai')->getConfiguredModels('chat', $vision);
    $this->assertArrayHasKey('plain-manual', $proxied);

    $models = $this->manager->getModelsWithCapabilities('echoai', 'chat', $vision);
    $this->assertSame(['gpt-test', 'gpt-awesome', 'vision-manual'], array_keys($models));
    $this->assertSame('Relabelled', $models['gpt-test']);
    $this->assertSame($models, $this->manager->getModelsWithCapabilities('echoai', 'chat', ['chat_with_image_vision']));
    $this->assertSame($proxied, $this->manager->getModelsWithCapabilities('echoai', 'chat'));

    $options = $this->manager->getSimpleProviderModelOptions('chat', FALSE, TRUE, $vision, TRUE);
    $this->assertArrayHasKey('echoai__vision-manual', $options);
    $this->assertArrayNotHasKey('echoai__plain-manual', $options);
    // Without strict mode the options keep today's behavior.
    $this->assertArrayHasKey('echoai__plain-manual', $this->manager->getSimpleProviderModelOptions('chat', FALSE, TRUE, $vision));
  }

  /**
   * The grouped options forward strict mode to the flat options.
   */
  public function testGroupedOptionsForwardStrictCapabilities(): void {
    $vision = [Capability::ChatWithImageVision];
    $strict = $this->manager->getGroupedProviderModelOptions('chat', FALSE, TRUE, $vision, TRUE);
    $this->assertArrayHasKey('echoai__vision-manual', $strict);
    $this->assertArrayNotHasKey('echoai__plain-manual', $strict);
    $this->assertArrayHasKey('echoai__plain-manual', $this->manager->getGroupedProviderModelOptions('chat', FALSE, TRUE, $vision));
  }

  /**
   * Missing and declared capabilities follow provider lists and stored flags.
   */
  public function testMissingAndDeclaredCapabilities(): void {
    $vision = [Capability::ChatWithImageVision];
    $this->assertSame([], $this->manager->getMissingModelCapabilities('echoai', 'chat', 'vision-manual', $vision));
    $this->assertSame(['chat_with_image_vision' => Capability::ChatWithImageVision], $this->manager->getMissingModelCapabilities('echoai', 'chat', 'plain-manual', $vision));
    // A capability of another operation type is always missing.
    $this->assertSame(['decision_noul' => Capability::DecisionNoul], $this->manager->getMissingModelCapabilities('echoai', 'chat', 'gpt-test', [Capability::DecisionNoul]));

    $declared = $this->manager->getModelCapabilities('echoai', 'chat', 'plain-manual');
    $this->assertSame([], $declared);
    $declared = $this->manager->getModelCapabilities('echoai', 'chat', 'gpt-test');
    $this->assertArrayHasKey('chat_with_image_vision', $declared);
    foreach ($declared as $capability) {
      $this->assertSame('chat', $capability->getBaseOperationType());
    }

    $this->container->get('state')->set('ai_decision_test.models', ['basic' => 'Basic', 'criteria' => 'Criteria']);
    $this->container->get('state')->set('ai_decision_test.capabilities', [
      'basic' => new DecisionCapabilities([Capability::DecisionNoul]),
      'criteria' => new DecisionCapabilities([Capability::DecisionNoul, Capability::DecisionNoulCriteria]),
    ]);
    $required = [Capability::DecisionNoul, Capability::DecisionNoulCriteria];
    $this->assertSame(['decision_noul_criteria' => Capability::DecisionNoulCriteria], $this->manager->getMissingModelCapabilities('decision_test', 'decision', 'basic', $required));
    $this->assertSame(['decision_noul', 'decision_noul_criteria'], array_keys($this->manager->getModelCapabilities('decision_test', 'decision', 'criteria')));
    $this->assertSame(['decision_test__criteria'], array_keys($this->manager->getSimpleProviderModelOptions('decision', FALSE, TRUE, $required, TRUE)));
  }

  /**
   * Availability covers unknown providers and models, and manual models.
   */
  public function testModelAvailability(): void {
    $this->assertTrue($this->manager->isModelAvailable('echoai', 'chat', 'gpt-test'));
    $this->assertTrue($this->manager->isModelAvailable('echoai', 'chat', 'plain-manual'));
    $this->assertFalse($this->manager->isModelAvailable('echoai', 'chat', 'missing'));
    $this->assertFalse($this->manager->isModelAvailable('no_such_provider', 'chat', 'gpt-test'));
    $this->assertTrue($this->manager->isModelAvailable($this->manager->createInstance('echoai'), 'chat', 'gpt-awesome'));
  }

  /**
   * Unknown capability values are rejected.
   */
  public function testUnknownCapabilityValue(): void {
    $this->expectException(\ValueError::class);
    $this->manager->getModelsWithCapabilities('echoai', 'chat', ['not_a_capability']);
  }

}
