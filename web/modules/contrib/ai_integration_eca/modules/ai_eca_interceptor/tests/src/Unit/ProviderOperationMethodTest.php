<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_eca_interceptor\Unit;

use Drupal\ai_eca_interceptor\ProviderOperationMethod;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit tests for the shared operation-type to provider-method mapping.
 *
 * The rule used to be duplicated, byte for byte, in
 * ProviderRerouteSubscriber::operationMethodName() and
 * FailoverToProviderAction::operationMethodName(). Both re-invoke the current
 * request's operation against a different provider, so a divergence between
 * them would make reroute and failover disagree on which provider method
 * implements a given operation type — and only for whichever operation type
 * happened to expose the difference. These cases pin the single shared rule.
 *
 * @group ai_eca_interceptor
 */
#[Group('ai_eca_interceptor')]
class ProviderOperationMethodTest extends UnitTestCase {

  /**
   * Tests the operation type to provider method conversion.
   *
   * @param string $operationType
   *   The AI operation type machine name.
   * @param string $expected
   *   The expected provider method name.
   * @param string $message
   *   Assertion message describing the case.
   *
   * @dataProvider operationTypeProvider
   */
  #[DataProvider('operationTypeProvider')]
  public function testFromOperationType(string $operationType, string $expected, string $message): void {
    $this->assertSame($expected, ProviderOperationMethod::fromOperationType($operationType), $message);
  }

  /**
   * Data provider for ::testFromOperationType().
   *
   * @return array<string, array{string, string, string}>
   *   Test cases keyed by description.
   */
  public static function operationTypeProvider(): array {
    return [
      // The real AI operation types this module can reroute or fail over.
      'chat' => [
        'chat',
        'chat',
        'A single-word operation type is already the method name.',
      ],
      'embeddings' => [
        'embeddings',
        'embeddings',
        'A single-word operation type is already the method name.',
      ],
      'moderation' => [
        'moderation',
        'moderation',
        'A single-word operation type is already the method name.',
      ],
      'speech_to_text' => [
        'speech_to_text',
        'speechToText',
        'Every underscore-separated word after the first is capitalized.',
      ],
      'text_to_speech' => [
        'text_to_speech',
        'textToSpeech',
        'Every underscore-separated word after the first is capitalized.',
      ],
      'image_classification' => [
        'image_classification',
        'imageClassification',
        'A two-word operation type folds to camelCase.',
      ],
      // Shape cases.
      'already camelCase' => [
        'speechToText',
        'speechToText',
        'The conversion is idempotent: camelCase input is returned unchanged.',
      ],
      'single word' => [
        'rerank',
        'rerank',
        'A single word has nothing to fold.',
      ],
      'empty string' => [
        '',
        '',
        'An empty operation type yields an empty method name.',
      ],
      'leading underscore' => [
        '_chat',
        'Chat',
        'A leading underscore is consumed and its letter capitalized.',
      ],
      'trailing underscore' => [
        'chat_',
        'chat_',
        'A trailing underscore has no letter to fold, so it survives.',
      ],
      'leading and trailing underscore' => [
        '_chat_',
        'Chat_',
        'Only an underscore followed by a lowercase letter is folded.',
      ],
    ];
  }

  /**
   * Applying the conversion twice is the same as applying it once.
   *
   * The two call sites derive the method name independently, so the mapping
   * must not depend on how many times it has already been applied.
   */
  public function testConversionIsIdempotent(): void {
    foreach (['chat', 'speech_to_text', 'image_classification', '_chat_'] as $operationType) {
      $once = ProviderOperationMethod::fromOperationType($operationType);
      $this->assertSame(
        $once,
        ProviderOperationMethod::fromOperationType($once),
        sprintf('Converting "%s" twice must equal converting it once.', $operationType),
      );
    }
  }

}
