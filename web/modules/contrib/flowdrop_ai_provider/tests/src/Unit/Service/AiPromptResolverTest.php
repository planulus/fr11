<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ai_provider\Unit\Service;

use Drupal\ai\Entity\AiPromptInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop_ai_provider\Service\AiPromptResolver;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Tests the AiPromptResolver service.
 *
 * @coversDefaultClass \Drupal\flowdrop_ai_provider\Service\AiPromptResolver
 * @group flowdrop_ai_provider
 */
class AiPromptResolverTest extends TestCase {

  /**
   * The service under test.
   */
  protected AiPromptResolver $resolver;

  /**
   * Mock entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface|\PHPUnit\Framework\MockObject\MockObject
   */
  protected EntityTypeManagerInterface|MockObject $entityTypeManager;

  /**
   * Mock entity storage.
   *
   * @var \Drupal\Core\Entity\EntityStorageInterface|\PHPUnit\Framework\MockObject\MockObject
   */
  protected EntityStorageInterface|MockObject $storage;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $this->storage = $this->createMock(EntityStorageInterface::class);

    $this->entityTypeManager->method('getStorage')
      ->with('ai_prompt')
      ->willReturn($this->storage);

    $this->resolver = new AiPromptResolver(
      $this->entityTypeManager,
    );
  }

  /**
   * Tests resolve() with plain text input.
   *
   * @covers ::resolve
   */
  public function testResolveWithPlainText(): void {
    $result = $this->resolver->resolve('You are a helpful assistant.');

    $this->assertSame('You are a helpful assistant.', $result);
  }

  /**
   * Tests resolve() with empty string.
   *
   * @covers ::resolve
   */
  public function testResolveWithEmptyString(): void {
    $result = $this->resolver->resolve('');

    $this->assertSame('', $result);
  }

  /**
   * Tests resolve() with an ai_prompt entity reference.
   *
   * @covers ::resolve
   */
  public function testResolveWithEntityReference(): void {
    $prompt = $this->createMock(AiPromptInterface::class);
    $prompt->method('getPrompt')
      ->willReturn('You are a helpful assistant for {message}.');

    $this->storage->method('load')
      ->with('my_prompt')
      ->willReturn($prompt);

    $result = $this->resolver->resolve('ai_prompt:my_prompt');

    $this->assertSame('You are a helpful assistant for {message}.', $result);
  }

  /**
   * Tests resolve() with entity reference and variable substitution.
   *
   * @covers ::resolve
   */
  public function testResolveWithEntityReferenceAndVariables(): void {
    $prompt = $this->createMock(AiPromptInterface::class);
    $prompt->method('getPrompt')
      ->willReturn('Help the user with: {message}');

    $this->storage->method('load')
      ->with('helper_prompt')
      ->willReturn($prompt);

    $result = $this->resolver->resolve(
      'ai_prompt:helper_prompt',
      ['message' => 'write code'],
    );

    $this->assertSame('Help the user with: write code', $result);
  }

  /**
   * Tests resolve() with plain text and variable substitution.
   *
   * @covers ::resolve
   */
  public function testResolveWithPlainTextAndVariables(): void {
    $result = $this->resolver->resolve(
      'Process this: {message}',
      ['message' => 'hello world'],
    );

    $this->assertSame('Process this: hello world', $result);
  }

  /**
   * Tests resolve() with multiple variables.
   *
   * @covers ::resolve
   */
  public function testResolveWithMultipleVariables(): void {
    $result = $this->resolver->resolve(
      '{greeting}, {name}! You said: {message}',
      [
        'greeting' => 'Hello',
        'name' => 'Alice',
        'message' => 'hi there',
      ],
    );

    $this->assertSame('Hello, Alice! You said: hi there', $result);
  }

  /**
   * Tests resolve() throws RuntimeException for missing entity.
   *
   * @covers ::resolve
   */
  public function testResolveThrowsForMissingEntity(): void {
    $this->storage->method('load')
      ->with('nonexistent')
      ->willReturn(NULL);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage("AI prompt entity 'nonexistent' not found.");

    $this->resolver->resolve('ai_prompt:nonexistent');
  }

  /**
   * Tests resolve() with variables that have no matching placeholders.
   *
   * @covers ::resolve
   */
  public function testResolveWithUnusedVariables(): void {
    $result = $this->resolver->resolve(
      'Static text with no placeholders.',
      ['unused_var' => 'value'],
    );

    $this->assertSame('Static text with no placeholders.', $result);
  }

  /**
   * Tests resolve() with empty variables array.
   *
   * @covers ::resolve
   */
  public function testResolveWithEmptyVariables(): void {
    $result = $this->resolver->resolve(
      'Text with {placeholder}',
      [],
    );

    $this->assertSame('Text with {placeholder}', $result);
  }

  /**
   * Tests isReference() returns TRUE for ai_prompt: prefix.
   *
   * @covers ::isReference
   */
  public function testIsReferenceWithValidPrefix(): void {
    $this->assertTrue($this->resolver->isReference('ai_prompt:my_prompt'));
  }

  /**
   * Tests isReference() returns TRUE for ai_prompt: with empty entity ID.
   *
   * @covers ::isReference
   */
  public function testIsReferenceWithEmptyEntityId(): void {
    $this->assertTrue($this->resolver->isReference('ai_prompt:'));
  }

  /**
   * Tests isReference() returns FALSE for plain text.
   *
   * @covers ::isReference
   */
  public function testIsReferenceWithPlainText(): void {
    $this->assertFalse($this->resolver->isReference('You are a helpful assistant.'));
  }

  /**
   * Tests isReference() returns FALSE for empty string.
   *
   * @covers ::isReference
   */
  public function testIsReferenceWithEmptyString(): void {
    $this->assertFalse($this->resolver->isReference(''));
  }

  /**
   * Tests isReference() returns FALSE for similar but incorrect prefix.
   *
   * @covers ::isReference
   */
  public function testIsReferenceWithSimilarPrefix(): void {
    $this->assertFalse($this->resolver->isReference('ai_prompts:my_prompt'));
    $this->assertFalse($this->resolver->isReference('AI_PROMPT:my_prompt'));
    $this->assertFalse($this->resolver->isReference('prompt:my_prompt'));
  }

  /**
   * Tests isReference() returns FALSE when prefix appears mid-string.
   *
   * @covers ::isReference
   */
  public function testIsReferenceWithPrefixMidString(): void {
    $this->assertFalse($this->resolver->isReference('Use ai_prompt:some_id in your text'));
  }

  /**
   * Tests replaceVariables() via resolve with special characters in values.
   *
   * @covers ::resolve
   */
  public function testResolveWithSpecialCharactersInVariables(): void {
    $result = $this->resolver->resolve(
      'Input: {message}',
      ['message' => '<script>alert("xss")</script>'],
    );

    $this->assertSame('Input: <script>alert("xss")</script>', $result);
  }

  /**
   * Tests replaceVariables() via resolve with variable containing braces.
   *
   * @covers ::resolve
   */
  public function testResolveWithBracesInVariableValue(): void {
    $result = $this->resolver->resolve(
      'JSON: {data}',
      ['data' => '{"key": "value"}'],
    );

    $this->assertSame('JSON: {"key": "value"}', $result);
  }

  /**
   * Tests replaceVariables() protected method with reflection.
   *
   * @covers ::replaceVariables
   */
  public function testReplaceVariablesDirectly(): void {
    $reflection = new \ReflectionClass($this->resolver);
    $method = $reflection->getMethod('replaceVariables');

    $result = $method->invoke($this->resolver, 'Hello {name}!', ['name' => 'World']);
    $this->assertSame('Hello World!', $result);
  }

  /**
   * Tests replaceVariables() with empty text.
   *
   * @covers ::replaceVariables
   */
  public function testReplaceVariablesWithEmptyText(): void {
    $reflection = new \ReflectionClass($this->resolver);
    $method = $reflection->getMethod('replaceVariables');

    $result = $method->invoke($this->resolver, '', ['name' => 'World']);
    $this->assertSame('', $result);
  }

  /**
   * Tests replaceVariables() with no variables returns text unchanged.
   *
   * @covers ::replaceVariables
   */
  public function testReplaceVariablesWithNoVariables(): void {
    $reflection = new \ReflectionClass($this->resolver);
    $method = $reflection->getMethod('replaceVariables');

    $result = $method->invoke($this->resolver, 'Static text', []);
    $this->assertSame('Static text', $result);
  }

}
