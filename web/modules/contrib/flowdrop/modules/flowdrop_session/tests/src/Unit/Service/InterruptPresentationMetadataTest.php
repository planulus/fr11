<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Unit\Service;

use Drupal\flowdrop_session\Service\InterruptPresentationMetadata;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the schema_form -> frontend presentation translation.
 *
 * The HITL processors all raise `schema_form` interrupts and encode the UI
 * shape in the schema. The frontend dispatcher only understands the older
 * type strings, and renders no controls at all for an unknown type — its
 * fallback label is "Action Required". So the translation is what stands
 * between a working HITL bubble and a dead one (#3592434).
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
#[CoversClass(InterruptPresentationMetadata::class)]
class InterruptPresentationMetadataTest extends UnitTestCase {

  /**
   * The builder under test.
   */
  private InterruptPresentationMetadata $builder;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->builder = new InterruptPresentationMetadata();
  }

  /**
   * Every HITL shape must translate out of `schema_form`.
   *
   * @param array<string, mixed> $schema
   *   The schema the node processor encoded.
   * @param string $expected
   *   The presentation type the frontend dispatcher needs.
   */
  #[DataProvider('presentationTypeCases')]
  public function testDerivesPresentationType(array $schema, string $expected): void {
    $this->assertSame($expected, $this->builder->derivePresentationType($schema));
  }

  /**
   * Data provider for presentation-type translation.
   *
   * @return array<string, array{array<string, mixed>, string}>
   *   Schema and expected presentation type.
   */
  public static function presentationTypeCases(): array {
    return [
      'confirmation' => [['type' => 'boolean', 'presentation' => 'confirmation'], 'confirmation'],
      'form' => [['type' => 'object', 'properties' => []], 'form'],
      'choice single' => [['type' => 'string', 'enum' => ['a', 'b']], 'choice'],
      'choice multi' => [['type' => 'array', 'items' => ['enum' => ['a', 'b']]], 'choice'],
      'text' => [['type' => 'string', 'format' => 'text'], 'text'],
      'unknown shape stays schema_form' => [['type' => 'integer'], 'schema_form'],
    ];
  }

  /**
   * The approval gate must arrive as a renderable confirmation.
   *
   * This is the reported regression: an HTTP Request node's approval gate
   * reached the UI as `schema_form` and rendered with no Approve/Decline
   * buttons, leaving the session unresolvable.
   */
  public function testApprovalGateBecomesConfirmationWithSchemaLabels(): void {
    $metadata = $this->builder->build([
      'id' => '899048fb-0e0a-49ea-8745-ee87cddc6953',
      'type' => 'schema_form',
      'nodeId' => 'http_request.1',
      'workflowId' => 'an_agent',
      'schema' => [
        'type' => 'boolean',
        'presentation' => 'confirmation',
        'confirmLabel' => 'Approve',
        'declineLabel' => 'Decline',
      ],
    ], '91');

    $this->assertSame('interrupt_request', $metadata['type']);
    $this->assertSame('confirmation', $metadata['interrupt_type']);
    $this->assertSame('Approve', $metadata['confirm_label']);
    $this->assertSame('Decline', $metadata['cancel_label']);
    $this->assertSame('http_request.1', $metadata['node_id']);
    $this->assertSame('an_agent', $metadata['workflow_id']);
    $this->assertSame('91', $metadata['execution_id']);
  }

  /**
   * Legacy `options` labels still win over schema-derived ones.
   */
  public function testLegacyOptionLabelsOverrideSchemaLabels(): void {
    $metadata = $this->builder->build([
      'type' => 'schema_form',
      'schema' => [
        'type' => 'boolean',
        'presentation' => 'confirmation',
        'confirmLabel' => 'Approve',
        'declineLabel' => 'Decline',
      ],
      'options' => [
        ['value' => 'true', 'label' => 'Go ahead'],
        ['value' => 'false', 'label' => 'Stop'],
      ],
    ], '91');

    $this->assertSame('confirmation', $metadata['interrupt_type']);
    $this->assertSame('Go ahead', $metadata['confirm_label']);
    $this->assertSame('Stop', $metadata['cancel_label']);
  }

  /**
   * Choice options are derived from the schema's parallel enum arrays.
   */
  public function testChoiceOptionsDerivedFromEnumArrays(): void {
    $metadata = $this->builder->build([
      'type' => 'schema_form',
      'schema' => [
        'type' => 'string',
        'enum' => ['a', 'b'],
        'enumLabels' => ['Alpha', 'Beta'],
        'enumDescriptions' => ['First', ''],
        'minSelections' => 1,
        'maxSelections' => 2,
      ],
    ], '91');

    $this->assertSame('choice', $metadata['interrupt_type']);
    $this->assertSame([
      ['value' => 'a', 'label' => 'Alpha', 'description' => 'First'],
      ['value' => 'b', 'label' => 'Beta'],
    ], $metadata['options']);
    $this->assertSame(1, $metadata['min_selections']);
    $this->assertSame(2, $metadata['max_selections']);
  }

  /**
   * A text interrupt carries its placeholder and bounds.
   */
  public function testTextConstraintsAreSurfaced(): void {
    $metadata = $this->builder->build([
      'type' => 'schema_form',
      'schema' => [
        'type' => 'string',
        'format' => 'multiline',
        'placeholder' => 'Enter a URL',
        'minLength' => 3,
        'maxLength' => 200,
      ],
    ], '91');

    $this->assertSame('text', $metadata['interrupt_type']);
    $this->assertTrue($metadata['multiline']);
    $this->assertSame('Enter a URL', $metadata['placeholder']);
    $this->assertSame(3, $metadata['min_length']);
    $this->assertSame(200, $metadata['max_length']);
  }

  /**
   * A non-schema_form type passes through untranslated.
   */
  public function testNonSchemaFormTypeIsUntouched(): void {
    $metadata = $this->builder->build([
      'type' => 'pause',
      'schema' => NULL,
    ], NULL);

    $this->assertSame('pause', $metadata['interrupt_type']);
    $this->assertNull($metadata['execution_id']);
  }

}
