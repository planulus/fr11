<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Enum\InterruptStatus;
use Drupal\flowdrop_interrupt\Enum\InterruptType;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\Entity\FlowDropSession;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * The session page rendered end to end.
 *
 * Renders the real full view, so the components' schemas are validated too:
 * kernel tests run under assertions. The fixtures follow sessions 1072 (a
 * ReAct run: one turn, one run, 25 log lines, two tools, one reply) and 1096
 * (a queued turn that failed before it created a run).
 */
#[Group('flowdrop_session')]
#[RunTestsInSeparateProcesses]
class SessionPageRenderTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * Every permission that lets a viewer open all the page links.
   */
  private const VIEW_ALL = [
    'view any flowdrop_session',
    'view any flowdrop_pipeline',
    'view any flowdrop_job',
    'view flowdrop_workflow',
    'view any flowdrop interrupts',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system']);
    // Burn uid 1: the superuser bypasses all access checks.
    $this->createUser();
  }

  /**
   * Session 1072: a run card, two tools, the folded log and one reply.
   */
  public function testReactSessionShape(): void {
    $this->setUpCurrentUser([], self::VIEW_ALL);
    $this->saveWorkflow('react', 'ReAct');
    $session = $this->createSession('react');
    $run = $this->createRun($session, [
      ['label' => 'Reason', 'metadata' => ['node_id' => 'reason.1', 'execution_time_us' => 1420000]],
      $this->toolJob('HTTP Request - GET', 'http_request.1', 353636),
      $this->toolJob('HTML to Markdown', 'html_to_markdown.1', 39064),
    ]);
    $this->message($session, 'user', 'Execute workflow with input data', '', ['inputs' => ['url' => 'https://example.com/']]);
    for ($i = 1; $i <= 25; $i++) {
      $this->message($session, 'log', 'completed in 31.3ms', (string) $run->id(), ['nodeLabel' => "Step $i"], 'completed', NULL, "node_$i.1");
    }
    $this->message($session, 'assistant', "Here is **the page**.\n\n- one\n- two", (string) $run->id(), [], 'completed', NULL, 'text_output.1');

    $page = $this->renderPage($session);
    $xpath = $this->pageXpath($page);
    $text = $this->text($page);

    $this->assertStringContainsString('Turn 1', $text);
    $this->assertStringContainsString('Run #' . $run->id(), $text);
    $this->assertStringContainsString('3 jobs', $text);
    $this->assertCount(1, $xpath->query('//a[contains(@class, "fd-run-card")]') ?: [], 'The run card links to the run.');
    $this->assertStringContainsString('Tools called', $text);
    $this->assertSame(
      ['HTTP Request - GET', 'HTML to Markdown'],
      $this->nodeTexts($xpath, '//p[contains(@class, "fd-transcript__tools")]//a'),
      'Both tools are linked to their jobs.',
    );
    $this->assertStringContainsString('354ms', $text);
    $this->assertStringContainsString('Run log · 25 steps', $text);
    $this->assertCount(25, $xpath->query('//li[contains(@class, "fd-transcript__logline")]') ?: []);
    $this->assertSame('Step 1', $this->nodeTexts($xpath, '//li[contains(@class, "fd-transcript__logline")]//b')[0] ?? '');
    $this->assertSame('31.3ms', $this->nodeTexts($xpath, '//li[contains(@class, "fd-transcript__logline")]/span[2]')[0] ?? '', 'The leading "completed in " is dropped.');
    $this->assertSame('node_1.1', $this->nodeTexts($xpath, '//li[contains(@class, "fd-transcript__logline")]//code')[0] ?? '');
    $this->assertCount(1, $xpath->query('//div[contains(@class, "fd-transcript__bubble--reply")]') ?: [], 'One reply.');
    $this->assertStringContainsString('**the page**', $this->text($page), 'The server prints the Markdown source as text.');
    $this->assertSame(['Show inputs'], array_map(static fn (string $t): string => preg_replace('/ Hide inputs$/', '', $t) ?? $t, $this->nodeTexts($xpath, '//summary[contains(@class, "fd-transcript__inputs-summary")]')), 'The inputs disclosure.');
    $this->assertStringContainsString('&quot;url&quot;: &quot;https://example.com/&quot;', $page);
    $this->assertStringNotContainsString('LAST TURN FAILED', $text);
    $this->assertStringNotContainsString('No run is recorded', $text);
    $this->assertStringContainsString('Started by a workflow call', $text);
    $this->assertStringContainsString('Synchronous', $text);
    $this->assertStringContainsString('(stored name)', $text);
    $this->assertSame('Turns 1', $this->nodeTexts($xpath, '//dt[normalize-space() = "Turns"]/..')[0] ?? '');
    $this->assertSame(
      ['Workflow input', 'Metadata', 'Orchestrator settings'],
      $this->nodeTexts($xpath, '//button[contains(@class, "fd-inspector__tab") and not(ancestor::details)]'),
      'The session inspector opens on Workflow input.',
    );
    $this->assertStringContainsString('This session was not started with workflow input.', $text);
    $this->assertStringContainsString('Record details', $text);
  }

  /**
   * Session 1096: a failed turn that never created a run.
   *
   * The callout carries the error class and never the exception text.
   */
  public function testFailedTurnWithoutRun(): void {
    $this->setUpCurrentUser([], self::VIEW_ALL);
    $this->saveWorkflow('hil_test', 'HIL Test');
    $session = $this->createSession('hil_test');
    $user = $this->message($session, 'user', 'Execute workflow (queued)', '', ['triggered_by' => 'queue'], 'failed', 0);
    $this->message($session, 'system', 'Execution failed: SECRET-CONTENT-93', '', [
      'level' => 'error',
      'error_type' => 'InvalidArgumentException',
      'user_message_id' => (string) $user->id(),
      'exception' => 'RuntimeException: SECRET-EXCEPTION-77',
      'message' => 'SECRET-METADATA-55',
    ], 'completed', 0);

    $page = $this->renderPage($session);
    $xpath = $this->pageXpath($page);
    $text = $this->text($page);

    $this->assertStringContainsString('No run is recorded for this turn.', $text);
    $this->assertStringContainsString('LAST TURN FAILED', $text);
    $this->assertStringContainsString('The last turn failed: InvalidArgumentException', $text);
    $this->assertStringContainsString('The session status says Completed.', $text);
    $this->assertStringContainsString('search the site log for hil_test around', $text);
    $this->assertStringContainsString('Execution failed', $text);
    foreach (['SECRET-CONTENT-93', 'SECRET-EXCEPTION-77', 'SECRET-METADATA-55'] as $secret) {
      $this->assertStringNotContainsString($secret, $page, 'The withheld exception text is never printed.');
    }
    $this->assertStringNotContainsString('Recent log messages', $text, 'No dblog link without the dblog module.');
    $this->assertSame(['InvalidArgumentException'], $this->nodeTexts($xpath, '//p[contains(@class, "fd-transcript__notice--error")]//code'));
    $this->assertSame(['FAILED'], $this->nodeTexts($xpath, '//span[contains(@class, "fd-transcript__failed")]'));
    $this->assertStringContainsString('1 failed', $this->nodeTexts($xpath, '//dt[normalize-space() = "Turns"]/..')[0] ?? '');
  }

  /**
   * A pending interrupt shows a read-only card; a resolved one does not.
   */
  public function testPendingInterruptCard(): void {
    $this->setUpCurrentUser([], self::VIEW_ALL);
    $this->saveWorkflow('hil', 'HIL');
    $session = $this->createSession('hil');
    $this->message($session, 'user', 'Go');
    $pending = $this->createInterrupt($session, InterruptStatus::Pending, 'Approve the <b>refund</b>?');
    $this->createInterrupt($session, InterruptStatus::Resolved, 'ALREADY-DONE');

    $page = $this->renderPage($session);
    $text = $this->text($page);
    $this->assertStringContainsString('Waiting for a response', $text);
    $this->assertStringContainsString('Confirmation', $text);
    $this->assertStringContainsString('confirm.1', $text);
    $this->assertStringContainsString('Approve the <b>refund</b>?', $text);
    $this->assertStringNotContainsString('<b>refund</b>', $page, 'The interrupt message is escaped.');
    $this->assertStringNotContainsString('ALREADY-DONE', $text, 'A resolved interrupt has no card.');
    $this->assertStringNotContainsString('<form', $page, 'The card has no answer or cancel controls.');

    $pending->set('status', InterruptStatus::Resolved->value);
    $pending->save();
    $this->assertStringNotContainsString('Waiting for a response', $this->text($this->renderPage($this->reload($session))));
  }

  /**
   * Twenty-five turns: the newest 20 first, then the oldest 5.
   */
  public function testPagerByTurn(): void {
    $this->setUpCurrentUser([], self::VIEW_ALL);
    $this->saveWorkflow('many', 'Many');
    $session = $this->createSession('many');
    for ($turn = 1; $turn <= 25; $turn++) {
      $n = sprintf('%02d', $turn);
      $this->message($session, 'user', "question $n", '', [], 'completed', 0);
      $this->message($session, 'assistant', "answer $n", '', [], 'completed', 0);
    }

    $first = $this->renderPage($session);
    $text = $this->text($first);
    $this->assertStringContainsString('Turns 6–25 of 25', $text);
    $this->assertStringContainsString('question 25', $text);
    $this->assertStringContainsString('question 06', $text);
    $this->assertStringNotContainsString('question 05', $text);
    $links = $this->nodeTexts($this->pageXpath($first), '//nav[contains(@class, "fd-session__pager")]//a');
    $this->assertSame(['Older'], $links);
    $this->assertContains('url.query_args:page', $this->renderedCacheability($session)->getCacheContexts());

    $second = $this->renderPage($session, 1);
    $text = $this->text($second);
    $this->assertStringContainsString('Turns 1–5 of 25', $text);
    $this->assertStringContainsString('question 05', $text);
    $this->assertStringNotContainsString('question 06', $text);
    $xpath = $this->pageXpath($second);
    $this->assertSame(['Newer'], $this->nodeTexts($xpath, '//nav[contains(@class, "fd-session__pager")]//a'));
    $links = $xpath->query('//nav[contains(@class, "fd-session__pager")]//a');
    $href = $links ? $links->item(0) : NULL;
    $this->assertInstanceOf(\DOMElement::class, $href);
    $this->assertStringEndsWith('/admin/flowdrop/sessions/' . $session->id(), $href->getAttribute('href'), 'Newer from page 1 is page 0, with no query.');
    $this->assertStringContainsString('Turns', $this->nodeTexts($xpath, '//dt[normalize-space() = "Turns"]/..')[0] ?? '');
    $this->assertStringContainsString('25', $this->nodeTexts($xpath, '//dt[normalize-space() = "Turns"]/following-sibling::dd')[0] ?? '');
  }

  /**
   * A turn over the message cap shows the omitted notice and the partial line.
   */
  public function testOmittedMessages(): void {
    $this->setUpCurrentUser([], self::VIEW_ALL);
    $this->saveWorkflow('huge', 'Huge');
    $session = $this->createSession('huge');
    $this->message($session, 'user', 'question', '', [], 'completed', 0);
    for ($i = 1; $i <= 405; $i++) {
      $this->message($session, 'log', 'completed in 1ms', '', ['nodeLabel' => "Step $i"], 'completed', 0, "n$i");
    }

    $page = $this->renderPage($session);
    $text = $this->text($page);
    $this->assertStringContainsString("5 older messages in this range are not shown; the runs' pages have their full record.", $text);
    $this->assertStringContainsString('Older messages of this turn may not be shown.', $text);
    $this->assertCount(400, $this->pageXpath($page)->query('//li[contains(@class, "fd-transcript__logline")]') ?: []);
  }

  /**
   * Everything the session stores is printed escaped, including the replies.
   */
  public function testEscaping(): void {
    $this->setUpCurrentUser([], self::VIEW_ALL);
    $this->saveWorkflow('xss', 'XSS');
    $session = $this->createSession('xss', '<script>alert("name")</script>');
    $run = $this->createRun($session, []);
    $this->message($session, 'user', '<script>alert("user")</script>', '', ['inputs' => ['x' => '<script>alert("input")</script>']]);
    $this->message($session, 'log', 'completed in 1ms', (string) $run->id(), ['nodeLabel' => '<script>alert("label")</script>'], 'completed', NULL, 'n.1');
    $this->message($session, 'assistant', '<script>alert("reply")</script> [x](javascript:alert(1))', (string) $run->id());

    $page = $this->renderPage($session);
    $this->assertStringNotContainsString('<script', $page, 'No script element survives.');
    foreach (['name', 'user', 'label', 'reply'] as $where) {
      $this->assertStringContainsString('&lt;script&gt;alert(&quot;' . $where . '&quot;)&lt;/script&gt;', $page, "The $where value is escaped.");
    }
    // The reply is the escaped source in the server render; the script then
    // renders it through the shared escape-first Markdown.
    $reply = $this->nodeTexts($this->pageXpath($page), '//div[@data-fd-md]');
    $this->assertSame(['<script>alert("reply")</script> [x](javascript:alert(1))'], $reply);
  }

  /**
   * Runs and jobs are links only where the viewer may open them.
   */
  public function testLinksFollowAccess(): void {
    $this->saveWorkflow('acl', 'ACL');
    $session = $this->createSession('acl');
    $run = $this->createRun($session, [
      $this->toolJob('HTTP Request - GET', 'http_request.1', 1000),
    ]);
    $this->message($session, 'user', 'Go');
    $this->message($session, 'assistant', 'Done', (string) $run->id());

    $this->setUpCurrentUser([], ['view any flowdrop_session']);
    $page = $this->renderPage($session);
    $xpath = $this->pageXpath($page);
    $this->assertStringContainsString('Run #' . $run->id(), $this->text($page));
    $this->assertSame([], $this->nodeTexts($xpath, '//a[contains(@class, "fd-run-card")]'), 'No run link without access.');
    $this->assertSame([], $this->nodeTexts($xpath, '//p[contains(@class, "fd-transcript__tools")]//a'), 'No tool link without access.');
    $this->assertStringContainsString('HTTP Request - GET', $this->text($page), 'The tool is still named.');

    $this->setUpCurrentUser([], self::VIEW_ALL);
    $xpath = $this->pageXpath($this->renderPage($session));
    $this->assertCount(1, $xpath->query('//a[contains(@class, "fd-run-card")]') ?: []);
    $this->assertSame(['HTTP Request - GET'], $this->nodeTexts($xpath, '//p[contains(@class, "fd-transcript__tools")]//a'));
  }

  /**
   * A viewer with only "view own" gets 403 on another user's session.
   */
  public function testViewOwnCannotOpenAnotherUsersSession(): void {
    $this->saveWorkflow('mine', 'Mine');
    $owner = $this->createUser([]);
    $session = $this->createSession('mine', 'Owned', (int) $owner->id());
    $viewer = $this->createUser(['view own flowdrop_session']);
    $this->setCurrentUser($viewer);

    $response = $this->container->get('http_kernel')
      ->handle(Request::create('/admin/flowdrop/sessions/' . $session->id()));
    $this->assertSame(403, $response->getStatusCode());
    $this->assertFalse($session->access('view', $viewer));
  }

  /**
   * The page is read-only: no forms and no action words in the body.
   */
  public function testNoActionControls(): void {
    $this->setUpCurrentUser([], self::VIEW_ALL);
    $this->saveWorkflow('ro', 'RO');
    $session = $this->createSession('ro');
    $this->message($session, 'user', 'Go');
    $this->message($session, 'assistant', 'Done');

    $page = $this->renderPage($session);
    $this->assertStringNotContainsString('<form', $page);
    $this->assertStringNotContainsString('<input type="submit"', $page);
    foreach (['Resume', 'Cancel', 'Retry', 'Delete turn', 'Answer'] as $word) {
      $this->assertStringNotContainsString($word, $this->text($page), "No \"$word\" control.");
    }
    $this->assertSame([], $this->nodeTexts($this->pageXpath($page), '//button[not(ancestor::*[@data-fd-reply]) and not(contains(@class, "fd-inspector"))]'));
  }

  /**
   * The interrupt card follows the interrupt's own access.
   */
  public function testInterruptCardNeedsInterruptAccess(): void {
    $without_interrupts = array_values(array_diff(self::VIEW_ALL, ['view any flowdrop interrupts']));
    $this->setUpCurrentUser([], $without_interrupts);
    $this->saveWorkflow('hil', 'HIL');
    $session = $this->createSession('hil');
    $this->message($session, 'user', 'Go');
    $this->createInterrupt($session, InterruptStatus::Pending, 'SECRET-INTERRUPT-MESSAGE');

    $page = $this->renderPage($session);
    $this->assertStringNotContainsString('Waiting for a response', $this->text($page), 'May view the session, not the interrupt.');
    $this->assertStringNotContainsString('SECRET-INTERRUPT-MESSAGE', $page);

    $this->setUpCurrentUser([], self::VIEW_ALL);
    $page = $this->renderPage($this->reload($session));
    $this->assertStringContainsString('Waiting for a response', $this->text($page));
    $this->assertStringContainsString('SECRET-INTERRUPT-MESSAGE', $page);
  }

  /**
   * A failed job's log line prints "Failed", never the error text.
   */
  public function testFailedLogLineHidesErrorText(): void {
    $this->setUpCurrentUser([], self::VIEW_ALL);
    $this->saveWorkflow('failing', 'Failing');
    $session = $this->createSession('failing');
    $run = $this->createRun($session, []);
    $this->message($session, 'user', 'Go');
    $this->message($session, 'log', 'completed in 5ms', (string) $run->id(), ['nodeLabel' => 'Fine step'], 'completed', NULL, 'fine.1');
    $this->message($session, 'log', 'failed: SECRET-ERROR-TEXT-31 at /var/www/secret.php', (string) $run->id(), ['nodeLabel' => 'Broken step'], 'completed', NULL, 'broken.1');
    $this->message($session, 'log', 'something else entirely SECRET-OTHER-88', (string) $run->id(), [
      'nodeLabel' => 'Odd step',
      'level' => 'error',
    ], 'completed', NULL, 'odd.1');
    $this->message($session, 'log', 'unexpected SECRET-PLAIN-12', (string) $run->id(), ['nodeLabel' => 'Plain step'], 'completed', NULL, 'plain.1');

    $page = $this->renderPage($session);
    $xpath = $this->pageXpath($page);
    foreach (['SECRET-ERROR-TEXT-31', 'SECRET-OTHER-88', 'SECRET-PLAIN-12', 'secret.php'] as $secret) {
      $this->assertStringNotContainsString($secret, $page, 'The log content is never printed.');
    }
    $this->assertSame(
      ['5ms', 'Failed', 'Failed', ''],
      $this->nodeTexts($xpath, '//li[contains(@class, "fd-transcript__logline")]/span[2]'),
      'A duration, or the fixed Failed, or nothing.',
    );
    $this->assertCount(2, $xpath->query('//span[contains(@class, "fd-transcript__logdur--failed")]') ?: []);
  }

  /**
   * The Runs fact counts every run of the session, named by a message or not.
   */
  public function testRunsFactCountsUnnamedRuns(): void {
    $this->setUpCurrentUser([], self::VIEW_ALL);
    $this->saveWorkflow('runs', 'Runs');
    $session = $this->createSession('runs');
    $named = $this->createRun($session, []);
    $this->createRun($session, []);
    $this->createRun($session, []);
    $this->message($session, 'user', 'Go', (string) $named->id());

    $page = $this->renderPage($session);
    $xpath = $this->pageXpath($page);
    $this->assertSame('Runs 3', $this->nodeTexts($xpath, '//dt[normalize-space() = "Runs"]/..')[0] ?? '', 'The two runs no message names are counted.');
    $this->assertCount(1, $xpath->query('//a[contains(@class, "fd-run-card")]') ?: [], 'Only the named run has a card.');
  }

  /**
   * A running session is never cached; a completed one is.
   */
  public function testCaching(): void {
    $this->setUpCurrentUser([], self::VIEW_ALL);
    $this->saveWorkflow('cache', 'Cache');
    $session = $this->createSession('cache');
    $run = $this->createRun($session, [
      $this->toolJob('HTTP Request - GET', 'http_request.1', NULL),
    ]);
    $this->message($session, 'user', 'Go', (string) $run->id());
    $this->message($session, 'assistant', 'Done', (string) $run->id());

    $cacheability = $this->renderedCacheability($session);
    $this->assertSame(Cache::PERMANENT, $cacheability->getCacheMaxAge(), 'A completed session is cacheable.');
    $tags = $cacheability->getCacheTags();
    $expected = [
      'flowdrop_session:' . $session->id(),
      'flowdrop_session_message_list',
      'flowdrop_pipeline:' . $run->id(),
      'flowdrop_interrupt_list',
    ];
    foreach ($expected as $tag) {
      $this->assertContains($tag, $tags);
    }
    $job_tags = array_filter($tags, static fn (string $tag): bool => str_starts_with($tag, 'flowdrop_job:'));
    $this->assertNotEmpty($job_tags, 'A linked job is a cache dependency.');
    $contexts = $cacheability->getCacheContexts();
    $this->assertContains('timezone', $contexts);
    $this->assertContains('url.query_args:page', $contexts, 'The page number picks the turns shown.');
    $this->assertContains('user.permissions', $contexts, 'The access results are cached per permission set.');

    foreach ([SessionStatus::Running, SessionStatus::AwaitingInput] as $status) {
      $session->set('status', $status->value);
      $session->save();
      $this->assertSame(0, $this->renderedCacheability($this->reload($session))->getCacheMaxAge(), $status->value . ' is never cached.');
    }
  }

  /**
   * Creates and saves a workflow.
   */
  private function saveWorkflow(string $id, string $label): void {
    $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow')->create([
      'id' => $id,
      'label' => $label,
      'nodes' => [],
      'edges' => [],
    ])->save();
  }

  /**
   * Creates and saves a session.
   */
  private function createSession(string $workflow_id, string $name = 'WorkflowExecutor: fixture', int $uid = 0): FlowDropSessionInterface {
    $session = FlowDropSession::create([
      'workflow_id' => $workflow_id,
      'name' => $name,
      'status' => SessionStatus::Completed->value,
      'uid' => $uid,
      'metadata' => Json::encode(['workflow_executor_parent_context' => ['pipeline_id' => 1]]),
    ]);
    $session->save();
    return $session;
  }

  /**
   * Loads a session afresh.
   */
  private function reload(FlowDropSessionInterface $session): FlowDropSessionInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_session');
    $id = $session->id();
    $this->assertNotNull($id);
    $storage->resetCache([$id]);
    $fresh = $storage->load($id);
    $this->assertInstanceOf(FlowDropSessionInterface::class, $fresh);
    return $fresh;
  }

  /**
   * Creates a message.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
   * @param string $role
   *   The role.
   * @param string $content
   *   The content.
   * @param string $execution
   *   The execution ID, or ''.
   * @param array<string, mixed> $metadata
   *   The metadata.
   * @param string $status
   *   The status.
   * @param int|null $sequence
   *   A fixed sequence number (one save), or NULL to use the message ID, the
   *   way createMessage() stamps it.
   * @param string $node_id
   *   The node ID.
   */
  private function message(FlowDropSessionInterface $session, string $role, string $content, string $execution = '', array $metadata = [], string $status = 'completed', ?int $sequence = NULL, string $node_id = ''): FlowDropSessionMessageInterface {
    $message = $this->container->get('entity_type.manager')->getStorage('flowdrop_session_message')->create([
      'session_id' => ['target_id' => $session->id()],
      'role' => $role,
      'content' => $content,
      'status' => $status,
      'node_id' => $node_id === '' ? NULL : $node_id,
      'execution_id' => $execution === '' ? NULL : $execution,
    ]);
    $this->assertInstanceOf(FlowDropSessionMessageInterface::class, $message);
    $message->setMessageMetadata($metadata);
    if ($sequence !== NULL) {
      $message->setSequenceNumber($sequence);
      $message->save();
      return $message;
    }
    $message->save();
    $message->setSequenceNumber((int) $message->id());
    $message->save();
    return $message;
  }

  /**
   * A job fixture for a tool call.
   *
   * @return array{label: string, metadata: array<string, mixed>}
   *   The job values for createRun().
   */
  private function toolJob(string $label, string $node_id, ?int $microseconds): array {
    $metadata = ['node_id' => $node_id, 'tool_invocation' => TRUE];
    if ($microseconds !== NULL) {
      $metadata['execution_time_us'] = $microseconds;
    }
    return ['label' => $label, 'metadata' => $metadata];
  }

  /**
   * Creates a run of a session with jobs.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
   * @param list<array{label: string, metadata: array<string, mixed>}> $jobs
   *   The jobs.
   */
  private function createRun(FlowDropSessionInterface $session, array $jobs): FlowDropPipelineInterface {
    $manager = $this->container->get('entity_type.manager');
    $run = $manager->getStorage('flowdrop_pipeline')->create([
      'label' => 'Run',
      'bundle' => 'default',
      'status' => 'completed',
      'session_id' => $session->id(),
    ]);
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $run);
    $run->save();
    foreach ($jobs as $values) {
      $job = $manager->getStorage('flowdrop_job')->create([
        'bundle' => 'default',
        'label' => $values['label'],
        'node_type_id' => 'text_output',
        'status' => 'completed',
        'metadata' => Json::encode($values['metadata']),
        'pipeline_id' => $run->id(),
      ]);
      $this->assertInstanceOf(FlowDropJobInterface::class, $job);
      $job->save();
    }
    return $run;
  }

  /**
   * Creates an interrupt of a session.
   *
   * @return \Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface
   *   The saved interrupt.
   */
  private function createInterrupt(FlowDropSessionInterface $session, InterruptStatus $status, string $message): FlowDropInterruptInterface {
    $interrupt = $this->container->get('entity_type.manager')->getStorage('flowdrop_interrupt')->create([
      'type' => InterruptType::Confirmation->value,
      'workflow_id' => $session->getWorkflowId(),
      'session_id' => $session->id(),
      'node_id' => 'confirm.1',
      'message' => $message,
      'status' => $status->value,
      'uid' => 0,
    ]);
    $this->assertInstanceOf(FlowDropInterruptInterface::class, $interrupt);
    $interrupt->save();
    return $interrupt;
  }

  /**
   * Renders the full view of a session for a page of the conversation.
   */
  private function renderPage(FlowDropSessionInterface $session, int $page = 0): string {
    $this->container->get('request_stack')->push(Request::create('/admin/flowdrop/sessions/' . $session->id(), 'GET', $page > 0 ? ['page' => $page] : []));
    try {
      $build = $this->container->get('entity_type.manager')
        ->getViewBuilder('flowdrop_session')
        ->view($session, 'full');
      return (string) $this->container->get('renderer')->renderInIsolation($build);
    }
    finally {
      $this->container->get('request_stack')->pop();
    }
  }

  /**
   * Renders the full view and returns the cacheability that bubbled up.
   */
  private function renderedCacheability(FlowDropSessionInterface $session): CacheableMetadata {
    $build = $this->container->get('entity_type.manager')
      ->getViewBuilder('flowdrop_session')
      ->view($session, 'full');
    $this->container->get('renderer')->renderInIsolation($build);
    return CacheableMetadata::createFromRenderArray($build);
  }

  /**
   * The visible text of a page, entities decoded and whitespace collapsed.
   */
  private function text(string $page): string {
    return trim((string) preg_replace('/\s+/', ' ', Html::decodeEntities(strip_tags($page))));
  }

  /**
   * The collapsed text of every node an XPath query finds.
   *
   * @return list<string>
   *   The texts.
   */
  private function nodeTexts(\DOMXPath $xpath, string $query): array {
    $texts = [];
    foreach ($xpath->query($query) ?: [] as $node) {
      if ($node instanceof \DOMElement) {
        $texts[] = trim((string) preg_replace('/\s+/', ' ', $node->textContent));
      }
    }
    return $texts;
  }

  /**
   * An XPath over a page.
   */
  private function pageXpath(string $page): \DOMXPath {
    return new \DOMXPath(Html::load($page));
  }

}
