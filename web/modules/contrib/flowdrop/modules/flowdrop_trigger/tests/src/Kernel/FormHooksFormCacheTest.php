<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_trigger\Kernel;

use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_trigger\Hook\FormHooks;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that a form carrying the FlowDrop handlers survives the form cache.
 *
 * An AJAX form is stored in the form cache between requests, handlers
 * included, so the handlers attached by FormHooks must serialize and come
 * back callable.
 *
 * @group flowdrop
 * @group flowdrop_trigger
 */
#[Group('flowdrop')]
#[Group('flowdrop_trigger')]
class FormHooksFormCacheTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    "system",
    "user",
    "field",
    "options",
    "flowdrop",
    "flowdrop_node_category",
    "flowdrop_node_type",
    "flowdrop_orchestration",
    "flowdrop_workflow",
    "flowdrop_runtime",
    "flowdrop_pipeline",
    "flowdrop_trigger",
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(["flowdrop_trigger"]);
    $this->installEntitySchema("user");
    $this->config("flowdrop_trigger.settings.form")->set("enabled", TRUE)->save();
  }

  /**
   * The handlers round-trip through the form cache and stay callable.
   */
  public function testHandlersSurviveTheFormCache(): void {
    $state = new FormState();
    $state->setFormObject(new TestContactForm());
    $state->setRequestMethod("POST");
    $state->setCached();

    $form = ["#submit" => [], "#validate" => []];
    $hooks = $this->container->get(FormHooks::class);
    $this->assertInstanceOf(FormHooks::class, $hooks);
    $hooks->formAlter($form, $state, "test_contact_form");
    $this->assertNotEmpty($form["#submit"]);
    $this->assertNotEmpty($form["#validate"]);

    // form_cache is a private service; the form builder fronts it.
    $cache = $this->container->get("form_builder");
    $this->assertInstanceOf(FormBuilderInterface::class, $cache);
    $cache->setCache("form-flowdrop-cache-test", $form, $state);

    $restoredState = new FormState();
    $restored = $cache->getCache("form-flowdrop-cache-test", $restoredState);
    $this->assertIsArray($restored);

    $resolver = $this->container->get("callable_resolver");
    foreach (["#submit", "#validate"] as $key) {
      $handlers = $restored[$key] ?? NULL;
      $this->assertIsArray($handlers);
      $this->assertCount(1, $handlers);
      $this->assertIsString($handlers[0]);
      $this->assertIsCallable($resolver->getCallableFromDefinition($handlers[0]));
    }
  }

}
