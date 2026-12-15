<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\ListBuilder;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\flowdrop\ListBuilder\ListSort;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests how an admin list resolves its sort column.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
#[CoversClass(ListSort::class)]
final class ListSortTest extends UnitTestCase {

  /**
   * A translation that turns the English headers into German.
   */
  private TranslationInterface $german;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $words = ['Label' => 'Bezeichnung', 'Status' => 'Zustand', 'Updated' => 'Aktualisiert', 'Nodes' => 'Knoten'];
    $german = $this->createMock(TranslationInterface::class);
    $german->method('translateString')->willReturnCallback(
      static fn (TranslatableMarkup $markup): string => $words[$markup->getUntranslatedString()] ?? $markup->getUntranslatedString(),
    );
    $this->german = $german;
  }

  /**
   * A translated header still finds its column (bug B2).
   */
  public function testTranslatedHeaderResolves(): void {
    $request = new Request(['order' => 'Bezeichnung', 'sort' => 'asc']);
    $this->assertSame(['label', 'ASC'], ListSort::resolve($this->header(), $request, ['label', 'status', 'changed']));
  }

  /**
   * Without "order", the header's default column and direction apply.
   */
  public function testDefaultColumn(): void {
    $this->assertSame(['changed', 'DESC'], ListSort::resolve($this->header(), new Request(), ['label', 'changed']));
  }

  /**
   * A column that may not be sorted falls back to the default.
   */
  public function testUnsortableColumnFallsBack(): void {
    $request = new Request(['order' => 'Knoten', 'sort' => 'asc']);
    $this->assertSame(['changed', 'DESC'], ListSort::resolve($this->header(), $request, ['label', 'changed']));
  }

  /**
   * An English "order" from an old bookmark no longer matches in German.
   *
   * It falls back to the default instead of failing.
   */
  public function testUnknownOrderFallsBack(): void {
    $request = new Request(['order' => 'Label', 'sort' => 'asc']);
    [$field] = ListSort::resolve($this->header(), $request, ['label', 'changed']);
    $this->assertSame('changed', $field);
  }

  /**
   * A list with no sortable default resolves to no field.
   */
  public function testNoDefault(): void {
    $header = ['label' => ['data' => 'Label', 'field' => 'label']];
    $this->assertSame([NULL, 'ASC'], ListSort::resolve($header, new Request(), []));
  }

  /**
   * Builds a German header like the Workflows list's.
   *
   * @return array<string, array<string, mixed>>
   *   The header.
   */
  private function header(): array {
    // phpcs:ignore Drupal.Semantics.FunctionT.NotLiteralString
    $t = fn (string $text): TranslatableMarkup => new TranslatableMarkup($text, [], [], $this->german);
    return [
      'label' => ['data' => $t('Label'), 'field' => 'label'],
      'status' => ['data' => $t('Status'), 'field' => 'status'],
      'nodes' => ['data' => $t('Nodes'), 'field' => 'nodes'],
      'changed' => ['data' => $t('Updated'), 'field' => 'changed', 'sort' => 'desc'],
      'operations' => ['data' => 'Operations'],
    ];
  }

}
