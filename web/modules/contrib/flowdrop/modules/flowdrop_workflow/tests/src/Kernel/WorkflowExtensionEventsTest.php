<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Kernel;

use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;
use Drupal\flowdrop_workflow\Controller\Api\WorkflowsController;
use Drupal\flowdrop_workflow\Entity\FlowDropWorkflow;
use Drupal\flowdrop_workflow\Event\WorkflowPayloadEvent;
use Drupal\flowdrop_workflow\Event\WorkflowSaveRequestEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pins the seams other modules extend the workflow payload and save through.
 *
 * The workflow module dispatches WorkflowPayloadEvent when it builds a payload
 * and WorkflowSaveRequestEvent before it saves one. flowdrop_playground uses
 * them for its `playground` key; without a subscriber the key is absent and a
 * request carrying it is ignored.
 *
 * @group flowdrop_workflow
 */
#[Group('flowdrop_workflow')]
#[RunTestsInSeparateProcesses]
#[CoversClass(WorkflowPayloadEvent::class)]
#[CoversClass(WorkflowSaveRequestEvent::class)]
#[CoversClass(WorkflowsController::class)]
class WorkflowExtensionEventsTest extends EntityKernelTestBase {

  use FlowDropKernelTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'entity_test',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_node_processor',
    'flowdrop_workflow',
    'flowdrop',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system']);
    $this->installEntitySchema('flowdrop_node_category');
    $this->installEntitySchema('flowdrop_node_type');
    $this->installEntitySchema('flowdrop_workflow');
    $this->config('system.logging')->set('error_level', 'hide')->save();
    FlowDropWorkflow::create(['id' => 'wf_ext', 'label' => 'Ext'])->save();
  }

  /**
   * Without a subscriber the key is absent and the request key ignored.
   */
  public function testNoPlaygroundKeyWithoutTheModule(): void {
    $read = $this->data(WorkflowsController::create($this->container)->getWorkflow(Request::create('/'), 'wf_ext'));
    $this->assertArrayNotHasKey('playground', $read);

    $response = $this->put(['name' => 'Ext', 'playground' => ['chat' => ['message' => 'x']]]);

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
    $this->assertArrayNotHasKey('playground', $this->data($response));
    $this->assertSame([], $this->stored()->getThirdPartySettings('flowdrop_playground'));
  }

  /**
   * Subscribers add keys, but never replace one the payload already has.
   */
  public function testPayloadEventAddsKeysAndCoreWins(): void {
    $this->container->get('event_dispatcher')->addListener(WorkflowPayloadEvent::class, static function (WorkflowPayloadEvent $event): void {
      $event->add('extra', ['for' => $event->workflow->id()]);
      $event->add('id', 'hijacked');
    });

    $read = $this->data(WorkflowsController::create($this->container)->getWorkflow(Request::create('/'), 'wf_ext'));

    $this->assertSame(['for' => 'wf_ext'], $read['extra']);
    $this->assertSame('wf_ext', $read['id']);
  }

  /**
   * A subscriber may mutate the workflow before the save, or refuse the save.
   */
  public function testSaveRequestEventAppliesOrRefuses(): void {
    $this->container->get('event_dispatcher')->addListener(WorkflowSaveRequestEvent::class, static function (WorkflowSaveRequestEvent $event): void {
      if (($event->request['ext'] ?? NULL) === 'refuse') {
        $event->addProblem('ext_refused', 'No.', 'ext');
        return;
      }
      if (isset($event->request['ext'])) {
        $event->workflow->setDescription('From the subscriber');
      }
    });

    $response = $this->put(['name' => 'Ext', 'ext' => 'refuse']);
    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
    $body = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($body);
    $this->assertSame([['code' => 'ext_refused', 'message' => 'No.', 'locator' => 'ext']], $body['details']);
    $this->assertSame('', $this->stored()->getDescription());

    $this->assertSame(Response::HTTP_OK, $this->put(['name' => 'Ext', 'ext' => 'apply'])->getStatusCode());
    $this->assertSame('From the subscriber', $this->stored()->getDescription());
  }

  /**
   * The stored workflow.
   */
  private function stored(): FlowDropWorkflow {
    $workflow = FlowDropWorkflow::load('wf_ext');
    $this->assertInstanceOf(FlowDropWorkflow::class, $workflow);
    return $workflow;
  }

  /**
   * Updates the workflow through the API.
   *
   * @param array<string, mixed> $body
   *   The request body.
   */
  private function put(array $body): JsonResponse {
    $request = Request::create('/', 'PUT', [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode($body));
    return WorkflowsController::create($this->container)->updateWorkflow($request, 'wf_ext');
  }

  /**
   * The `data` of a success response.
   *
   * @return array<string, mixed>
   *   The data.
   */
  private function data(JsonResponse $response): array {
    $body = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($body);
    $this->assertTrue($body['success'] ?? FALSE, (string) $response->getContent());
    $this->assertIsArray($body['data']);
    /** @var array<string, mixed> $data */
    $data = $body['data'];
    return $data;
  }

}
