<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type\Form;

use Drupal\Core\Entity\EntityForm;
use Drupal\Core\Form\FormStateInterface;
use Drupal\flowdrop\Enum\PortDataType;
use Drupal\flowdrop_node_type\PortShapeInterface;
use Drupal\flowdrop_node_type\Service\PortConfigurationInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Add/edit form for a port shape.
 *
 * The schema is edited as JSON in a textarea. That is a deliberate floor
 * rather than a placeholder for a field-by-field builder: a JSON Schema's
 * keyword space is open, and a builder would either constrain it to the
 * keywords we thought of or reimplement a JSON editor badly.
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
final class PortShapeForm extends EntityForm {

  /**
   * The served lane vocabulary, for warning about a widening into nothing.
   *
   * Not readonly: the entity form is serialized between AJAX rebuilds, and
   * DependencySerializationTrait cannot re-initialize a readonly property
   * declared in a child class.
   */
  protected PortConfigurationInterface $portConfiguration;

  public function __construct(PortConfigurationInterface $portConfiguration) {
    $this->portConfiguration = $portConfiguration;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('flowdrop_node_type.port_configuration'),
    );
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form array.
   */
  public function form(array $form, FormStateInterface $form_state): array {
    /** @var array<string, mixed> $form */
    $form = parent::form($form, $form_state);
    $shape = $this->entity;
    if (!$shape instanceof PortShapeInterface) {
      return $form;
    }

    $form['label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Label'),
      '#default_value' => $shape->label(),
      '#required' => TRUE,
      '#description' => $this->t('The name the editor prints on a port badge — "Customer Order", not "order".'),
    ];

    $form['id'] = [
      '#type' => 'machine_name',
      '#default_value' => $shape->id(),
      '#machine_name' => [
        'exists' => [$this, 'shapeExists'],
        'source' => ['label'],
        // Lane ids are lower-case machine keys, and the collection lanes carry
        // a `[]` suffix that a machine name cannot express — a collection of a
        // shape is a thing the registry should derive, not a thing to spell
        // by hand here.
        'replace_pattern' => '[^a-z0-9_]+',
        'replace' => '_',
      ],
      '#disabled' => !$shape->isNew(),
      '#description' => $this->t('The lane id. This is what a port writes in <code>x-data-type</code>, and it cannot be changed once saved.'),
    ];

    $form['description'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Description'),
      '#default_value' => $shape->getDescription(),
      '#rows' => 2,
      '#description' => $this->t('What travels on this lane, for a human reading the editor.'),
    ];

    $form['presentation'] = [
      '#type' => 'details',
      '#title' => $this->t('Presentation'),
      '#open' => TRUE,
    ];
    $form['presentation']['color'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Color'),
      '#default_value' => $shape->getColor(),
      '#description' => $this->t('A CSS colour for handles on this lane, normally a design token such as <code>var(--fd-node-cyan)</code>. Leave empty to inherit the shipped lane of the same id; a NEW lane with no colour falls back to slate. Avoid <code>var(--fd-node-red)</code> and <code>var(--fd-node-amber)</code>: those are reserved for the error and tool lanes.'),
    ];
    $form['presentation']['category'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Category'),
      '#default_value' => $shape->getCategory(),
      '#description' => $this->t('The group the editor files the lane under: <code>basic</code>, <code>collections</code>, <code>complex</code>, <code>media</code>, <code>special</code>, <code>temporal</code>. Leave empty to inherit.'),
    ];
    $form['presentation']['enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Offer this lane as a port type'),
      '#default_value' => $shape->isEnabled(),
      '#description' => $this->t('Unchecked, the lane is still served and still decides which edges are legal — it is only absent from author-facing port-type selects.'),
    ];

    $form['schema'] = [
      '#type' => 'textarea',
      '#title' => $this->t('JSON Schema'),
      '#default_value' => $shape->getSchema() === []
        ? ''
        : (string) json_encode($shape->getSchema(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
      '#rows' => 16,
      '#description' => $this->t('The value this lane carries, as a JSON Schema object. Leave empty for a shape that names a lane and promises nothing about it. Nothing validates a runtime value against this yet — it documents the lane and is what template autocomplete will read.'),
    ];

    $form['compatibility'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Extra one-way widenings'),
      '#default_value' => implode("\n", array_map(
        static fn(array $rule): string => $rule['to'] . '|' . $rule['reason'],
        $shape->getCompatibility(),
      )),
      '#rows' => 4,
      '#description' => $this->t('One per line, as <code>target_lane_id|why this is safe</code>. Do NOT list this lane itself, nor <code>json</code> or <code>mixed</code> — a shape accepts its own lane and widens into those two automatically. A reason is required: a rule that widens what an author may wire has to say why.'),
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @param-out array<mixed> $form
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);

    $id = self::asString($form_state->getValue('id'));
    if (in_array($id, PortShapeInterface::RESERVED_IDS, TRUE)) {
      $form_state->setErrorByName('id', $this->t('%id is reserved. The sink and the control lanes are what every generated compatibility rule is built from, so a shape redefining one would change which edges are legal across every canvas rather than adding a lane.', [
        '%id' => $id,
      ]));
    }

    $schemaInput = trim(self::asString($form_state->getValue('schema')));
    if ($schemaInput !== '') {
      try {
        $decoded = json_decode($schemaInput, TRUE, 512, JSON_THROW_ON_ERROR);
      }
      catch (\JsonException $e) {
        $form_state->setErrorByName('schema', $this->t('The JSON Schema does not parse: @message', [
          '@message' => $e->getMessage(),
        ]));
        return;
      }
      if (!is_array($decoded) || array_is_list($decoded)) {
        $form_state->setErrorByName('schema', $this->t('A JSON Schema is an object, not a list or a scalar.'));
      }
      else {
        $form_state->setValue('schema', $decoded);
      }
    }
    else {
      $form_state->setValue('schema', []);
    }

    $rules = [];
    foreach (preg_split('/\R/', self::asString($form_state->getValue('compatibility'))) ?: [] as $line) {
      $line = trim($line);
      if ($line === '') {
        continue;
      }
      [$to, $reason] = array_pad(explode('|', $line, 2), 2, '');
      $to = trim($to);
      $reason = trim($reason);
      if ($reason === '') {
        $form_state->setErrorByName('compatibility', $this->t('The widening into %to needs a reason. Compatibility that widens carries its reason with it, so that whoever reads the rule next can tell a decision from an accident.', [
          '%to' => $to,
        ]));
        continue;
      }
      if ($to === $id) {
        $form_state->setErrorByName('compatibility', $this->t('A shape already accepts its own lane; listing %to adds nothing.', ['%to' => $to]));
        continue;
      }
      // A rule into an unserved lane is not an error a site can act on at save
      // time — the target may be a lane a module ships later — but it is worth
      // saying out loud, because until then the rule does nothing at all.
      if (!$this->portConfiguration->hasLane($to) && !PortDataType::isShipped($to)) {
        $this->messenger()->addWarning($this->t('No lane called %to is served today, so the widening into it has no effect until one is.', [
          '%to' => $to,
        ]));
      }
      $rules[] = ['to' => $to, 'reason' => $reason];
    }
    $form_state->setValue('compatibility', $rules);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return int
   *   The SAVED_NEW / SAVED_UPDATED status.
   */
  public function save(array $form, FormStateInterface $form_state): int {
    $result = parent::save($form, $form_state);
    $shape = $this->entity;

    $this->messenger()->addStatus($this->t('Saved the %label port shape. A port declares it with <code>x-data-type: @id</code>.', [
      '%label' => $shape->label() ?? '',
      '@id' => (string) $shape->id(),
    ]));
    $form_state->setRedirectUrl($shape->toUrl('collection'));

    return $result;
  }

  /**
   * Narrows a submitted value to a string.
   *
   * @param mixed $value
   *   The submitted value.
   *
   * @return string
   *   The value when it is a string, an empty string otherwise.
   */
  private static function asString(mixed $value): string {
    return is_string($value) ? $value : '';
  }

  /**
   * Machine-name callback: whether a shape id is taken.
   *
   * @param string $id
   *   The candidate id.
   *
   * @return bool
   *   TRUE when a shape of that id already exists.
   */
  public function shapeExists(string $id): bool {
    return $this->entityTypeManager
      ->getStorage('flowdrop_port_shape')
      ->load($id) !== NULL;
  }

}
