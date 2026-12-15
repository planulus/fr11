<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ai_provider\Unit\Controller\Api;

use Drupal\ai\Entity\AiPromptInterface;
use Drupal\ai\Entity\AiPromptTypeInterface;
use Drupal\ai\Service\AiPromptManager;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Url;
use Drupal\flowdrop_ai_provider\Controller\Api\AiPromptApiController;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the AiPromptApiController.
 *
 * @coversDefaultClass \Drupal\flowdrop_ai_provider\Controller\Api\AiPromptApiController
 * @group flowdrop_ai_provider
 */
class AiPromptApiControllerTest extends TestCase {

  /**
   * The controller under test.
   */
  protected AiPromptApiController $controller;

  /**
   * Mock AI prompt manager.
   *
   * @var \Drupal\ai\Service\AiPromptManager|\PHPUnit\Framework\MockObject\MockObject
   */
  protected AiPromptManager|MockObject $aiPromptManager;

  /**
   * Mock logger channel.
   *
   * @var \Drupal\Core\Logger\LoggerChannelInterface|\PHPUnit\Framework\MockObject\MockObject
   */
  protected LoggerChannelInterface|MockObject $logger;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->aiPromptManager = $this->createMock(AiPromptManager::class);
    $this->logger = $this->createMock(LoggerChannelInterface::class);

    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggerFactory->method('get')
      ->willReturn($this->logger);

    $this->controller = new AiPromptApiController($this->aiPromptManager);
    $this->controller->setLoggerFactory($loggerFactory);
  }

  /**
   * Tests listPrompts() returns prompts filtered by type.
   *
   * @covers ::listPrompts
   */
  public function testListPromptsReturnsFilteredByType(): void {
    $prompt1 = $this->createPromptMock('flowdrop__prompt_1', 'Prompt One', 'flowdrop', 'You are an assistant.');
    $prompt2 = $this->createPromptMock('flowdrop__prompt_2', 'Prompt Two', 'flowdrop', 'You are a coder.');

    $this->aiPromptManager->expects($this->once())
      ->method('getPromptsByTypes')
      ->with(['flowdrop'])
      ->willReturn([
        'flowdrop__prompt_1' => $prompt1,
        'flowdrop__prompt_2' => $prompt2,
      ]);

    $request = new Request(['type' => 'flowdrop']);
    $response = $this->controller->listPrompts($request);
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertTrue($data['success']);
    $this->assertCount(2, $data['data']);
    $this->assertSame('flowdrop__prompt_1', $data['data'][0]['id']);
    $this->assertSame('Prompt One', $data['data'][0]['label']);
    $this->assertSame('flowdrop', $data['data'][0]['type']);
    $this->assertSame('You are an assistant.', $data['data'][0]['prompt']);
    $this->assertArrayHasKey('edit_url', $data['data'][0]);
    $this->assertStringContainsString('flowdrop__prompt_1', $data['data'][0]['edit_url']);
  }

  /**
   * Tests listPrompts() returns all prompts when no type filter is given.
   *
   * @covers ::listPrompts
   */
  public function testListPromptsAllWithoutTypeFilter(): void {
    $typeEntity = $this->createMock(AiPromptTypeInterface::class);

    $this->aiPromptManager->expects($this->once())
      ->method('getTypes')
      ->willReturn(['flowdrop' => $typeEntity]);

    $prompt = $this->createPromptMock('flowdrop__prompt_1', 'Prompt One', 'flowdrop', 'Hello.');

    $this->aiPromptManager->expects($this->once())
      ->method('getPromptsByTypes')
      ->with(['flowdrop'])
      ->willReturn(['flowdrop__prompt_1' => $prompt]);

    $request = new Request();
    $response = $this->controller->listPrompts($request);
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertTrue($data['success']);
    $this->assertCount(1, $data['data']);
  }

  /**
   * Tests listPrompts() supports comma-separated types.
   *
   * @covers ::listPrompts
   */
  public function testListPromptsMultipleTypes(): void {
    $this->aiPromptManager->expects($this->once())
      ->method('getPromptsByTypes')
      ->with(['flowdrop', 'custom'])
      ->willReturn([]);

    $request = new Request(['type' => 'flowdrop,custom']);
    $response = $this->controller->listPrompts($request);
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertTrue($data['success']);
    $this->assertSame([], $data['data']);
  }

  /**
   * Tests listPrompts() handles exceptions gracefully.
   *
   * @covers ::listPrompts
   */
  public function testListPromptsHandlesException(): void {
    $this->aiPromptManager->method('getPromptsByTypes')
      ->willThrowException(new \Exception('Storage error'));

    $this->logger->expects($this->once())
      ->method('error');

    $request = new Request(['type' => 'flowdrop']);
    $response = $this->controller->listPrompts($request);
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(500, $response->getStatusCode());
    $this->assertFalse($data['success']);
    $this->assertSame('Failed to list AI prompts', $data['error']);
    $this->assertSame('INTERNAL_ERROR', $data['error_code']);
  }

  /**
   * Tests createPrompt() successfully creates a prompt.
   *
   * @covers ::createPrompt
   */
  public function testCreatePromptSuccess(): void {
    $typeEntity = $this->createMock(AiPromptTypeInterface::class);

    $this->aiPromptManager->method('getTypes')
      ->willReturn(['flowdrop' => $typeEntity]);

    $savedEntity = $this->createPromptMock('flowdrop__my_new_prompt', 'My New Prompt', 'flowdrop', 'You are a helpful assistant.');

    $this->aiPromptManager->expects($this->once())
      ->method('upsertPrompt')
      ->with([
        'id' => 'my_new_prompt',
        'label' => 'My New Prompt',
        'type' => 'flowdrop',
        'prompt' => 'You are a helpful assistant.',
      ])
      ->willReturn($savedEntity);

    $request = new Request(
      [],
      [],
      [],
      [],
      [],
      ['CONTENT_TYPE' => 'application/json'],
      json_encode([
        'label' => 'My New Prompt',
        'prompt' => 'You are a helpful assistant.',
        'id' => 'my_new_prompt',
      ]),
    );

    $response = $this->controller->createPrompt($request);
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(201, $response->getStatusCode());
    $this->assertTrue($data['success']);
    $this->assertSame('flowdrop__my_new_prompt', $data['data']['id']);
    $this->assertSame('My New Prompt', $data['data']['label']);
    $this->assertSame('flowdrop', $data['data']['type']);
    $this->assertSame(
      'You are a helpful assistant.',
      $data['data']['prompt'],
    );
    $this->assertArrayHasKey('edit_url', $data['data']);
    $this->assertStringContainsString('flowdrop__my_new_prompt', $data['data']['edit_url']);
  }

  /**
   * Tests createPrompt() returns error when label is missing.
   *
   * @covers ::createPrompt
   */
  public function testCreatePromptMissingLabel(): void {
    $request = new Request(
      [],
      [],
      [],
      [],
      [],
      ['CONTENT_TYPE' => 'application/json'],
      json_encode([
        'prompt' => 'Some prompt text.',
      ]),
    );

    $response = $this->controller->createPrompt($request);
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(400, $response->getStatusCode());
    $this->assertFalse($data['success']);
    $this->assertSame('Prompt label is required', $data['error']);
    $this->assertSame('INVALID_REQUEST_BODY', $data['error_code']);
  }

  /**
   * Tests createPrompt() returns error when prompt text is missing.
   *
   * @covers ::createPrompt
   */
  public function testCreatePromptMissingPromptText(): void {
    $request = new Request(
      [],
      [],
      [],
      [],
      [],
      ['CONTENT_TYPE' => 'application/json'],
      json_encode([
        'label' => 'My Prompt',
      ]),
    );

    $response = $this->controller->createPrompt($request);
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(400, $response->getStatusCode());
    $this->assertFalse($data['success']);
    $this->assertSame('Prompt text is required', $data['error']);
    $this->assertSame('INVALID_REQUEST_BODY', $data['error_code']);
  }

  /**
   * Tests createPrompt() returns error for invalid prompt type.
   *
   * @covers ::createPrompt
   */
  public function testCreatePromptInvalidType(): void {
    $this->aiPromptManager->method('getTypes')
      ->willReturn([]);

    $request = new Request(
      [],
      [],
      [],
      [],
      [],
      ['CONTENT_TYPE' => 'application/json'],
      json_encode([
        'label' => 'My Prompt',
        'prompt' => 'Prompt text.',
        'type' => 'invalid_type',
      ]),
    );

    $response = $this->controller->createPrompt($request);
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(400, $response->getStatusCode());
    $this->assertFalse($data['success']);
    $this->assertSame(
      "Prompt type 'invalid_type' does not exist",
      $data['error'],
    );
    $this->assertSame('INVALID_REQUEST_BODY', $data['error_code']);
  }

  /**
   * Tests createPrompt() defaults to 'flowdrop' type.
   *
   * @covers ::createPrompt
   */
  public function testCreatePromptDefaultsToFlowdropType(): void {
    $typeEntity = $this->createMock(AiPromptTypeInterface::class);

    $this->aiPromptManager->method('getTypes')
      ->willReturn(['flowdrop' => $typeEntity]);

    $savedEntity = $this->createPromptMock('flowdrop__test_prompt', 'Test Prompt', 'flowdrop', 'Some text.');

    $this->aiPromptManager->expects($this->once())
      ->method('upsertPrompt')
      ->with($this->callback(function (array $settings): bool {
        return $settings['type'] === 'flowdrop';
      }))
      ->willReturn($savedEntity);

    $request = new Request(
      [],
      [],
      [],
      [],
      [],
      ['CONTENT_TYPE' => 'application/json'],
      json_encode([
        'label' => 'Test Prompt',
        'prompt' => 'Some text.',
      ]),
    );

    $response = $this->controller->createPrompt($request);
    $this->assertSame(201, $response->getStatusCode());
  }

  /**
   * Tests createPrompt() handles upsert exceptions.
   *
   * @covers ::createPrompt
   */
  public function testCreatePromptHandlesUpsertException(): void {
    $typeEntity = $this->createMock(AiPromptTypeInterface::class);

    $this->aiPromptManager->method('getTypes')
      ->willReturn(['flowdrop' => $typeEntity]);

    $this->aiPromptManager->method('upsertPrompt')
      ->willThrowException(new \Exception('Save failed'));

    $this->logger->expects($this->once())
      ->method('error');

    $request = new Request(
      [],
      [],
      [],
      [],
      [],
      ['CONTENT_TYPE' => 'application/json'],
      json_encode([
        'label' => 'My Prompt',
        'prompt' => 'Prompt text.',
      ]),
    );

    $response = $this->controller->createPrompt($request);
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(500, $response->getStatusCode());
    $this->assertFalse($data['success']);
    $this->assertSame('Failed to create AI prompt', $data['error']);
    $this->assertSame('INTERNAL_ERROR', $data['error_code']);
  }

  /**
   * Tests listPromptTypes() returns all types.
   *
   * @covers ::listPromptTypes
   */
  public function testListPromptTypesReturnsAll(): void {
    $type1 = $this->createMock(AiPromptTypeInterface::class);
    $type1->method('id')->willReturn('flowdrop');
    $type1->method('label')->willReturn('FlowDrop');
    $type1->method('getVariables')->willReturn([
      [
        'name' => 'message',
        'help_text' => 'The user message',
        'required' => TRUE,
      ],
    ]);

    $type2 = $this->createMock(AiPromptTypeInterface::class);
    $type2->method('id')->willReturn('custom');
    $type2->method('label')->willReturn('Custom');
    $type2->method('getVariables')->willReturn([]);

    $this->aiPromptManager->expects($this->once())
      ->method('getTypes')
      ->willReturn(['flowdrop' => $type1, 'custom' => $type2]);

    $response = $this->controller->listPromptTypes();
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertTrue($data['success']);
    $this->assertCount(2, $data['data']);
    $this->assertSame('flowdrop', $data['data'][0]['id']);
    $this->assertSame('FlowDrop', $data['data'][0]['label']);
    $this->assertCount(1, $data['data'][0]['variables']);
    $this->assertSame(
      'message',
      $data['data'][0]['variables'][0]['name'],
    );
  }

  /**
   * Tests listPromptTypes() with empty result.
   *
   * @covers ::listPromptTypes
   */
  public function testListPromptTypesEmpty(): void {
    $this->aiPromptManager->method('getTypes')
      ->willReturn([]);

    $response = $this->controller->listPromptTypes();
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertTrue($data['success']);
    $this->assertSame([], $data['data']);
  }

  /**
   * Tests listPromptTypes() handles exceptions.
   *
   * @covers ::listPromptTypes
   */
  public function testListPromptTypesHandlesException(): void {
    $this->aiPromptManager->method('getTypes')
      ->willThrowException(new \Exception('Database error'));

    $this->logger->expects($this->once())
      ->method('error');

    $response = $this->controller->listPromptTypes();
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(500, $response->getStatusCode());
    $this->assertFalse($data['success']);
    $this->assertSame('Failed to list AI prompt types', $data['error']);
  }

  /**
   * Tests autocompletePrompts() returns all prompts without query.
   *
   * @covers ::autocompletePrompts
   */
  public function testAutocompletePromptsReturnsAll(): void {
    $typeEntity = $this->createMock(AiPromptTypeInterface::class);

    $this->aiPromptManager->method('getTypes')
      ->willReturn(['flowdrop' => $typeEntity]);

    $prompt1 = $this->createPromptMock('flowdrop__prompt_1', 'Prompt One', 'flowdrop');
    $prompt2 = $this->createPromptMock('flowdrop__prompt_2', 'Prompt Two', 'flowdrop');

    $this->aiPromptManager->method('getPromptsByTypes')
      ->willReturn([
        'flowdrop__prompt_1' => $prompt1,
        'flowdrop__prompt_2' => $prompt2,
      ]);

    $request = new Request();
    $response = $this->controller->autocompletePrompts($request);
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertArrayHasKey('results', $data);
    $this->assertArrayHasKey('add_url', $data);
    $this->assertCount(2, $data['results']);
    $this->assertSame('flowdrop__prompt_1', $data['results'][0]['value']);
    $this->assertSame('Prompt One', $data['results'][0]['label']);
    $this->assertSame('flowdrop', $data['results'][0]['type']);
  }

  /**
   * Tests autocompletePrompts() filters by query string.
   *
   * @covers ::autocompletePrompts
   */
  public function testAutocompletePromptsFiltersByQuery(): void {
    $typeEntity = $this->createMock(AiPromptTypeInterface::class);

    $this->aiPromptManager->method('getTypes')
      ->willReturn(['flowdrop' => $typeEntity]);

    $prompt1 = $this->createPromptMock('flowdrop__prompt_1', 'Helpful Assistant', 'flowdrop');
    $prompt2 = $this->createPromptMock('flowdrop__prompt_2', 'Code Reviewer', 'flowdrop');

    $this->aiPromptManager->method('getPromptsByTypes')
      ->willReturn([
        'flowdrop__prompt_1' => $prompt1,
        'flowdrop__prompt_2' => $prompt2,
      ]);

    $request = new Request(['q' => 'helpful']);
    $response = $this->controller->autocompletePrompts($request);
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertCount(1, $data['results']);
    $this->assertSame('flowdrop__prompt_1', $data['results'][0]['value']);
  }

  /**
   * Tests autocompletePrompts() filters by type parameter.
   *
   * @covers ::autocompletePrompts
   */
  public function testAutocompletePromptsFiltersByType(): void {
    $prompt = $this->createPromptMock('custom__prompt', 'Custom Prompt', 'custom');

    $this->aiPromptManager->expects($this->once())
      ->method('getPromptsByTypes')
      ->with(['custom'])
      ->willReturn(['custom__prompt' => $prompt]);

    $request = new Request(['type' => 'custom']);
    $response = $this->controller->autocompletePrompts($request);
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertCount(1, $data['results']);
    $this->assertSame('custom__prompt', $data['results'][0]['value']);
  }

  /**
   * Tests autocompletePrompts() handles exceptions gracefully.
   *
   * @covers ::autocompletePrompts
   */
  public function testAutocompletePromptsHandlesException(): void {
    $this->aiPromptManager->method('getTypes')
      ->willThrowException(new \Exception('Database error'));

    $this->logger->expects($this->once())
      ->method('error');

    $request = new Request();
    $response = $this->controller->autocompletePrompts($request);
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(500, $response->getStatusCode());
    $this->assertSame([], $data['results']);
    $this->assertSame('', $data['add_url']);
  }

  /**
   * Tests generateMachineName() with simple label.
   *
   * @covers ::generateMachineName
   */
  public function testGenerateMachineNameSimple(): void {
    $reflection = new \ReflectionClass($this->controller);
    $method = $reflection->getMethod('generateMachineName');

    $result = $method->invoke($this->controller, 'My Prompt');
    $this->assertSame('my_prompt', $result);
  }

  /**
   * Tests generateMachineName() with special characters.
   *
   * @covers ::generateMachineName
   */
  public function testGenerateMachineNameWithSpecialChars(): void {
    $reflection = new \ReflectionClass($this->controller);
    $method = $reflection->getMethod('generateMachineName');

    $result = $method->invoke(
      $this->controller,
      'My Prompt!!! @#$% (v2)',
    );
    $this->assertSame('my_prompt_v2', $result);
  }

  /**
   * Tests generateMachineName() truncates to 128 characters.
   *
   * @covers ::generateMachineName
   */
  public function testGenerateMachineNameTruncation(): void {
    $reflection = new \ReflectionClass($this->controller);
    $method = $reflection->getMethod('generateMachineName');

    $longLabel = str_repeat('a', 200);
    $result = $method->invoke($this->controller, $longLabel);

    $this->assertSame(128, strlen($result));
  }

  /**
   * Tests generateMachineName() trims underscores.
   *
   * @covers ::generateMachineName
   */
  public function testGenerateMachineNameTrimsUnderscores(): void {
    $reflection = new \ReflectionClass($this->controller);
    $method = $reflection->getMethod('generateMachineName');

    $result = $method->invoke(
      $this->controller,
      '---Hello World---',
    );
    $this->assertSame('hello_world', $result);
  }

  /**
   * Tests generateMachineName() preserves existing underscores.
   *
   * @covers ::generateMachineName
   */
  public function testGenerateMachineNamePreservesUnderscores(): void {
    $reflection = new \ReflectionClass($this->controller);
    $method = $reflection->getMethod('generateMachineName');

    $result = $method->invoke(
      $this->controller,
      'my_prompt_name',
    );
    $this->assertSame('my_prompt_name', $result);
  }

  /**
   * Tests generateMachineName() with numbers.
   *
   * @covers ::generateMachineName
   */
  public function testGenerateMachineNameWithNumbers(): void {
    $reflection = new \ReflectionClass($this->controller);
    $method = $reflection->getMethod('generateMachineName');

    $result = $method->invoke(
      $this->controller,
      'Prompt Version 3',
    );
    $this->assertSame('prompt_version_3', $result);
  }

  /**
   * Tests generateMachineName() with workflow ID prefix.
   *
   * @covers ::generateMachineName
   */
  public function testGenerateMachineNameWithWorkflowId(): void {
    $reflection = new \ReflectionClass($this->controller);
    $method = $reflection->getMethod('generateMachineName');

    $result = $method->invoke(
      $this->controller,
      'Customer Greeting',
      'my_workflow',
    );
    $this->assertSame('my_workflow__customer_greeting', $result);
  }

  /**
   * Tests generateMachineName() with workflow ID containing special chars.
   *
   * @covers ::generateMachineName
   */
  public function testGenerateMachineNameWithWorkflowIdSpecialChars(): void {
    $reflection = new \ReflectionClass($this->controller);
    $method = $reflection->getMethod('generateMachineName');

    $result = $method->invoke(
      $this->controller,
      'System Prompt',
      'my-workflow-v2',
    );
    $this->assertSame('my_workflow_v2__system_prompt', $result);
  }

  /**
   * Creates a mock AiPromptInterface with toUrl() support.
   *
   * @param string $id
   *   The entity ID.
   * @param string $label
   *   The entity label.
   * @param string $bundle
   *   The entity bundle.
   * @param string $prompt
   *   The prompt text.
   * @param string $edit_url
   *   The expected edit URL path.
   *
   * @return \Drupal\ai\Entity\AiPromptInterface|\PHPUnit\Framework\MockObject\MockObject
   *   The mocked AiPromptInterface entity.
   */
  protected function createPromptMock(string $id, string $label, string $bundle, string $prompt = '', string $edit_url = ''): AiPromptInterface|MockObject {
    $entity = $this->createMock(AiPromptInterface::class);
    $entity->method('id')->willReturn($id);
    $entity->method('label')->willReturn($label);
    $entity->method('bundle')->willReturn($bundle);
    if ($prompt !== '') {
      $entity->method('getPrompt')->willReturn($prompt);
    }

    $url = $this->createMock(Url::class);
    $url->method('toString')->willReturn($edit_url ?: "/admin/config/ai/prompts/{$id}");
    $entity->method('toUrl')->with('edit-form')->willReturn($url);

    return $entity;
  }

  /**
   * Tests generateMachineName() with empty workflow ID is ignored.
   *
   * @covers ::generateMachineName
   */
  public function testGenerateMachineNameEmptyWorkflowId(): void {
    $reflection = new \ReflectionClass($this->controller);
    $method = $reflection->getMethod('generateMachineName');

    $result = $method->invoke(
      $this->controller,
      'My Prompt',
      '',
    );
    $this->assertSame('my_prompt', $result);
  }

  /**
   * Tests createPrompt() includes workflow ID in generated machine name.
   *
   * @covers ::createPrompt
   */
  public function testCreatePromptWithWorkflowId(): void {
    $typeEntity = $this->createMock(AiPromptTypeInterface::class);

    $this->aiPromptManager->method('getTypes')
      ->willReturn(['flowdrop' => $typeEntity]);

    $savedEntity = $this->createPromptMock('chat_bot__greeting_prompt', 'Greeting Prompt', 'flowdrop', 'You are a friendly assistant.');

    $this->aiPromptManager->expects($this->once())
      ->method('upsertPrompt')
      ->with([
        'id' => 'chat_bot__greeting_prompt',
        'label' => 'Greeting Prompt',
        'type' => 'flowdrop',
        'prompt' => 'You are a friendly assistant.',
      ])
      ->willReturn($savedEntity);

    $request = new Request(
      [],
      [],
      [],
      [],
      [],
      ['CONTENT_TYPE' => 'application/json'],
      json_encode([
        'label' => 'Greeting Prompt',
        'prompt' => 'You are a friendly assistant.',
        'workflowId' => 'chat-bot',
      ]),
    );

    $response = $this->controller->createPrompt($request);
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(201, $response->getStatusCode());
    $this->assertTrue($data['success']);
    $this->assertSame(
      'chat_bot__greeting_prompt',
      $data['data']['id'],
    );
  }

}
