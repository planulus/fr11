<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer_property_test\Plugin\AiApiExplorer;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use Drupal\ai_api_explorer\Attribute\AiApiExplorer;

/**
 * Has no $entityTypeManager, and still loads files with fileStorage().
 */
#[AiApiExplorer(
  id: 'property_test_undeclared',
  title: new TranslatableMarkup('Undeclared property test'),
  description: new TranslatableMarkup('Has no entity type manager of its own.'),
)]
final class UndeclaredPropertyExplorer extends AiApiExplorerPluginBase {

  use PropertyTestExplorerTrait;

}
