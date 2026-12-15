<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_orchestration_connector\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_orchestration_connector\Service\InvokeTriggerService;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests execution_id is the pipeline entity id on every engine.
 *
 * The engines disagree: the pipeline engines return the entity id, but the
 * asynchronous engine returns a synthetic request id and hides the entity id
 * in metadata.pipeline_id. A platform correlating on execution_id -- the
 * obvious reading, and the id the poll response echoes as pipeline_id --
 * could not match an async run to its result.
 *
 * spec-registry: OCX-7
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
class ExecutionIdCorrelationTest extends UnitTestCase {

  /**
   * Calls the protected normaliser without booting the container.
   *
   * @param array<string, mixed> $response
   *   The orchestration response array.
   *
   * @return array<string, mixed>
   *   The normalised response.
   */
  private function normalise(array $response): array {
    $service = (new \ReflectionClass(InvokeTriggerService::class))
      ->newInstanceWithoutConstructor();

    $method = new \ReflectionMethod($service, 'normaliseExecutionId');

    /** @var array<string, mixed> $result */
    $result = $method->invoke($service, $response);
    return $result;
  }

  /**
   * Tests the synthetic async id is replaced by the pipeline entity id.
   */
  public function testAsyncSyntheticIdIsReplaced(): void {
    $result = $this->normalise([
      'execution_id' => 'pipeline_orch_triage_orch_6a6def528fe387.43126579',
      'status' => 'queued',
      'metadata' => ['pipeline_id' => 6918],
    ]);

    $this->assertSame('6918', $result['execution_id']);
  }

  /**
   * Tests an already-correct id survives unchanged.
   */
  public function testEntityIdIsLeftAlone(): void {
    $result = $this->normalise([
      'execution_id' => '6911',
      'status' => 'completed',
      'metadata' => ['pipeline_id' => '6911'],
    ]);

    $this->assertSame('6911', $result['execution_id']);
  }

  /**
   * Tests a run with no pipeline entity keeps whatever id it had.
   *
   * Such a run never appears in a poll either, so there is nothing to
   * correlate it against and nothing to rewrite.
   */
  public function testRunWithoutPipelineEntityIsUntouched(): void {
    $result = $this->normalise([
      'execution_id' => 'inmem_f8ea2671-0c53-4721-8dc1-d1947ea666bc',
      'status' => 'completed',
      'metadata' => ['orchestrator_type' => 'flowdrop_runtime:synchronous'],
    ]);

    $this->assertSame(
      'inmem_f8ea2671-0c53-4721-8dc1-d1947ea666bc',
      $result['execution_id'],
    );
  }

  /**
   * Tests a response with no metadata at all is passed through.
   */
  public function testMissingMetadataIsTolerated(): void {
    $result = $this->normalise([
      'execution_id' => 'whatever',
      'status' => 'failed',
    ]);

    $this->assertSame('whatever', $result['execution_id']);
  }

}
