<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_trigger\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_trigger\EventPayloadSchemaInterface;
use Drupal\flowdrop_trigger\FlowDropEventTypeInterface;
use Drupal\flowdrop_trigger\Hook\FormHooks;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The event type plugin is the payload boundary: plain data, declared shape.
 *
 * What an event type plugin returns is stored with the run as JSON and is
 * what the trigger's `event` input receives, so for every event family it
 * must come back from a JSON round trip unchanged and match the schema the
 * plugin declares.
 *
 * Covers spec-registry: SCH-47 (the event input's payload)
 *
 * @group flowdrop_trigger
 */
#[Group('flowdrop_trigger')]
#[RunTestsInSeparateProcesses]
class TriggerPayloadBoundaryTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_orchestration',
    'flowdrop_workflow',
    'flowdrop_job',
    'flowdrop_pipeline',
    'flowdrop_runtime',
    'flowdrop_trigger',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('system', ['sequences']);
  }

  /**
   * An event type plugin.
   */
  private function plugin(string $eventType): FlowDropEventTypeInterface {
    $plugin = $this->container->get('plugin.manager.flowdrop_event_type')->createInstance($eventType);
    $this->assertInstanceOf(FlowDropEventTypeInterface::class, $plugin);
    return $plugin;
  }

  /**
   * A saved user.
   */
  private function user(): UserInterface {
    $user = User::create(['name' => 'ada', 'mail' => 'ada@example.com', 'pass' => 'x', 'status' => 1]);
    $user->save();
    return $user;
  }

  /**
   * Asserts a payload is plain data that matches its plugin's schema.
   *
   * @param \Drupal\flowdrop_trigger\FlowDropEventTypeInterface $plugin
   *   The event type plugin.
   * @param array<string, mixed> $payload
   *   The payload.
   */
  private function assertPlainAndDeclared(FlowDropEventTypeInterface $plugin, array $payload): void {
    $encoded = json_encode($payload);
    $this->assertIsString($encoded);
    $this->assertSame($payload, json_decode($encoded, TRUE), $plugin->getEventId() . ': the payload must survive a JSON round trip unchanged.');

    $this->assertInstanceOf(EventPayloadSchemaInterface::class, $plugin);
    $schema = $plugin->getPayloadSchema();
    $this->assertSame('object', $schema['type'] ?? NULL);
    $properties = $schema['properties'] ?? [];
    $this->assertIsArray($properties);
    foreach ($properties as $name => $property) {
      if (!array_key_exists($name, $payload)) {
        continue;
      }
      $this->assertIsArray($property);
      $types = array_map(static fn(mixed $type): string => is_string($type) ? $type : '', (array) ($property['type'] ?? []));
      $this->assertTrue(
        self::matchesAnyType($payload[$name], $types),
        sprintf('%s: "%s" is %s, the schema says %s.', $plugin->getEventId(), $name, get_debug_type($payload[$name]), implode('|', $types)),
      );
    }
  }

  /**
   * Whether a decoded JSON value matches one of the JSON Schema types.
   *
   * @param mixed $value
   *   The value.
   * @param array<mixed> $types
   *   The type names.
   */
  private static function matchesAnyType(mixed $value, array $types): bool {
    foreach ($types as $type) {
      $matches = match ($type) {
        'object' => is_array($value) && ($value === [] || !array_is_list($value)),
        'array' => is_array($value) && array_is_list($value),
        'string' => is_string($value),
        'integer' => is_int($value),
        'number' => is_int($value) || is_float($value),
        'boolean' => is_bool($value),
        'null' => $value === NULL,
        default => FALSE,
      };
      if ($matches) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Entity events: plain, declared, with a reference and the changed fields.
   */
  public function testEntityPayloads(): void {
    $user = $this->user();
    $serializer = $this->container->get('flowdrop.entity_serializer');
    $entityData = $serializer->serialize($user);
    $originalData = $entityData;
    $this->assertIsArray($originalData['fields'] ?? NULL);
    $originalData['fields']['name'] = [['value' => 'ada.old']];

    foreach (['entity.insert', 'entity.update', 'entity.delete', 'entity.presave'] as $eventType) {
      $plugin = $this->plugin($eventType);
      $payload = $plugin->extractTriggerData($user, NULL, [
        'entity_data' => $entityData,
        'original_data' => $eventType === 'entity.insert' ? NULL : $originalData,
        'actor_uid' => 1,
      ]);
      $this->assertPlainAndDeclared($plugin, $payload);
      $this->assertSame(['entity_type' => 'user', 'id' => $user->id(), 'revision_id' => NULL, 'bundle' => 'user'], $payload['ref'] ?? NULL);
      $this->assertSame(['uid' => 1], $payload['actor'] ?? NULL);
    }

    $update = $this->plugin('entity.update')->extractTriggerData($user, NULL, [
      'entity_data' => $entityData,
      'original_data' => $originalData,
    ]);
    $this->assertSame(['name'], $update['changed_fields'] ?? NULL);
  }

  /**
   * The serialized fields of a user.
   */
  public function testSerializedUserFields(): void {
    $data = $this->container->get('flowdrop.entity_serializer')->serialize($this->user());
    $fields = $data['fields'] ?? NULL;
    $this->assertIsArray($fields);
    $this->assertArrayHasKey('name', $fields);
    $this->assertArrayNotHasKey('pass', $fields);
  }

  /**
   * User events: a reference, name and roles.
   */
  public function testUserPayloads(): void {
    $user = $this->user();
    foreach (['user.login', 'user.logout'] as $eventType) {
      $plugin = $this->plugin($eventType);
      $payload = $plugin->extractTriggerData($user, NULL, ['actor_uid' => (int) $user->id()]);
      $this->assertPlainAndDeclared($plugin, $payload);
      $this->assertSame('ada', $payload['name'] ?? NULL);
      $this->assertArrayNotHasKey('email', $payload);
    }
  }

  /**
   * Form events: values, the submitting element and the actor.
   */
  public function testFormPayloads(): void {
    $user = $this->user();
    $this->container->get('current_user')->setAccount($user);

    $formState = new FormState();
    $formState->setValues(['subject' => 'Hello', 'form_token' => 'abc123', 'op' => 'Send']);
    $formState->setUserInput(['subject' => 'Hello', 'form_token' => 'abc123']);
    $formState->setTriggeringElement(['#name' => 'op', '#type' => 'submit']);
    $formState->setFormObject($this->container->get('class_resolver')->getInstanceFromDefinition(TestContactForm::class));
    $form = ['form_token' => ['#value' => 'abc123'], 'subject' => ['#type' => 'textfield']];

    $hooks = $this->container->get('class_resolver')->getInstanceFromDefinition(FormHooks::class);
    $build = new \ReflectionMethod($hooks, 'buildFormContext');
    $rawContext = $build->invoke($hooks, $form, $formState, 'test_contact_form');
    $this->assertIsArray($rawContext);
    $context = [];
    foreach ($rawContext as $key => $value) {
      $context[(string) $key] = $value;
    }

    foreach (['form.submit', 'form.validate'] as $eventType) {
      $plugin = $this->plugin($eventType);
      $payload = $plugin->extractTriggerData(NULL, NULL, $context);
      $this->assertPlainAndDeclared($plugin, $payload);
      $this->assertArrayNotHasKey('form', $payload);
      $this->assertArrayNotHasKey('form_state', $payload);
      $this->assertArrayNotHasKey('user', $payload);
      $encoded = (string) json_encode($payload);
      $this->assertStringNotContainsString('user_input', $encoded);
      $this->assertStringNotContainsString('abc123', $encoded);
      $this->assertSame(['subject' => 'Hello'], $payload['values'] ?? NULL);
      $this->assertSame('op', $payload['triggering_element'] ?? NULL);
      $this->assertSame(['uid' => (int) $user->id()], $payload['actor'] ?? NULL);
    }
  }

  /**
   * Cron events: when it fired, plain and declared.
   */
  public function testCronPayload(): void {
    $plugin = $this->plugin('cron.run');
    $payload = $plugin->extractTriggerData(NULL, NULL, ['last_run' => 1000, 'actor_uid' => 0]);
    $this->assertPlainAndDeclared($plugin, $payload);
    $this->assertIsInt($payload['fired_at'] ?? NULL);
  }

}
