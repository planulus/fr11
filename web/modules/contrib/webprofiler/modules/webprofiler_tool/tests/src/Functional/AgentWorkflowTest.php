<?php

declare(strict_types=1);

namespace Drupal\Tests\webprofiler_tool\Functional;

use Drupal\Core\Session\AccountInterface;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests how an agent profiles a page with the WebProfiler tools.
 *
 * @group webprofiler
 */
#[Group('webprofiler')]
#[RunTestsInSeparateProcesses]
final class AgentWorkflowTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['webprofiler'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Tests enabling a collector, loading a page and reading its profile.
   */
  public function testProfilesAPage(): void {
    $info = $this->container->get('extension.list.module')->get('tool')->info;
    if (($info['core_incompatible'] ?? FALSE) === TRUE) {
      self::markTestSkipped('Tool API does not support this Drupal core version.');
    }

    $this->container->get('module_installer')->install(['webprofiler_tool']);
    $this->rebuildContainer();

    $agent = $this->drupalCreateUser(['access webprofiler']);

    $this->runTool('webprofiler_configure_collectors', ['enable' => ['cache', 'database']], $agent);

    $this->drupalGet('user/login');
    $token = $this->getSession()->getResponseHeader('X-Debug-Token');
    self::assertNotEmpty($token, 'The response carries the profile token.');

    $summary = $this->waitForProfile($token, $agent);
    self::assertStringEndsWith('/user/login', $summary['url']);
    self::assertSame(200, $summary['status_code']);
    self::assertContains('cache', $summary['collectors']);
    self::assertGreaterThan(0, $summary['metrics']['database']['query_count']);
    self::assertArrayHasKey('misses', $summary['metrics']['cache']);

    $queries = $this->runTool('webprofiler_database_queries', ['token' => $token, 'limit' => 5], $agent);
    self::assertSame($summary['metrics']['database']['query_count'], $queries['query_count']);
    self::assertNotEmpty($queries['queries']);
    self::assertNotSame('', $queries['queries'][0]['caller']);
  }

  /**
   * Runs a tool as an account and returns its outputs.
   *
   * @param string $tool_id
   *   The ID of the tool to run.
   * @param array<string, mixed> $values
   *   The input values, keyed by name.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account that runs the tool.
   *
   * @return array<string, mixed>
   *   The outputs, keyed by name.
   */
  private function runTool(string $tool_id, array $values, AccountInterface $account): array {
    $invocation = $this->container->get('tool.runner')->run($tool_id, $values, account: $account);
    self::assertTrue($invocation->getResult()->isSuccess(), (string) $invocation->getResult()->getMessage());

    return $invocation->getFormattedResult()->getContextValues();
  }

  /**
   * Returns the summary of a profile once it is stored.
   *
   * The profile is written after the response is sent, so it may not exist
   * yet when the page has loaded.
   *
   * @param string $token
   *   The profile token.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account that reads the profile.
   *
   * @return array<string, mixed>
   *   The outputs of the profile summary tool, keyed by name.
   */
  private function waitForProfile(string $token, AccountInterface $account): array {
    $runner = $this->container->get('tool.runner');
    for ($attempt = 0; $attempt < 50; $attempt++) {
      $result = $runner->run('webprofiler_profile_summary', ['token' => $token], account: $account);
      if ($result->getResult()->isSuccess()) {
        return $result->getFormattedResult()->getContextValues();
      }
      \usleep(100_000);
    }

    self::fail(\sprintf('The profile %s was not stored.', $token));
  }

}
