<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop\DTO\Tool\ToolBindingInterface;
use Drupal\flowdrop\DTO\Tool\ToolCollection;
use Drupal\flowdrop\DTO\Tool\ToolResult;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\ToolCaller;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Tests the ToolCaller reference processor.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(ToolCaller::class)]
class ToolCallerTest extends UnitTestCase {

  use FlowDropArrayAssertionsTrait;

  use ProphecyTrait;

  /**
   * Builds a ToolCaller with one wired tool.
   *
   * @param \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop\DTO\Tool\ToolBindingInterface> $binding
   *   The (unrevealed) tool binding prophecy, so callers can add expectations.
   */
  private function caller($binding): ToolCaller {
    $binding->getName()->willReturn("web_search");
    $binding->toDefinition()->willReturn([
      "name" => "web_search",
      "description" => "Search the web",
      "input_schema" => ["type" => "object"],
    ]);
    $caller = new ToolCaller([], "tool_caller", []);
    $caller->setTools(new ToolCollection([$binding->reveal()]));
    return $caller;
  }

  /**
   * With no tool requested, the processor lists available tools.
   */
  public function testListsAvailableToolsWhenNoneRequested(): void {
    $binding = $this->prophesize(ToolBindingInterface::class);
    $binding->invoke(Argument::any())->shouldNotBeCalled();
    $caller = $this->caller($binding);

    $output = $caller->process(new ParameterBag([]));

    $this->assertNull($output["called"]);
    $availableTools = $this->assertArrayPathList($output, "available_tools");
    $this->assertCount(1, $availableTools);
    $this->assertSame("web_search", $availableTools[0]["name"]);
  }

  /**
   * A known tool is invoked and its result returned.
   */
  public function testInvokesKnownTool(): void {
    $binding = $this->prophesize(ToolBindingInterface::class);
    $binding->invoke(["q" => "drupal"])
      ->willReturn(ToolResult::success(["hits" => 3]))
      ->shouldBeCalled();
    $caller = $this->caller($binding);

    $output = $caller->process(new ParameterBag([
      "tool_name" => "web_search",
      "arguments" => ["q" => "drupal"],
    ]));

    $this->assertSame("web_search", $output["called"]);
    $this->assertTrue($output["success"]);
    $this->assertSame(["hits" => 3], $output["result"]);
    $this->assertNull($output["error"]);
  }

  /**
   * An unknown tool name yields a recoverable error, not an invocation.
   */
  public function testUnknownToolReturnsError(): void {
    $binding = $this->prophesize(ToolBindingInterface::class);
    $binding->invoke(Argument::any())->shouldNotBeCalled();
    $caller = $this->caller($binding);

    $output = $caller->process(new ParameterBag(["tool_name" => "does_not_exist"]));

    $this->assertSame("does_not_exist", $output["called"]);
    $this->assertFalse($output["success"]);
    $error = $this->assertArrayPath($output, "error");
    $this->assertIsString($error);
    $this->assertStringContainsString("does_not_exist", $error);
  }

  /**
   * A failed tool result surfaces as an error, not an exception.
   */
  public function testFailedToolResultSurfacesError(): void {
    $binding = $this->prophesize(ToolBindingInterface::class);
    $binding->invoke(Argument::any())->willReturn(ToolResult::error("boom"));
    $caller = $this->caller($binding);

    $output = $caller->process(new ParameterBag(["tool_name" => "web_search"]));

    $this->assertFalse($output["success"]);
    $this->assertSame("boom", $output["error"]);
  }

}
