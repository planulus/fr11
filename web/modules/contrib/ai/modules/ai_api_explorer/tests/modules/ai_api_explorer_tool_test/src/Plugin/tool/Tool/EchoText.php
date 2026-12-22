<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer_tool_test\Plugin\tool\Tool;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;

/**
 * A Tool API tool that says back the text it gets.
 */
#[Tool(
  id: 'ai_api_explorer_echo_text',
  label: new TranslatableMarkup('Echo text'),
  description: new TranslatableMarkup('Says back the text it gets.'),
  operation: ToolOperation::Transform,
  input_definitions: [
    'text' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Text'),
      description: new TranslatableMarkup('The text to say back.'),
      required: TRUE,
    ),
  ],
)]
final class EchoText extends ToolBase {

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    return ExecutableResult::success(new TranslatableMarkup('You said: @text', ['@text' => $values['text']]));
  }

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    return $return_as_object ? AccessResult::allowed() : TRUE;
  }

}
