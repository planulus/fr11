<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Functional;

use Behat\Mink\Driver\BrowserKitDriver;
use Drupal\Tests\BrowserTestBase;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * POST /api/flowdrop/pipeline/{id}/rerun: the JSON door of the Re-run form.
 */
#[Group('flowdrop_pipeline')]
#[RunTestsInSeparateProcesses]
class PipelineRerunApiTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_workflow', 'flowdrop_pipeline'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Creates a pipeline in the given status; returns its id.
   */
  private function pipeline(string $status): string {
    $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow')->create([
      'id' => 'rerun_api_wf',
      'label' => 'Rerun API',
      'nodes' => [
        [
          'id' => 'only_node',
          'type' => 'universalNode',
          'position' => ['x' => 0, 'y' => 0],
          'data' => [
            'label' => 'Only Node',
            'metadata' => ['node_type_id' => 'process', 'name' => 'Process', 'inputs' => [], 'outputs' => []],
          ],
        ],
      ],
      'edges' => [],
    ])->save();
    $pipeline = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline')->create([
      'label' => 'Source',
      'bundle' => 'default',
      'status' => $status,
      'workflow_id' => ['target_id' => 'rerun_api_wf'],
    ]);
    $pipeline->save();
    return (string) $pipeline->id();
  }

  /**
   * Posts to the re-run route as the logged-in user.
   *
   * @return array{0: int, 1: array<string, mixed>}
   *   The status code and the decoded body.
   */
  private function post(string $id): array {
    $this->drupalGet('session/token');
    $token = $this->getSession()->getPage()->getContent();
    $driver = $this->getSession()->getDriver();
    $this->assertInstanceOf(BrowserKitDriver::class, $driver);
    $driver->getClient()->request('POST', $this->buildUrl('/api/flowdrop/pipeline/' . $id . '/rerun'), [], [], [
      'HTTP_X-CSRF-Token' => $token,
      'CONTENT_TYPE' => 'application/json',
    ], '{}');
    $decoded = json_decode($this->getSession()->getPage()->getContent(), TRUE);
    $body = [];
    foreach (is_array($decoded) ? $decoded : [] as $key => $value) {
      $body[(string) $key] = $value;
    }
    return [$this->getSession()->getStatusCode(), $body];
  }

  /**
   * A finished run is re-run: 202, a new pipeline, queued.
   */
  public function testRerunHappyPath(): void {
    $source = $this->pipeline(PipelineStatus::Completed->value);
    $this->drupalLogin($this->drupalCreateUser(['edit any flowdrop_pipeline']));

    [$status, $body] = $this->post($source);

    $this->assertSame(202, $status, json_encode($body) ?: '');
    $this->assertTrue($body['success']);
    $data = $body['data'] ?? NULL;
    $this->assertIsArray($data);
    $this->assertSame(['pipeline_id', 'status'], array_keys($data));
    $this->assertNotSame($source, $data['pipeline_id']);
    $newId = $data['pipeline_id'];
    $this->assertIsString($newId);
    $new = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline')->load($newId);
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $new);
    $this->assertSame((int) $source, $new->getExecutionContext()['rerun_of']);
    $this->assertSame(1, $this->container->get('queue')->get('flowdrop_runtime_pipeline_execution')->numberOfItems());
  }

  /**
   * A run that is still active is refused with 409.
   */
  public function testActiveRunConflicts(): void {
    $source = $this->pipeline(PipelineStatus::Running->value);
    $this->drupalLogin($this->drupalCreateUser(['edit any flowdrop_pipeline']));
    [$status] = $this->post($source);
    $this->assertSame(409, $status);
  }

  /**
   * Without the permission the route is closed.
   */
  public function testAccessDenied(): void {
    $source = $this->pipeline(PipelineStatus::Completed->value);
    $this->drupalLogin($this->drupalCreateUser(['view any flowdrop_pipeline']));
    [$status] = $this->post($source);
    $this->assertSame(403, $status);
  }

  /**
   * An unknown id is a 404 for a user who may re-run.
   */
  public function testUnknownId(): void {
    $this->drupalLogin($this->drupalCreateUser(['edit any flowdrop_pipeline']));
    [$status, $body] = $this->post('999999');
    $this->assertSame(404, $status);
    $this->assertSame('NOT_FOUND', $body['error_code']);
  }

}
