<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Routing;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\ParamConverter\ParamConverterInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Symfony\Component\Routing\Route;

/**
 * Upcasts a session UUID route parameter to the session entity.
 *
 * The session HTTP surface addresses a session by UUID (the id every session
 * payload publishes), so `_entity_access` can guard it once the parameter is
 * an entity. A route opts in with:
 *
 * @code
 * options:
 *   parameters:
 *     flowdrop_session:
 *       type: flowdrop_session_uuid
 * @endcode
 *
 * An unknown UUID converts to NULL, which the router answers with 404 before
 * any access check runs.
 *
 * The load bypasses the persistent entity cache. Every door on this surface
 * is a poll or a write against a session a long-running turn is mutating
 * concurrently: a poll that read the pre-commit snapshot can write it back
 * into the cache after the turn's save deleted it, and on the last message
 * of a run no later save clears it, so a finished session reads "running"
 * forever (#3592435). `loadUnchanged()` is not the tool for this, because
 * `ContentEntityStorageBase` re-reads the persistent cache there on purpose.
 * Dropping the entry and loading normally reaches the row, and the reload
 * repairs the cache for every other reader too.
 *
 * @internal
 */
final class SessionUuidConverter implements ParamConverterInterface {

  /**
   * The parameter type this converter answers to.
   */
  public const TYPE = 'flowdrop_session_uuid';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   *
   * @param mixed $value
   *   The raw route parameter.
   * @param mixed $definition
   *   The parameter definition.
   * @param string $name
   *   The parameter name.
   * @param array<string, mixed> $defaults
   *   The route defaults.
   */
  public function convert($value, $definition, $name, array $defaults): ?FlowDropSessionInterface {
    if (!is_string($value) || $value === '') {
      return NULL;
    }

    $storage = $this->entityTypeManager->getStorage('flowdrop_session');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('uuid', $value)
      ->range(0, 1)
      ->execute();
    if ($ids === []) {
      return NULL;
    }

    $id = (int) reset($ids);
    $storage->resetCache([$id]);
    $entity = $storage->load($id);
    return $entity instanceof FlowDropSessionInterface ? $entity : NULL;
  }

  /**
   * {@inheritdoc}
   *
   * @param mixed $definition
   *   The parameter definition.
   * @param string $name
   *   The parameter name.
   * @param \Symfony\Component\Routing\Route $route
   *   The route.
   */
  public function applies($definition, $name, Route $route): bool {
    return is_array($definition) && ($definition['type'] ?? NULL) === self::TYPE;
  }

}
