<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Kernel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\PromptTemplate;
use Twig\Error\SyntaxError;

/**
 * Tests the Prompt Template processor's Twig rendering and dynamic ports.
 *
 * Uses a Kernel test (not a plain unit test) because the processor renders
 * through the real `twig` service — the behaviour under test is the merge of
 * the `variables` bag and named dynamic input ports into the Twig context.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[RunTestsInSeparateProcesses]
#[CoversClass(PromptTemplate::class)]
class PromptTemplateTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'flowdrop', 'flowdrop_node_processor'];

  /**
   * Builds a PromptTemplate processor backed by the real Twig environment.
   */
  private function createProcessor(): PromptTemplate {
    return PromptTemplate::create(
      $this->container,
      [],
      'prompt_template',
      ['id' => 'prompt_template'],
    );
  }

  /**
   * A declared port value is exposed as a top-level Twig variable.
   */
  public function testNamedPortRendersAsTopLevelVariable(): void {
    $processor = $this->createProcessor();

    $result = $processor->process(new ParameterBag([
      'template' => 'Hello {{ name }}!',
      'dynamicInputs' => [
        ['name' => 'name', 'label' => 'Name', 'dataType' => 'string'],
      ],
      'name' => 'Alice',
    ]));

    $this->assertSame('Hello Alice!', $result['prompt']);
  }

  /**
   * A named port wins over a same-key entry in the variables bag.
   */
  public function testNamedPortOverridesBagEntry(): void {
    $processor = $this->createProcessor();

    $result = $processor->process(new ParameterBag([
      'template' => '{{ name }}',
      'variables' => ['name' => 'FromBag'],
      'dynamicInputs' => [
        ['name' => 'name', 'label' => 'Name', 'dataType' => 'string'],
      ],
      'name' => 'FromPort',
    ]));

    $this->assertSame('FromPort', $result['prompt']);
  }

  /**
   * An unconnected declared port must not clobber a bag key of the same name.
   */
  public function testUnconnectedPortDoesNotClobberBag(): void {
    $processor = $this->createProcessor();

    $result = $processor->process(new ParameterBag([
      'template' => '{{ name }}',
      'variables' => ['name' => 'FromBag'],
      'dynamicInputs' => [
        // Declared but not connected: no top-level "name" value supplied.
        ['name' => 'name', 'label' => 'Name', 'dataType' => 'string'],
      ],
    ]));

    $this->assertSame('FromBag', $result['prompt']);
  }

  /**
   * The whole variables bag stays reachable as {{ variables.x }} (BC).
   */
  public function testVariablesBagRemainsAddressable(): void {
    $processor = $this->createProcessor();

    $result = $processor->process(new ParameterBag([
      'template' => '{{ variables.city }}',
      'variables' => ['city' => 'Berlin'],
    ]));

    $this->assertSame('Berlin', $result['prompt']);
  }

  /**
   * The bag-only path (no dynamic ports) behaves exactly as before.
   */
  public function testBagOnlyPathUnchanged(): void {
    $processor = $this->createProcessor();

    $result = $processor->process(new ParameterBag([
      'template' => '{{ greeting }}, {{ subject }}',
      'variables' => ['greeting' => 'Hi', 'subject' => 'there'],
    ]));

    $this->assertSame('Hi, there', $result['prompt']);
  }

  /**
   * A reserved dynamic port name is rejected (delegated to DynamicPortTrait).
   */
  public function testReservedPortNameRejected(): void {
    $processor = $this->createProcessor();

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('reserved');
    $processor->process(new ParameterBag([
      'template' => 'x',
      'dynamicInputs' => [
        ['name' => 'trigger', 'label' => 'Trigger', 'dataType' => 'string'],
      ],
    ]));
  }

  /**
   * A broken template fails the node as a wrapped \RuntimeException.
   *
   * Rendering is guarded: any Twig error (SyntaxError included) is caught
   * and re-wrapped as a \RuntimeException chaining the original, so the
   * runtime routes the failure to the error Output like every other
   * processor.
   *
   * Covers spec-registry: LANG-26 (Twig errors are re-wrapped as
   * RuntimeException and fail the node) and spec-registry: LANG-29 (uniform
   * expression error policy).
   */
  public function testBrokenTemplateFailsTheNodeAsRuntimeException(): void {
    $processor = $this->createProcessor();

    try {
      $processor->process(new ParameterBag([
        'template' => 'Hello {{ broken',
      ]));
      $this->fail('A RuntimeException was expected from the broken template.');
    }
    catch (\RuntimeException $e) {
      $this->assertStringContainsString('Template error in Prompt Template', $e->getMessage());
      $this->assertInstanceOf(SyntaxError::class, $e->getPrevious());
    }
  }

  /**
   * The parameter schema exposes template, variables and dynamicInputs.
   */
  public function testParameterSchemaExposesDynamicInputs(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getParameterSchema();

    $properties = $schema['properties'];
    $this->assertArrayHasKey('template', $properties);
    $this->assertArrayHasKey('variables', $properties);
    $this->assertArrayHasKey('dynamicInputs', $properties);
    // Prompt template has fixed outputs — no dynamic output ports.
    $this->assertArrayNotHasKey('dynamicOutputs', $properties);
  }

}
