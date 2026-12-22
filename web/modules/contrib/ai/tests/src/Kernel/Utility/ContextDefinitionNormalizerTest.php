<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Kernel\Utility;

use Drupal\Core\Plugin\Context\ContextDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\KernelTests\KernelTestBase;
use Drupal\ai_test\Plugin\AiFunctionCall\Calculator;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;

/**
 * Tests the array nesting the context definition normalizer produces.
 *
 * @coversDefaultClass \Drupal\ai\Utility\ContextDefinitionNormalizer
 *
 * @group ai
 */
#[Group('ai')]
#[CoversMethod(\Drupal\ai\Utility\ContextDefinitionNormalizer::class, 'normalize')]
#[RunTestsInSeparateProcesses]
class ContextDefinitionNormalizerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ai', 'ai_test', 'system', 'user'];

  /**
   * The normalizer under test.
   *
   * @var \Drupal\ai\Utility\ContextDefinitionNormalizer
   */
  protected $normalizer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->normalizer = $this->container->get('ai.context_definition_normalizer');
  }

  /**
   * Normalizes a single definition and returns its rendered property array.
   *
   * @param \Drupal\Core\Plugin\Context\ContextDefinition $definition
   *   The definition to normalize.
   *
   * @return array
   *   The rendered property array.
   */
  protected function normalizeOne(ContextDefinition $definition): array {
    $properties = $this->normalizer->normalize(['subject' => $definition]);
    $this->assertCount(1, $properties);
    return reset($properties)->renderPropertyArray();
  }

  /**
   * A list combined with multiple must not be nested twice.
   *
   * A "list" data type is already expanded into an array of strings, so the
   * multiple flag must not wrap it again.
   *
   * @covers ::normalize
   */
  #[Test]
  public function testListWithMultipleIsNotDoubleWrapped(): void {
    $property = $this->normalizeOne(new ContextDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Values'),
      required: TRUE,
      multiple: TRUE,
    ));

    $this->assertSame('array', $property['type']);
    $this->assertSame('string', $property['items']['type'], 'A list is an array of strings, not an array of arrays.');
    $this->assertSame(1, $property['minItems'], 'A required list keeps its minItems on the outer array.');
  }

  /**
   * Simple tool items combined with multiple must not be nested twice.
   *
   * @covers ::normalize
   */
  #[Test]
  public function testSimpleToolItemsWithMultipleIsNotDoubleWrapped(): void {
    $property = $this->normalizeOne(new ContextDefinition(
      data_type: 'map',
      label: new TranslatableMarkup('Values'),
      required: TRUE,
      multiple: TRUE,
      constraints: [
        'SimpleToolItems' => ['type' => 'string'],
      ],
    ));

    $this->assertSame('array', $property['type']);
    $this->assertSame(['type' => 'string'], $property['items']);
    $this->assertSame(1, $property['minItems']);
  }

  /**
   * Complex tool items combined with multiple must not be nested twice.
   *
   * This is the combination used by the content entity seeder: the schema has
   * to advertise a flat array of objects, because that is what the tools
   * consuming it read back.
   *
   * @covers ::normalize
   */
  #[Test]
  public function testComplexToolItemsWithMultipleIsNotDoubleWrapped(): void {
    $property = $this->normalizeOne(new ContextDefinition(
      data_type: 'map',
      label: new TranslatableMarkup('Entity array'),
      required: TRUE,
      multiple: TRUE,
      constraints: [
        'ComplexToolItems' => ['value' => Calculator::class],
      ],
    ));

    $this->assertSame('array', $property['type']);
    $this->assertSame('object', $property['items']['type'], 'The items are the sub tool objects themselves, not another array.');
    $this->assertArrayHasKey('expression', $property['items']['properties'], 'The sub tool parameters are reachable one level down.');
    $this->assertSame(1, $property['minItems']);
  }

  /**
   * A plain scalar with multiple is still wrapped into an array.
   *
   * Guards the other direction: the fix for the double wrapping must not stop
   * the multiple flag from working on definitions that are not lists.
   *
   * @covers ::normalize
   */
  #[Test]
  public function testScalarWithMultipleIsStillWrapped(): void {
    $property = $this->normalizeOne(new ContextDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Tags'),
      required: TRUE,
      multiple: TRUE,
    ));

    $this->assertSame('array', $property['type']);
    $this->assertSame('string', $property['items']['type']);
    $this->assertSame(1, $property['minItems']);
  }

  /**
   * A plain scalar without multiple stays scalar.
   *
   * @covers ::normalize
   */
  #[Test]
  public function testScalarWithoutMultipleIsNotWrapped(): void {
    $property = $this->normalizeOne(new ContextDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Title'),
      required: TRUE,
    ));

    $this->assertSame('string', $property['type']);
    $this->assertArrayNotHasKey('items', $property);
  }

}
