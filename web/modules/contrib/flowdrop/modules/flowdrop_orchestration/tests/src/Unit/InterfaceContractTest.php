<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_orchestration\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorInterface;
use Drupal\Tests\flowdrop\Unit\Traits\InterfaceContractTestTrait;

/**
 * Tests orchestration interface contracts are stable.
 *
 * @group flowdrop_orchestration
 */
#[Group('flowdrop_orchestration')]
#[CoversNothing]
class InterfaceContractTest extends UnitTestCase {

  use InterfaceContractTestTrait;

  /**
   * Tests OrchestratorInterface method signatures.
   */
  public function testOrchestratorInterface(): void {
    $this->assertInterfaceHasMethod(OrchestratorInterface::class, 'getType');
    $this->assertInterfaceHasMethod(OrchestratorInterface::class, 'orchestrate', ['request']);
    $this->assertInterfaceMethodCount(OrchestratorInterface::class, 2);
  }

}
