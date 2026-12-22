<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Controller;

use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\MessageCommand;
use Drupal\Core\Ajax\RemoveCommand;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\ExplorerRunManager;
use Drupal\file\FileInterface;
use Drupal\file\FileUsage\FileUsageInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Actions on a single explorer run.
 */
final class ExplorerRunController extends ControllerBase {

  public function __construct(
    protected CsrfTokenGenerator $csrfToken,
    protected FileUsageInterface $fileUsage,
    protected ExplorerRunManager $runManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('csrf_token'),
      $container->get('file.usage'),
      $container->get('ai_api_explorer.run_manager'),
    );
  }

  /**
   * Returns the token that allows forgetting a file.
   *
   * @param int $fid
   *   The file ID.
   *
   * @return string
   *   The value the token is made from.
   */
  public static function forgetTokenValue(int $fid): string {
    return 'ai_api_explorer_forget_file:' . $fid;
  }

  /**
   * Takes one of the user's files out of their explorer runs.
   *
   * The file then no longer shows under recent files. It is deleted, unless
   * something else, such as a media item, still uses it.
   *
   * @param \Drupal\file\FileInterface $file
   *   The file.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request, with the token.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   Whether the file was taken out of the runs.
   */
  public function forgetFile(FileInterface $file, Request $request): JsonResponse {
    $fid = (int) $file->id();
    if (!$this->csrfToken->validate((string) $request->request->get('token'), self::forgetTokenValue($fid))
      || (int) $file->getOwnerId() !== (int) $this->currentUser()->id()) {
      return new JsonResponse(['removed' => FALSE], 403);
    }
    $storage = $this->entityTypeManager()->getStorage('ai_api_explorer_run');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('uid', $this->currentUser()->id())
      ->condition('files', $fid)
      ->execute();
    foreach ($storage->loadMultiple($ids) as $run) {
      assert($run instanceof ExplorerRunInterface);
      $items = array_values(array_filter($run->get('files')->getValue(), fn (array $item) => (int) ($item['target_id'] ?? 0) !== $fid));
      $run->set('files', $items);
      $run->save();
    }
    // Only the runs used it: nothing else needs the file.
    $file = $this->entityTypeManager()->getStorage('file')->loadUnchanged($fid);
    if ($file instanceof FileInterface && $this->runManager->isRunFile($file) && !$this->fileUsage->listUsage($file)) {
      $file->delete();
    }
    return new JsonResponse(['removed' => TRUE]);
  }

  /**
   * Deletes a run, and removes its card when called over AJAX.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $ai_api_explorer_run
   *   The run.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   An AJAX response, or a redirect to the explorer.
   */
  public function delete(ExplorerRunInterface $ai_api_explorer_run, Request $request): Response {
    $uuid = $ai_api_explorer_run->uuid();
    $explorer = $ai_api_explorer_run->getExplorer();
    $ai_api_explorer_run->delete();
    if ($request->query->get('_wrapper_format') === 'drupal_ajax') {
      $response = new AjaxResponse();
      $response->addCommand(new RemoveCommand('#aie-run-' . $uuid));
      $message = $this->t('The run was deleted.');
      $response->addCommand(new MessageCommand($message, NULL, [
        'type' => 'status',
        'announce' => $message,
      ]));
      return $response;
    }
    $this->messenger()->addStatus($this->t('The run was deleted.'));
    $url = Url::fromRoute('ai_api_explorer.form.' . $explorer);
    return new RedirectResponse($url->toString());
  }

}
