<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\Utility;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop\Constants\EdgeType;
use Drupal\flowdrop\DTO\ExecutionEdge;
use Drupal\flowdrop\DTO\JsApi\Edge as TransportEdge;
use Drupal\flowdrop\Utility\EdgePortClassifier;

/**
 * Tests the shared edge/port classification rules.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
#[CoversClass(EdgePortClassifier::class)]
class EdgePortClassifierTest extends UnitTestCase {

  /**
   * Reserved ports match on exact suffix, not substring.
   *
   * Covers spec-registry: EDGE-1 (kind classification is suffix-exact)
   */
  public function testExactSuffixMatching(): void {
    $this->assertTrue(EdgePortClassifier::isTriggerTarget('node1-input-trigger'));
    $this->assertTrue(EdgePortClassifier::isLoopbackTarget('fe-input-loop_back'));
    $this->assertTrue(EdgePortClassifier::isToolTarget('agent-input-tool'));

    // Substring collisions must NOT match.
    $this->assertFalse(EdgePortClassifier::isToolTarget('agent-input-tool_calls'));
    $this->assertFalse(EdgePortClassifier::isLoopbackTarget('fe-input-loop_back_condition'));
    $this->assertFalse(EdgePortClassifier::isTriggerTarget('node1-input-trigger_count'));

    // Output handles never match input ports.
    $this->assertFalse(EdgePortClassifier::isToolTarget('agent-output-tool'));
  }

  /**
   * Port names extract from either direction.
   *
   * Covers spec-registry: EDGE-1 (handle encoding
   * `{nodeId}-{input|output}-{portName}`)
   */
  public function testPortNameExtraction(): void {
    $this->assertSame('text', EdgePortClassifier::portName('text_input.1-output-text', 'output'));
    $this->assertSame('True', EdgePortClassifier::portName('gateway-output-True', 'output'));
    $this->assertSame('message', EdgePortClassifier::portName('logger-input-message', 'input'));
    $this->assertSame('', EdgePortClassifier::portName('', 'output'));
    $this->assertSame('', EdgePortClassifier::portName('no-direction-marker-here', 'xinput'));
  }

  /**
   * The FIRST direction marker splits the handle; the rest is the port name.
   *
   * A handle is not parsed by counting segments from either end — node ids and
   * port names may both contain hyphens, and either may contain a literal
   * "-input-"/"-output-". The split is at the first occurrence of the
   * direction marker, so everything after it is the port name verbatim,
   * marker included. Splitting at the LAST occurrence would take a node id's
   * marker for the real one and return a truncated port name.
   *
   * Covers spec-registry: EDGE-1 (port name = everything after the FIRST
   * direction marker)
   */
  public function testPortNameSplitsAtTheFirstDirectionMarker(): void {
    // The port name itself contains the marker: kept whole.
    $this->assertSame(
      'b-output-c',
      EdgePortClassifier::portName('a-output-b-output-c', 'output')
    );
    $this->assertSame(
      'a-input-b',
      EdgePortClassifier::portName('n-input-a-input-b', 'input')
    );
    // The opposite direction's marker inside the node id is not a split point.
    $this->assertSame(
      'text',
      EdgePortClassifier::portName('weird-input-node-output-text', 'output')
    );
    // Hyphenated node ids and port names survive intact.
    $this->assertSame(
      'raw-text',
      EdgePortClassifier::portName('my-text-input.1-output-raw-text', 'output')
    );
  }

  /**
   * Explicit data.edgeType wins over handle classification.
   *
   * The precedence runs both ways, which is the whole rule: a declared
   * `tool_availability` makes a non-tool handle a tool edge, and any other
   * declaration makes a `-input-tool` handle NOT one. The handle only decides
   * when no declaration is present.
   *
   * Covers spec-registry: EDGE-5 (`data.edgeType` wins; the `-input-tool`
   * suffix decides only in its absence)
   */
  public function testExplicitEdgeTypePrecedence(): void {
    $this->assertTrue(EdgePortClassifier::isToolEdge(TransportEdge::fromArray([
      'targetHandle' => 'consumer-input-something',
      'data' => ['edgeType' => 'tool_availability'],
    ])));
    // An explicit non-tool declaration overrides a tool-looking handle.
    $this->assertFalse(EdgePortClassifier::isToolEdge(TransportEdge::fromArray([
      'targetHandle' => 'consumer-input-tool',
      'data' => ['edgeType' => 'data'],
    ])));
    // A declared tool edge overrides a non-tool handle in the other direction
    // too — including when there is no handle at all to fall back on.
    $this->assertTrue(EdgePortClassifier::isToolEdge(TransportEdge::fromArray([
      'data' => ['edgeType' => 'tool_availability'],
    ])));
    // No declaration: the handle decides, both ways.
    $this->assertTrue(EdgePortClassifier::isToolEdge(TransportEdge::fromArray([
      'targetHandle' => 'consumer-input-tool',
    ])));
    $this->assertFalse(EdgePortClassifier::isToolEdge(TransportEdge::fromArray([
      'targetHandle' => 'consumer-input-message',
    ])));
    // An empty or non-string declaration is no declaration: fall through.
    $this->assertTrue(EdgePortClassifier::isToolEdge(TransportEdge::fromArray([
      'targetHandle' => 'consumer-input-tool',
      'data' => ['edgeType' => ''],
    ])));
    $this->assertTrue(EdgePortClassifier::isToolEdge(TransportEdge::fromArray([
      'targetHandle' => 'consumer-input-tool',
      'data' => ['edgeType' => TRUE],
    ])));
  }

  /**
   * An unrecognised declaration is no declaration: the handle decides.
   *
   * A declaration only wins if it names a type the engine knows. Returning an
   * unknown string verbatim would make it a type nothing matches: it is not in
   * the set CMP-5 excludes from execution and it is not a classification, so a
   * typo like `loopbak` becomes an ordering edge in the compiled graph and in
   * the forward graph SG-16 walks — where a mistyped loopback edge turns into
   * exactly the forward cycle CMP-5 then hard-errors on. Falling through
   * classifies the edge the way its wiring already reads.
   *
   * This is now the READ/COMPILE-path story only: since R14
   * (`WorkflowValidator::checkEdgeType()`), a *new save* carrying an
   * unrecognised, non-empty `edgeType` is refused before it ever reaches this
   * classifier (see
   * `WorkflowValidatorTest::testR14UnrecognisedEdgeTypeIsRejected`). This
   * test's coverage still matters for a workflow already stored with a bad
   * value before R14 shipped — the classifier's tolerance is what lets it
   * still load and compile; only its *next save* is refused.
   *
   * Covers spec-registry: EDGE-5
   */
  public function testUnrecognisedEdgeTypeFallsThroughToTheHandle(): void {
    $this->assertSame(
      EdgeType::LOOPBACK,
      EdgePortClassifier::edgeType('head-input-loop_back', 'loopbak'),
      'A misspelled loopback must still classify from its handle.',
    );
    $this->assertSame(
      EdgeType::DATA,
      EdgePortClassifier::edgeType('sink-input-message', 'not_a_type'),
      'An unrecognised declaration on an ordinary handle is a data edge.',
    );
    $this->assertTrue(
      EdgePortClassifier::isToolEdge(TransportEdge::fromArray([
        'targetHandle' => 'consumer-input-tool',
        'data' => ['edgeType' => 'not_a_type'],
      ])),
      'An unrecognised declaration must not veto a tool handle.',
    );

    // Every known type still wins outright, in both directions.
    foreach (EdgeType::all() as $known) {
      $this->assertSame(
        $known,
        EdgePortClassifier::edgeType('consumer-input-tool', $known),
        "A declared '{$known}' must override the tool handle.",
      );
    }
  }

  /**
   * Error edges are recognised on the execution record's source handle.
   *
   * Covers spec-registry: EDGE-6 (error edge = an ExecutionEdge whose source
   * handle ends exactly `-output-error`).
   */
  public function testErrorEdgeClassification(): void {
    // Job-metadata execution record (snake_case source_handle).
    $this->assertTrue(EdgePortClassifier::isErrorEdge(ExecutionEdge::fromMetadata([
      'source' => 'http',
      'source_handle' => 'http-output-error',
    ])));
    // A normal output edge is not an error edge.
    $this->assertFalse(EdgePortClassifier::isErrorEdge(ExecutionEdge::fromMetadata([
      'source' => 'http',
      'source_handle' => 'http-output-result',
    ])));
    // Substring collisions must NOT match: the suffix is exact, so a port
    // whose name merely starts with "error" is an ordinary data output.
    foreach (['error_code', 'error_detail', 'errors'] as $portName) {
      $this->assertFalse(
        EdgePortClassifier::isErrorEdge(ExecutionEdge::fromMetadata([
          'source_handle' => 'http-output-' . $portName,
        ])),
        "http-output-$portName is not an error edge.",
      );
    }
    // Missing handle: not an error edge.
    $this->assertFalse(EdgePortClassifier::isErrorEdge(ExecutionEdge::fromMetadata(['source' => 'http'])));

    // The reserved-output check is symmetric with the input variant.
    $this->assertTrue(EdgePortClassifier::isReservedOutputPort('n-output-error', 'error'));
    $this->assertFalse(EdgePortClassifier::isReservedOutputPort('n-input-error', 'error'));
  }

  /**
   * Tool-only detection mirrors the compiler rule.
   *
   * Covers spec-registry: EDGE-7 (≥1 outgoing edge and all of them tool
   * edges; zero outgoing edges is not tool-only).
   */
  public function testToolOnlyNode(): void {
    $edges = array_map(TransportEdge::fromArray(...), [
      ['source' => 'tool_a', 'target' => 'agent', 'targetHandle' => 'agent-input-tool'],
      ['source' => 'mixed', 'target' => 'agent', 'targetHandle' => 'agent-input-tool'],
      ['source' => 'mixed', 'target' => 'sink', 'targetHandle' => 'sink-input-message'],
      ['source' => 'plain', 'target' => 'sink', 'targetHandle' => 'sink-input-message'],
    ]);

    $this->assertTrue(EdgePortClassifier::isToolOnlyNode('tool_a', $edges));
    // Mixed outputs keep the node executable.
    $this->assertFalse(EdgePortClassifier::isToolOnlyNode('mixed', $edges));
    $this->assertFalse(EdgePortClassifier::isToolOnlyNode('plain', $edges));
    // No outgoing edges at all: not tool-only (it is a sink/terminal node).
    $this->assertFalse(EdgePortClassifier::isToolOnlyNode('sink', $edges));
  }

}
