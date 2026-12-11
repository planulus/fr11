<?php

namespace Drupal\Tests\ai_integration_eca\Kernel\Plugin\Action;

use Drupal\Core\Action\ActionManager;
use Drupal\KernelTests\KernelTestBase;
use Drupal\eca\Token\TokenInterface;

/**
 * Base class for AI Action tests.
 */
abstract class AiActionTestBase extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ai',
    'ai_integration_eca',
    'ai_test',
    'eca',
    'file',
    'key',
    // Required: the eca.processor service of the current eca version depends
    // on the modeler_api.template_token_resolver service, which only exists
    // when the modeler_api module is enabled.
    'modeler_api',
    'system',
    'user',
  ];

  /**
   * The action manager.
   *
   * @var \Drupal\Core\Action\ActionManager|null
   */
  protected ?ActionManager $actionManager;

  /**
   * The token service.
   *
   * @var \Drupal\eca\Token\TokenInterface|null
   */
  protected ?TokenInterface $tokenService;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installConfig(static::$modules);
    $this->installEntitySchema('ai_mock_provider_result');

    $this->actionManager = \Drupal::service('plugin.manager.action');
    $this->tokenService = \Drupal::service('eca.token_services');
  }

}
