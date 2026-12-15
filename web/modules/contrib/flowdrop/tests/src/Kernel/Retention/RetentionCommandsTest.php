<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Kernel\Retention;

use Drupal\flowdrop\Drush\Commands\RetentionCommands;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the shape of the rows the Drush command emits.
 *
 * The human table and the structured formats share one report but not one
 * presentation: a caller asking for JSON wants numbers it can do arithmetic
 * on, not "198.7 MB" and "34,773" to parse back.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
final class RetentionCommandsTest extends RetentionKernelTestBase {

  /**
   * Tests that structured output carries raw measurements.
   */
  public function testStructuredRowsAreRaw(): void {
    $this->createPipeline('completed', 400);
    $this->createPipeline('paused', 400);

    $row = $this->rows('json')['flowdrop_pipeline'];

    $this->assertSame('flowdrop_pipeline', $row['type']);
    $this->assertSame('policy', $row['kind']);
    $this->assertSame('off', $row['mode']);
    $this->assertSame(2, $row['rows']);
    $this->assertSame(1, $row['excluded']);
    $this->assertSame(1, $row['eligible_success']);
    $this->assertSame(0, $row['eligible_failure']);
    $this->assertIsInt($row['oldest'], 'oldest must be a unix timestamp, not a humanised age.');
    $this->assertGreaterThan(1000000000, $row['oldest']);
    $this->assertNull($row['policy'], 'A governed type has no foreign policy, and "-" is not a value.');
    $this->assertNull($row['error']);

    if ($this->databaseReportsTableSizes()) {
      $this->assertIsInt($row['bytes']);
    }
    else {
      $this->assertNull($row['bytes']);
    }
  }

  /**
   * Tests that eligibility is two columns, not one slash-joined string.
   */
  public function testEligibilityIsTwoSeparateColumns(): void {
    $row = $this->rows('json')['state_checkpoint'];

    $this->assertArrayHasKey('eligible_success', $row);
    $this->assertArrayHasKey('eligible_failure', $row);
    $this->assertArrayNotHasKey('eligible', $row);
    $this->assertNull($row['eligible_failure'], 'A type with no status field has no failure threshold.');
  }

  /**
   * Tests that the human table still humanises.
   *
   * The table branch writes its caveats to the Drush output stream, which a
   * bare command object has none of, so the rows are built through the row
   * builder the command itself uses.
   */
  public function testTableRowsAreHumanised(): void {
    $this->createPipeline('completed', 400);

    $row = $this->humanisedRows()['flowdrop_pipeline'];

    $this->assertSame('1', $row['rows']);
    $this->assertIsString($row['oldest']);
    $this->assertStringEndsWith('d', $row['oldest']);
    $this->assertSame('-', $row['policy']);
    if ($this->databaseReportsTableSizes()) {
      $this->assertIsString($row['bytes']);
      $this->assertMatchesRegularExpression('/^[0-9.]+ (B|KB|MB|GB|TB)$/', $row['bytes']);
    }
  }

  /**
   * The rows the table branch would render.
   *
   * @return array<string, array<string, mixed>>
   *   The humanised command rows.
   */
  private function humanisedRows(): array {
    $method = new \ReflectionMethod(RetentionCommands::class, 'buildRows');
    $commands = new RetentionCommands($this->reportService(), $this->time());

    /** @var array<string, array<string, mixed>> $rows */
    $rows = $method->invoke($commands, $this->reportService()->report(TRUE), TRUE);

    return $rows;
  }

  /**
   * Runs the command and returns its rows.
   *
   * Driven through the command method rather than the row builder, so the
   * `format` option really is what decides between raw and humanised output.
   * A structured format prints no caveats, so no Drush output stream is
   * needed to exercise it.
   *
   * @param string $format
   *   The output format to ask for.
   *
   * @return array<string, array<string, mixed>>
   *   The command rows.
   */
  private function rows(string $format): array {
    $commands = new RetentionCommands($this->reportService(), $this->time());
    $result = $commands->retentionReport(['format' => $format, 'refresh' => TRUE]);

    /** @var array<string, array<string, mixed>> $rows */
    $rows = $result->getArrayCopy();

    return $rows;
  }

}
