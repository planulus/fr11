<?php

namespace Drupal\Tests\ai\Unit\Base;

use Drupal\Tests\UnitTestCase;
use Drupal\ai\Base\AiProviderClientBase;
use Drupal\ai\Enum\AiModelCapability;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * Tests model configuration defaults on the provider base class.
 *
 * @coversDefaultClass \Drupal\ai\Base\AiProviderClientBase
 * @group ai
 */
#[Group('ai')]
#[CoversMethod(\Drupal\ai\Base\AiProviderClientBase::class, 'loadModelConfig')]
#[AllowMockObjectsWithoutExpectations]
class AiProviderClientBaseTest extends UnitTestCase {

  /**
   * Unconfigured models only evaluate their own operation's capabilities.
   *
   * @covers ::loadModelConfig
   */
  #[Test]
  public function testLoadModelConfigScopesCapabilities(): void {
    $provider = $this->getMockBuilder(AiProviderClientBase::class)
      ->disableOriginalConstructor()
      ->onlyMethods([
        'getModelsConfig',
        'getPluginId',
        'getConfiguredModels',
        'modelSupportsCapabilities',
        'getMaxInputTokens',
        'getMaxOutputTokens',
        'getModelSettings',
        'isUsable',
        'getSupportedOperationTypes',
        'setAuthentication',
      ])
      ->getMock();
    $provider->method('getModelsConfig')->willReturn([]);
    $provider->method('getPluginId')->willReturn('test');
    $provider->method('getConfiguredModels')->willReturn(['model' => 'Model']);
    $provider->method('modelSupportsCapabilities')->willReturnCallback(function (string $operation_type, string $model_id, array $capabilities): bool {
      $this->assertSame('chat', $capabilities[0]->getBaseOperationType());
      return FALSE;
    });

    $config = $provider->loadModelConfig('chat', 'model');

    foreach (AiModelCapability::cases() as $capability) {
      if ($capability->getBaseOperationType() === 'chat') {
        $this->assertArrayHasKey($capability->value, $config);
      }
      else {
        $this->assertArrayNotHasKey($capability->value, $config);
      }
    }
  }

}
