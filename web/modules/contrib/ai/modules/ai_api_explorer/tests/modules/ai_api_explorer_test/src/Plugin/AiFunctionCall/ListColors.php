<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer_test\Plugin\AiFunctionCall;

use Drupal\ai\Attribute\FunctionCall;
use Drupal\ai\Base\FunctionCallBase;
use Drupal\ai\Service\FunctionCalling\ExecutableFunctionCallInterface;

/**
 * A tool that only reads, for the tests of the Tools explorer.
 */
#[FunctionCall(
  id: 'ai_api_explorer_test:list_colors',
  function_name: 'ai_api_explorer_test_list_colors',
  name: 'List test colors',
  description: 'Lists a few colors as YAML.',
  group: 'information_tools',
  context_definitions: [],
)]
class ListColors extends FunctionCallBase implements ExecutableFunctionCallInterface {

  /**
   * {@inheritdoc}
   */
  public function execute(?object $object = NULL) {
    $this->setOutput(implode("\n", [
      'red:',
      '  label: Red',
      '  warm: true',
      'orange:',
      '  label: Orange',
      '  warm: true',
      'blue:',
      '  label: Blue',
      '  warm: false',
    ]));
  }

}
