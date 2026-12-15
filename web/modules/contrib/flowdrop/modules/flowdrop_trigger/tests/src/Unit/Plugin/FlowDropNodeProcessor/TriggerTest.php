<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_trigger\Unit\Plugin\FlowDropNodeProcessor;

use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ConfigEditProviderInterface;
use Drupal\flowdrop_trigger\Plugin\FlowDropNodeProcessor\Trigger;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the unified Trigger processor's per-category output shaping.
 *
 * One plugin serves every event family, so the branch that matters is the
 * `event_type` prefix test in process(): it decides which convenience outputs
 * a run delivers. A regression there silently changes what every downstream
 * node of every trigger receives.
 *
 * @group flowdrop_trigger
 */
#[Group('flowdrop_trigger')]
#[CoversClass(Trigger::class)]
class TriggerTest extends UnitTestCase {

  /**
   * Runs the processor on an event delivered on its `event` input.
   *
   * @param array<string, mixed> $payload
   *   The event payload the firing delivers.
   *
   * @return array<string, mixed>
   *   The processor's outputs.
   */
  private function fire(array $payload): array {
    return (new Trigger([], 'trigger', []))->process(new ParameterBag(['event' => $payload]));
  }

  /**
   * An entity event delivers the payload under `data` and its own fields.
   *
   * The category-specific ports stay absent rather than being emitted null —
   * an entity trigger must not dangle user/form/cron outputs — while the
   * payload's own fields each arrive on the port of the same name.
   */
  public function testEntityEventReturnsThePayloadAndItsFields(): void {
    $payload = [
      'event_type' => 'entity.update',
      'entity' => ['id' => 7],
      'original' => ['id' => 7, 'title' => 'old'],
      'ref' => ['entity_type' => 'node', 'id' => 7, 'revision_id' => 9, 'bundle' => 'article'],
      'changed_fields' => ['title'],
      'is_new' => FALSE,
      'actor' => ['uid' => 1],
    ];
    $outputs = $this->fire($payload);

    $this->assertSame([
      'data' => $payload,
      'entity' => ['id' => 7],
      'original' => ['id' => 7, 'title' => 'old'],
      'ref' => $payload['ref'],
      'changed_fields' => ['title'],
      'is_new' => FALSE,
      'actor' => ['uid' => 1],
    ], $outputs);
  }

  /**
   * An event that is not an object yields an empty data envelope.
   */
  public function testNonObjectEventYieldsAnEmptyDataEnvelope(): void {
    $trigger = new Trigger([], 'trigger', []);

    $this->assertSame(['data' => []], $trigger->process(new ParameterBag(['event' => 'not-an-object'])));
  }

  /**
   * A non-string event_type falls through to the default entity handling.
   */
  public function testNonStringEventTypeTakesTheDefaultBranch(): void {
    $payload = ['event_type' => ['user.login'], 'entity' => ['uid' => 3]];
    $outputs = $this->fire($payload);

    $this->assertSame(['data' => $payload, 'entity' => ['uid' => 3]], $outputs);
    $this->assertArrayNotHasKey('user', $outputs);
  }

  /**
   * A user event lifts the user entity out onto its own `user` port.
   *
   * When the entity payload is present, `data` becomes the user entity too —
   * the convenience port and the primary port agree.
   */
  public function testUserEventPromotesTheEntityToBothDataAndUser(): void {
    $user = ['uid' => 3, 'name' => 'ada'];
    $outputs = $this->fire([
      'event_type' => 'user.login',
      'entity' => $user,
    ]);

    $this->assertSame(['data' => $user, 'user' => $user, 'entity' => $user], $outputs);
  }

  /**
   * A declared user event payload: a reference, name and roles only.
   */
  public function testUserEventPayloadBuildsTheUserPort(): void {
    $payload = [
      'event_type' => 'user.login',
      'ref' => ['entity_type' => 'user', 'id' => 3, 'revision_id' => NULL, 'bundle' => 'user'],
      'name' => 'ada',
      'roles' => ['authenticated'],
      'is_active' => TRUE,
      'actor' => ['uid' => 3],
    ];
    $outputs = $this->fire($payload);

    $this->assertSame(
      ['uid' => 3, 'name' => 'ada', 'roles' => ['authenticated'], 'is_active' => TRUE],
      $outputs['user'] ?? NULL,
    );
    $this->assertSame($payload['ref'], $outputs['ref'] ?? NULL);
    $this->assertSame(['uid' => 3], $outputs['actor'] ?? NULL);
  }

  /**
   * A form event with a declared payload builds form_state.
   */
  public function testFormEventPayloadBuildsTheFormStatePort(): void {
    $outputs = $this->fire([
      'event_type' => 'form.submit',
      'form_id' => 'contact_form',
      'values' => ['subject' => 'hi'],
      'form_values' => ['subject' => 'hi'],
      'triggering_element' => 'op',
    ]);

    $this->assertNull($outputs['form'] ?? NULL);
    $this->assertSame(['subject' => 'hi'], $outputs['form_values'] ?? NULL);
    $this->assertSame(
      ['values' => ['subject' => 'hi'], 'triggering_element' => 'op'],
      $outputs['form_state'] ?? NULL,
    );
  }

  /**
   * A user event with no entity keeps the whole payload and a NULL user port.
   */
  public function testUserEventWithoutAnEntityFallsBackToTheWholePayload(): void {
    $payload = ['event_type' => 'user.logout'];
    $outputs = $this->fire($payload);

    $this->assertSame(['data' => $payload, 'user' => NULL], $outputs);
  }

  /**
   * A scalar `entity` is not a user entity and takes the fallback branch.
   */
  public function testUserEventWithScalarEntityFallsBack(): void {
    $payload = ['event_type' => 'user.login', 'entity' => 'ada'];
    $outputs = $this->fire($payload);

    $this->assertSame(['data' => $payload, 'user' => 'ada', 'entity' => 'ada'], $outputs);
  }

  /**
   * A form event spreads the four form conveniences alongside `data`.
   */
  public function testFormEventSplitsOutTheFormConveniencePorts(): void {
    $payload = [
      'event_type' => 'form.submit',
      'form' => ['#id' => 'node-form'],
      'form_values' => ['title' => 'hi'],
      'form_id' => 'node_form',
      'form_state' => ['rebuild' => FALSE],
    ];
    $outputs = $this->fire($payload);

    $this->assertSame($payload, $outputs['data']);
    $this->assertSame(['#id' => 'node-form'], $outputs['form']);
    $this->assertSame(['title' => 'hi'], $outputs['form_values']);
    $this->assertSame('node_form', $outputs['form_id']);
    $this->assertSame(['rebuild' => FALSE], $outputs['form_state']);
  }

  /**
   * A form event missing every form key emits the ports as NULL, not absent.
   *
   * The port set is fixed per category, so a partially-populated form event
   * still delivers the same keys.
   */
  public function testFormEventEmitsNullPortsWhenTheKeysAreAbsent(): void {
    $outputs = $this->fire(['event_type' => 'form.validate']);

    $this->assertSame(
      ['data', 'form', 'form_values', 'form_id', 'form_state'],
      array_keys($outputs),
    );
    $this->assertNull($outputs['form']);
    $this->assertNull($outputs['form_values']);
    $this->assertNull($outputs['form_id']);
    $this->assertNull($outputs['form_state']);
  }

  /**
   * A cron event assembles the four cron fields from the payload.
   */
  public function testCronEventCarriesTheSuppliedCronFields(): void {
    $payload = [
      'event_type' => 'cron.run',
      'timestamp' => 1234,
      'last_run' => 1000,
      'cron_key' => 'abc',
      'operation' => 'cron_scheduled',
    ];
    $outputs = $this->fire($payload);

    $this->assertSame($payload, $outputs['data']);
    $this->assertSame([
      'timestamp' => 1234,
      'last_run' => 1000,
      'cron_key' => 'abc',
      'operation' => 'cron_scheduled',
    ], $outputs['cron']);
  }

  /**
   * A cron event with no fields defaults the operation and stamps a time.
   */
  public function testCronEventDefaultsTheOperationAndTimestamp(): void {
    $before = time();
    $outputs = $this->fire(['event_type' => 'cron.run']);

    $this->assertIsArray($outputs['cron']);
    $this->assertSame('cron_run', $outputs['cron']['operation']);
    $this->assertNull($outputs['cron']['last_run']);
    $this->assertNull($outputs['cron']['cron_key']);
    $this->assertIsInt($outputs['cron']['timestamp']);
    $this->assertGreaterThanOrEqual($before, $outputs['cron']['timestamp']);
  }

  /**
   * The parameter schema adds the hidden, enum-pinned start variant.
   *
   * Triggers are always start nodes; the variant is a fixed marker the editor
   * reads, not an author-editable field.
   */
  public function testParameterSchemaPinsTheStartVariant(): void {
    $schema = (new Trigger([], 'trigger', []))->getParameterSchema();

    $this->assertSame('object', $schema['type'] ?? NULL);
    $this->assertIsArray($schema['properties']);
    $this->assertSame([
      'type' => 'string',
      'title' => 'Variant',
      'description' => 'Terminal node variant (start for triggers)',
      'enum' => ['start'],
      'default' => 'start',
      'format' => 'hidden',
    ], $schema['properties']['variant']);
  }

  /**
   * Only the `data` port ships exposed by default.
   *
   * Every category-specific port carries a value for its own event family
   * only, so a cron trigger would otherwise dangle five permanently-null
   * form/user ports on the canvas.
   *
   * Covers spec-registry: EXPO-5 (the exposure split).
   */
  public function testOnlyTheDataPortShipsExposedByDefault(): void {
    $schema = (new Trigger([], 'trigger', []))->getOutputSchema();

    $this->assertArrayHasKey('properties', $schema);
    $properties = $schema['properties'];
    $this->assertIsArray($properties);
    $hidden = [
      'user', 'form', 'form_values', 'form_id', 'form_state',
      'entity', 'original', 'ref', 'changed_fields', 'is_new', 'actor', 'cron',
    ];
    $this->assertSame(['data', ...$hidden], array_keys($properties));

    $this->assertIsArray($properties['data']);
    $this->assertArrayNotHasKey('x-exposed-by-default', $properties['data']);

    foreach ($hidden as $name) {
      $this->assertIsArray($properties[$name]);
      $this->assertArrayHasKey('x-exposed-by-default', $properties[$name]);
      $this->assertFalse(
        $properties[$name]['x-exposed-by-default'],
        sprintf('Port %s must ship unexposed.', $name),
      );
    }
  }

  /**
   * Every runtime output key the processor can emit is a declared port.
   *
   * An undeclared key is stripped at the production point, so a mismatch
   * here means a convenience output silently never arrives.
   */
  public function testEveryEmittedKeyIsDeclaredInTheOutputSchema(): void {
    $schema = (new Trigger([], 'trigger', []))->getOutputSchema();
    $this->assertArrayHasKey('properties', $schema);
    $this->assertIsArray($schema['properties']);
    $declared = array_keys($schema['properties']);

    $emitted = [];
    foreach (['entity.insert', 'user.login', 'form.submit', 'cron.run'] as $eventType) {
      $emitted = array_merge(
        $emitted,
        array_keys($this->fire(['event_type' => $eventType])),
      );
    }

    $this->assertSame([], array_diff(array_unique($emitted), $declared));
  }

  /**
   * The config-edit descriptor drives the editor's trigger panel.
   *
   * The dynamic schema URL must carry event_type plus the workflow/node pair:
   * event_type shapes which condition fields appear, and the pair lets the
   * endpoint seed the author's current values as defaults.
   */
  public function testConfigEditExposesTheDynamicSchemaAndAdminForm(): void {
    $trigger = new Trigger([], 'trigger', []);
    $this->assertInstanceOf(ConfigEditProviderInterface::class, $trigger);

    $configEdit = $trigger->getConfigEdit();

    $dynamic = $configEdit->dynamicSchema;
    $this->assertNotNull($dynamic);
    $this->assertSame(
      '/triggers/schema?event_type={event_type}&workflow={workflowId}&node={nodeId}',
      $dynamic->url,
    );
    $this->assertSame('GET', $dynamic->method);
    $this->assertFalse($dynamic->cacheSchema);
    $this->assertSame([
      'event_type' => 'config.event_type',
      'workflowId' => 'workflowId',
      'nodeId' => 'id',
    ], $dynamic->parameterMapping);

    $link = $configEdit->externalEditLink;
    $this->assertNotNull($link);
    $this->assertSame(
      '/admin/flowdrop/triggers/configure?workflow={workflowId}&node={nodeId}',
      $link->url,
    );
    $this->assertTrue($link->openInNewTab);

    $api = $configEdit->api;
    $this->assertNotNull($api);
    $this->assertSame('/api/flowdrop/triggers', $api->create);
    $this->assertSame('/api/flowdrop/triggers/{trigger_config_id}', $api->read);
    $this->assertSame('/api/flowdrop/triggers/{trigger_config_id}', $api->update);
    $this->assertSame('/api/flowdrop/triggers/{trigger_config_id}', $api->delete);
    $this->assertSame(
      ['eventTypes' => '/api/flowdrop/triggers/event-types'],
      $api->custom,
    );

    $this->assertTrue($configEdit->preferDynamicSchema);
    $this->assertTrue($configEdit->showRefreshButton);
  }

}
