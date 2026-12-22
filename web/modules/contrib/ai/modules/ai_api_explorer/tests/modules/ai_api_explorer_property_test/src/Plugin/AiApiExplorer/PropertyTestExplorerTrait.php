<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer_property_test\Plugin\AiApiExplorer;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Form\FormStateInterface;

/**
 * The parts the property test explorers share.
 */
trait PropertyTestExplorerTrait {

  /**
   * {@inheritdoc}
   */
  public function isActive(): bool {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getResponse(array &$form, FormStateInterface $form_state): array {
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getCodeExampleTemplate(): array {
    return [];
  }

  /**
   * Returns the file storage the base class gives.
   */
  public function baseFileStorage(): EntityStorageInterface {
    return $this->fileStorage();
  }

}
