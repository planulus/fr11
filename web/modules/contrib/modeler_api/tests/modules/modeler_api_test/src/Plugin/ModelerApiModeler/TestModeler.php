<?php

declare(strict_types=1);

namespace Drupal\modeler_api_test\Plugin\ModelerApiModeler;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\modeler_api\Attribute\Modeler;
use Drupal\modeler_api\Component;
use Drupal\modeler_api\Plugin\ModelerApiModelOwner\ModelOwnerInterface;
use Drupal\modeler_api\Plugin\ModelerApiModeler\ModelerBase;

/**
 * Modeler for testing that reads its components from JSON.
 *
 * The raw data is a JSON object with the keys "id", "label" and "components".
 * Each component is an object with the keys "id" and "type", and optionally
 * "parent" for the ID of its swimlane. The components are returned in the
 * order of the raw data, so that tests control the order in which a modeler
 * hands them to the modeler API.
 *
 * The modeler API builds the view routes of a model, and the routes that name
 * a modeler with "view_with" or "edit_with", only when a modeler other than
 * the fallback one is installed. ModelPageTitleTest relies on those routes.
 */
#[Modeler(
  id: 'modeler_api_test',
  label: new TranslatableMarkup('Modeler API test'),
  description: new TranslatableMarkup('Modeler for testing.'),
)]
final class TestModeler extends ModelerBase {

  /**
   * The raw model data.
   */
  protected string $data = '';

  /**
   * The decoded model data.
   *
   * @var array{id: string, label: string, components: array<int, array{id: string, type: int, parent?: string}>}
   */
  protected array $model = [
    'id' => '',
    'label' => '',
    'components' => [],
  ];

  /**
   * The model owner the data was parsed for.
   */
  protected ModelOwnerInterface $owner;

  /**
   * {@inheritdoc}
   */
  public function parseData(ModelOwnerInterface $owner, string $data): void {
    $this->owner = $owner;
    $this->data = $data;
    $this->model = json_decode($data, TRUE, 512, JSON_THROW_ON_ERROR);
  }

  /**
   * {@inheritdoc}
   */
  public function getRawData(): string {
    return $this->data;
  }

  /**
   * {@inheritdoc}
   */
  public function getId(): string {
    return $this->model['id'];
  }

  /**
   * {@inheritdoc}
   */
  public function getLabel(): string {
    return $this->model['label'];
  }

  /**
   * {@inheritdoc}
   */
  public function readComponents(): array {
    $components = [];
    foreach ($this->model['components'] as $item) {
      $components[] = new Component(
        $this->owner,
        $item['id'],
        $item['type'],
        '',
        $item['id'],
        [],
        [],
        $item['parent'] ?? NULL,
      );
    }
    return $components;
  }

}
