<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests provider/model option list generation.
 *
 * @group ai
 * @group 3586725
 */
#[RunTestsInSeparateProcesses]
#[Group('ai')]
#[Group('3586725')]
class AiProviderPluginManagerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ai',
    'ai_test',
    'not_setup_provider',
    'key',
    'file',
    'user',
    'field',
    'system',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['ai', 'ai_test']);
  }

  /**
   * Tests that multiple providers become optgroups.
   */
  public function testGroupedProviderModelOptions(): void {
    /** @var \Drupal\ai\AiProviderPluginManager $manager */
    $manager = $this->container->get('ai.provider');
    $options = $manager->getGroupedProviderModelOptions('chat', TRUE, FALSE);

    $this->assertArrayHasKey('', $options);
    $this->assertArrayHasKey('EchoAI', $options);
    $this->assertArrayHasKey('Not Setup Provider', $options);
    $this->assertArrayHasKey('echoai__gpt-test', $options['EchoAI']);
    $this->assertSame('GPT Test', (string) $options['EchoAI']['echoai__gpt-test']);
    $this->assertArrayHasKey('not_setup_provider__gpt-test', $options['Not Setup Provider']);
    $this->assertSame('GPT Test', (string) $options['Not Setup Provider']['not_setup_provider__gpt-test']);
  }

  /**
   * Tests grouping a prepared flat list containing special options.
   */
  public function testGroupPreparedProviderModelOptions(): void {
    /** @var \Drupal\ai\AiProviderPluginManager $manager */
    $manager = $this->container->get('ai.provider');
    $options = [
      '__default__' => 'Default',
      'echoai__gpt-test' => 'EchoAI - GPT Test',
      'echoai____custom__' => '-- Enter custom model ID --',
      'not_setup_provider__gpt-awesome' => 'Not Setup Provider - GPT Awesome',
      'not_setup_provider____custom__' => '-- Enter custom model ID --',
    ];

    $grouped = $manager->groupProviderModelOptions($options);

    $this->assertSame('Default', $grouped['__default__']);
    $this->assertSame('GPT Test', $grouped['EchoAI']['echoai__gpt-test']);
    $this->assertSame('-- Enter custom model ID --', $grouped['EchoAI']['echoai____custom__']);
    $this->assertSame('GPT Awesome', $grouped['Not Setup Provider']['not_setup_provider__gpt-awesome']);
    $this->assertSame('-- Enter custom model ID --', $grouped['Not Setup Provider']['not_setup_provider____custom__']);
  }

  /**
   * Tests that one provider remains a flat list.
   */
  public function testSingleProviderOptionsRemainFlat(): void {
    /** @var \Drupal\ai\AiProviderPluginManager $manager */
    $manager = $this->container->get('ai.provider');
    $options = [
      '' => '- None -',
      'echoai__gpt-test' => 'EchoAI - GPT Test',
    ];

    $this->assertSame($options, $manager->groupProviderModelOptions($options));
  }

}
