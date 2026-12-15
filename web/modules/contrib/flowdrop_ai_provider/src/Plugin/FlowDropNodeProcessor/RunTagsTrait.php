<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor;

use Drupal\flowdrop\DTO\ExecutionContextDTO;

/**
 * Tags the AI provider calls of a node with the FlowDrop run it belongs to.
 *
 * For node processors that implement ExecutionContextAwareInterface: the
 * runtime injects the execution context before process(), and runTags()
 * turns it into the tags passed as the third argument of a provider call.
 * Loggers and event subscribers read them to attribute the call to a run.
 *
 * @see \Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ExecutionContextAwareInterface
 */
trait RunTagsTrait {

  /**
   * The execution context of the current node run, if the runtime set one.
   */
  protected ?ExecutionContextDTO $executionContext = NULL;

  /**
   * {@inheritdoc}
   */
  public function setExecutionContext(ExecutionContextDTO $context): void {
    $this->executionContext = $context;
  }

  /**
   * Builds the tags that identify the current node run.
   *
   * @return string[]
   *   The tag "flowdrop", followed by "flowdrop_workflow:<id>",
   *   "flowdrop_execution:<id>" and "flowdrop_node:<id>" for each id the
   *   execution context holds. Only "flowdrop" without a context.
   */
  protected function runTags(): array {
    $tags = ['flowdrop'];
    if ($this->executionContext === NULL) {
      return $tags;
    }
    $ids = [
      'flowdrop_workflow' => $this->executionContext->getWorkflowId(),
      'flowdrop_execution' => $this->executionContext->getExecutionId(),
      'flowdrop_node' => $this->executionContext->getNodeId(),
    ];
    foreach ($ids as $prefix => $id) {
      if ($id !== '') {
        $tags[] = $prefix . ':' . $id;
      }
    }
    return $tags;
  }

}
