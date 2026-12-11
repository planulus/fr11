<?php

namespace Drupal\Tests\ai_integration_eca_agents\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\DataProvider;
use Drupal\ai_integration_eca_agents\Services\EcaRepository\EcaRepositoryInterface;

/**
 * Tests various input data for generating ECA models.
 *
 * @group ai_integration_eca_agents
 */
#[Group('ai_integration_eca_agents')]
#[RunTestsInSeparateProcesses]
class EcaRepositoryTest extends AiEcaAgentsKernelTestBase {

  /**
   * The ECA repository.
   *
   * @var \Drupal\ai_integration_eca_agents\Services\EcaRepository\EcaRepositoryInterface|null
   */
  protected ?EcaRepositoryInterface $ecaRepository;

  /**
   * Build an ECA-model with the provided data.
   *
   * @dataProvider payloadProvider
   */
  #[DataProvider('payloadProvider')]
  public function testBuildModel(array $data, array $assertions, ?string $id = NULL, ?string $errorMessage = NULL): void {
    if (!empty($errorMessage)) {
      $this->expectExceptionMessage($errorMessage);
    }

    $eca = $this->ecaRepository->build($data, TRUE, $id);

    foreach ($assertions as $property => $expected) {
      switch (TRUE) {
        case is_int($expected):
          $this->assertCount($expected, $eca->get($property));
          break;

        case is_string($expected):
          $thirdParty = FALSE;
          if (str_starts_with($property, 'third-party:')) {
            $property = substr($property, 12);
            $thirdParty = TRUE;
          }
          if ($thirdParty) {
            $this->assertEquals($expected, $eca->getThirdPartySetting('modeler_api', $property));
          }
          else {
            $this->assertEquals($expected, $eca->get($property));
          }
          break;
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->ecaRepository = \Drupal::service('ai_integration_eca_agents.services.eca_repository');
  }

}
