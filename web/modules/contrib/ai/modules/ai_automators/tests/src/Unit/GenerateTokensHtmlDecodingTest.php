<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_automators\Unit;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\ai_automators\PluginBaseClasses\ExternalBase;
use Drupal\ai_automators\PluginBaseClasses\RuleBase;
use Drupal\ai_automators\PluginBaseClasses\SimpleTextCompletion;
use Drupal\ai_automators\PluginInterfaces\AiAutomatorTypeInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that generateTokens() decodes HTML entities for the context token.
 *
 * Every assertion runs against each base class automator types extend, so
 * their generateTokens() implementations cannot silently re-diverge.
 *
 * @group ai_automators
 * @coversDefaultClass \Drupal\ai_automators\PluginBaseClasses\RuleBase
 *
 * @see \Drupal\Tests\ai_automators\Kernel\LabelEntityDecodeTest
 */
#[Group('ai_automators')]
#[CoversMethod(RuleBase::class, 'generateTokens')]
class GenerateTokensHtmlDecodingTest extends UnitTestCase {

  /**
   * The base field value as CKEditor stores "Tom & Jerry's "best" episode".
   */
  const STORED_VALUE = '<p>Tom &amp; Jerry&#039;s "best" episode</p>';

  /**
   * Every base class automator types extend for generateTokens().
   *
   * @return array<string, array{class-string}>
   *   Test cases keyed by class basename.
   */
  public static function providerImplementations(): array {
    return [
      'RuleBase' => [GenerateTokensRuleBaseStub::class],
      'SimpleTextCompletion' => [SimpleTextCompletion::class],
      'ExternalBase' => [GenerateTokensExternalBaseStub::class],
    ];
  }

  /**
   * The RuleBase classes, which also run generateTokens() in token mode.
   *
   * @return array<string, array{class-string}>
   *   Test cases keyed by class basename.
   */
  public static function providerRuleBaseImplementations(): array {
    return [
      'RuleBase' => [GenerateTokensRuleBaseStub::class],
      'SimpleTextCompletion' => [SimpleTextCompletion::class],
    ];
  }

  /**
   * Without a base field, as in token mode, the context tokens are empty.
   *
   * @param class-string $class
   *   The automator type class to exercise.
   *
   * @dataProvider providerRuleBaseImplementations
   * @covers ::generateTokens
   */
  #[DataProvider('providerRuleBaseImplementations')]
  public function testMissingBaseFieldYieldsEmptyStrings(string $class): void {
    $rule = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    assert($rule instanceof AiAutomatorTypeInterface);

    $storage = $this->createStub(FieldStorageDefinitionInterface::class);
    $storage->method('getCardinality')->willReturn(-1);
    $fieldDefinition = $this->createStub(FieldDefinitionInterface::class);
    $fieldDefinition->method('getFieldStorageDefinition')->willReturn($storage);

    // A real entity throws for an unknown field name.
    $entity = $this->createStub(ContentEntityInterface::class);
    $entity->method('get')->willThrowException(new \InvalidArgumentException('Field  is unknown.'));

    $tokens = $rule->generateTokens($entity, $fieldDefinition, ['base_field' => ''], 0);

    $this->assertSame('', $tokens['context']);
    $this->assertSame('', $tokens['raw_context']);
  }

  /**
   * The context token arrives as plain text, with entities decoded.
   *
   * @param class-string $class
   *   The automator type class to exercise.
   *
   * @dataProvider providerImplementations
   * @covers ::generateTokens
   */
  #[DataProvider('providerImplementations')]
  public function testContextEntitiesAreDecoded(string $class): void {
    $tokens = $this->generateTokens($class, self::STORED_VALUE);

    $this->assertSame('Tom & Jerry\'s "best" episode', $tokens['context']);
    $this->assertStringNotContainsString('&amp;', $tokens['context']);
    $this->assertStringNotContainsString('&#039;', $tokens['context']);
  }

  /**
   * The raw_context token stays byte-identical to the stored value.
   *
   * @param class-string $class
   *   The automator type class to exercise.
   *
   * @dataProvider providerImplementations
   * @covers ::generateTokens
   */
  #[DataProvider('providerImplementations')]
  public function testRawContextIsUntouched(string $class): void {
    $tokens = $this->generateTokens($class, self::STORED_VALUE);

    $this->assertSame(self::STORED_VALUE, $tokens['raw_context']);
  }

  /**
   * Entities only ENT_QUOTES | ENT_HTML5 covers are decoded as well.
   *
   * @param class-string $class
   *   The automator type class to exercise.
   *
   * @dataProvider providerImplementations
   * @covers ::generateTokens
   */
  #[DataProvider('providerImplementations')]
  public function testQuoteAndHtml5EntitiesAreDecoded(string $class): void {
    // &apos; needs ENT_HTML5, &quot; needs ENT_QUOTES.
    $tokens = $this->generateTokens($class, '&apos;a&apos; &quot;b&quot;&nbsp;c');

    $this->assertSame("'a' \"b\"\u{00A0}c", $tokens['context']);
  }

  /**
   * An ampersand that is not part of an entity survives untouched.
   *
   * @param class-string $class
   *   The automator type class to exercise.
   *
   * @dataProvider providerImplementations
   * @covers ::generateTokens
   */
  #[DataProvider('providerImplementations')]
  public function testBareAmpersandIsPreserved(string $class): void {
    $tokens = $this->generateTokens($class, 'sales & marketing');

    $this->assertSame('sales & marketing', $tokens['context']);
  }

  /**
   * A delta the base field does not have yields empty strings, not a warning.
   *
   * @param class-string $class
   *   The automator type class to exercise.
   *
   * @dataProvider providerImplementations
   * @covers ::generateTokens
   */
  #[DataProvider('providerImplementations')]
  public function testMissingDeltaYieldsEmptyStrings(string $class): void {
    $tokens = $this->generateTokens($class, self::STORED_VALUE, -1, 5);

    $this->assertSame('', $tokens['context']);
    $this->assertSame('', $tokens['raw_context']);
  }

  /**
   * Unlimited cardinality gives an empty max_amount, a fixed one gives a count.
   *
   * @param class-string $class
   *   The automator type class to exercise.
   *
   * @dataProvider providerImplementations
   * @covers ::generateTokens
   */
  #[DataProvider('providerImplementations')]
  public function testMaxAmountFollowsCardinality(string $class): void {
    $this->assertSame('', $this->generateTokens($class, 'text', -1)['max_amount']);
    $this->assertSame(3, $this->generateTokens($class, 'text', 3)['max_amount']);
  }

  /**
   * Runs generateTokens() on the given class against a mocked base field.
   *
   * @param class-string $class
   *   The automator type class to exercise.
   * @param string $storedValue
   *   The value the base field holds at delta 0.
   * @param int $cardinality
   *   The target field cardinality.
   * @param int $delta
   *   The base field delta to read.
   *
   * @return array<string, mixed>
   *   The generated tokens.
   */
  private function generateTokens(string $class, string $storedValue, int $cardinality = -1, int $delta = 0): array {
    // Skipping the constructor: its dependencies include final classes that
    // cannot be mocked, and generateTokens() never touches them.
    $rule = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    assert($rule instanceof AiAutomatorTypeInterface);

    $itemList = $this->createStub(FieldItemListInterface::class);
    $itemList->method('getValue')->willReturn([['value' => $storedValue]]);

    $entity = $this->createStub(ContentEntityInterface::class);
    $entity->method('hasField')->willReturnMap([['body', TRUE]]);
    $entity->method('get')->willReturnMap([['body', $itemList]]);

    $storage = $this->createStub(FieldStorageDefinitionInterface::class);
    $storage->method('getCardinality')->willReturn($cardinality);

    $fieldDefinition = $this->createStub(FieldDefinitionInterface::class);
    $fieldDefinition->method('getFieldStorageDefinition')->willReturn($storage);

    return $rule->generateTokens($entity, $fieldDefinition, ['base_field' => 'body'], $delta);
  }

}

/**
 * Minimal concrete RuleBase for reflection-based instantiation in tests.
 */
class GenerateTokensRuleBaseStub extends RuleBase {

  /**
   * {@inheritdoc}
   */
  public function generate(
    ContentEntityInterface $entity,
    FieldDefinitionInterface $fieldDefinition,
    array $automatorConfig,
  ) {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function storeValues(
    ContentEntityInterface $entity,
    array $values,
    FieldDefinitionInterface $fieldDefinition,
    array $automatorConfig,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function verifyValue(
    ContentEntityInterface $entity,
    $value,
    FieldDefinitionInterface $fieldDefinition,
    array $automatorConfig,
  ) {
    return TRUE;
  }

}

/**
 * Minimal concrete ExternalBase for reflection-based instantiation in tests.
 */
class GenerateTokensExternalBaseStub extends ExternalBase {

}
