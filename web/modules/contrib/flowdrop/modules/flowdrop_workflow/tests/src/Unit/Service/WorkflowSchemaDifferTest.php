<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Unit\Service;

use Drupal\flowdrop_workflow\Service\WorkflowSchemaDiffer;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests the WorkflowSchemaDiffer classification rules.
 *
 * Focuses on the author-annotation tier added alongside exposed-input
 * metadata: a change confined to title/description/examples is PATCH, while
 * any structural change still dominates as minor/major.
 *
 * @group flowdrop_workflow
 */
#[CoversClass(WorkflowSchemaDiffer::class)]
class WorkflowSchemaDifferTest extends UnitTestCase {

  /**
   * The differ under test.
   */
  private WorkflowSchemaDiffer $differ;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->differ = new WorkflowSchemaDiffer();
  }

  /**
   * Wraps a single property fragment in an object schema.
   *
   * @param array<string, mixed> $fragment
   *   The property fragment for the "in" property.
   *
   * @return array<string, mixed>
   *   An object schema exposing a single "in" property.
   */
  private function schema(array $fragment): array {
    return ['type' => 'object', 'properties' => ['in' => $fragment]];
  }

  /**
   * A description-only edit classifies PATCH.
   */
  public function testDescriptionOnlyChangeIsPatch(): void {
    $before = $this->schema(['type' => 'string', 'description' => 'Old.']);
    $after = $this->schema(['type' => 'string', 'description' => 'New.']);

    $result = $this->differ->diff($before, $after, NULL, NULL);

    $this->assertSame('patch', $result['level']);
  }

  /**
   * Adding examples where there were none classifies PATCH.
   */
  public function testExamplesAddedIsPatch(): void {
    $before = $this->schema(['type' => 'string']);
    $after = $this->schema(['type' => 'string', 'examples' => ['a@b.com']]);

    $result = $this->differ->diff($before, $after, NULL, NULL);

    $this->assertSame('patch', $result['level']);
  }

  /**
   * A title edit classifies PATCH.
   */
  public function testTitleOnlyChangeIsPatch(): void {
    $before = $this->schema(['type' => 'string', 'title' => 'Email']);
    $after = $this->schema(['type' => 'string', 'title' => 'Customer email']);

    $result = $this->differ->diff($before, $after, NULL, NULL);

    $this->assertSame('patch', $result['level']);
  }

  /**
   * A structural change alongside an annotation change still classifies major.
   *
   * PATCH must never mask a real contract change.
   */
  public function testStructuralChangeDominatesAnnotationChange(): void {
    $before = $this->schema(['type' => 'string', 'description' => 'Old.']);
    $after = $this->schema(['type' => 'integer', 'description' => 'New.']);

    $result = $this->differ->diff($before, $after, NULL, NULL);

    $this->assertSame('major', $result['level']);
  }

  /**
   * Identical snapshots classify none — an annotation match is not a change.
   */
  public function testIdenticalAnnotatedSnapshotsAreNone(): void {
    $schema = $this->schema([
      'type' => 'string',
      'title' => 'Email',
      'description' => 'Customer email.',
      'examples' => ['a@b.com'],
    ]);

    $result = $this->differ->diff($schema, $schema, NULL, NULL);

    $this->assertSame('none', $result['level']);
  }

  /**
   * Annotation changes on the output side also classify PATCH.
   *
   * The differ is direction-agnostic; only the builder scopes authoring to
   * inputs.
   */
  public function testOutputAnnotationChangeIsPatch(): void {
    $before = $this->schema(['type' => 'string', 'description' => 'Old.']);
    $after = $this->schema(['type' => 'string', 'description' => 'New.']);

    $result = $this->differ->diff(NULL, NULL, $before, $after);

    $this->assertSame('patch', $result['level']);
  }

}
