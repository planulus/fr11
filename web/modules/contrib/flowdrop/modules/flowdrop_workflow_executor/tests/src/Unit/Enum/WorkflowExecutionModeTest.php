<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow_executor\Unit\Enum;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_workflow_executor\Enum\WorkflowExecutionMode;
use Drupal\Tests\flowdrop\Unit\Traits\EnumContractTestTrait;

/**
 * Tests the WorkflowExecutionMode enum.
 *
 * @group flowdrop_workflow_executor
 */
#[Group('flowdrop_workflow_executor')]
#[CoversClass(WorkflowExecutionMode::class)]
class WorkflowExecutionModeTest extends UnitTestCase {

  use EnumContractTestTrait;

  /**
   * Tests the covered class.
   */
  public function testCasesAndValues(): void {
    $this->assertBackedEnumValues(WorkflowExecutionMode::class, [
      'Job' => 'job',
      'JobAsync' => 'job_async',
      'JobFireForget' => 'job_fire_forget',
    ]);
  }

  /**
   * Tests label().
   */
  public function testLabels(): void {
    $this->assertEquals('Job (wait for completion)', WorkflowExecutionMode::Job->label());
    $this->assertEquals('Async (return session ID)', WorkflowExecutionMode::JobAsync->label());
    $this->assertEquals('Fire & Forget', WorkflowExecutionMode::JobFireForget->label());
  }

  /**
   * Tests from string construction.
   */
  public function testFromString(): void {
    $this->assertSame(WorkflowExecutionMode::Job, WorkflowExecutionMode::from('job'));
    $this->assertSame(WorkflowExecutionMode::JobAsync, WorkflowExecutionMode::from('job_async'));
    $this->assertSame(WorkflowExecutionMode::JobFireForget, WorkflowExecutionMode::from('job_fire_forget'));
  }

}
