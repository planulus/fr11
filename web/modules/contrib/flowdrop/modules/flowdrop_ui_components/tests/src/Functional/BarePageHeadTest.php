<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ui_components\Functional;

use Drupal\Core\Url;
use Drupal\flowdrop_workflow\Entity\FlowDropWorkflow;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the bare editor page ships a well-formed <head>.
 *
 * Core replaces `<head-placeholder>` only when the response attaches a
 * non-empty `html_head`. A leaked placeholder tag is an unknown element that
 * ends `<head>` early, so the browser parses every stylesheet into `<body>` —
 * after the skin `<style>` the FlowDrop library appends to `document.head` —
 * and no UI theme can win the cascade. These assertions pin the HTML shape,
 * which nothing below the response level can see.
 *
 * @group flowdrop_ui_components
 */
#[Group('flowdrop_ui_components')]
#[RunTestsInSeparateProcesses]
class BarePageHeadTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_workflow', 'flowdrop_ui_components'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $workflow = \Drupal::entityTypeManager()->getStorage('flowdrop_workflow')->create([
      'id' => 'bare_page_head_test',
      'label' => 'Bare page head test',
    ]);
    \assert($workflow instanceof FlowDropWorkflow);
    $workflow->save();
    $this->drupalLogin($this->drupalCreateUser([
      'administer flowdrop',
      'edit flowdrop_workflow',
    ]));
  }

  /**
   * No placeholder leaks, and every stylesheet sits inside <head>.
   */
  public function testHeadIsWellFormed(): void {
    $this->drupalGet(Url::fromRoute('flowdrop.workflow.editor', [
      'flowdrop_workflow' => 'bare_page_head_test',
    ]));
    $assert = $this->assertSession();
    $assert->statusCodeEquals(200);

    $html = $this->getSession()->getPage()->getContent();
    foreach (['head', 'css', 'js', 'js-bottom'] as $token) {
      $this->assertStringNotContainsString("<$token-placeholder", $html, "The $token placeholder must be replaced.");
    }

    $head_end = strpos($html, '</head>');
    $this->assertNotFalse($head_end, 'The document has a <head>.');
    $head = substr($html, 0, $head_end);

    // The page's own head tags were attached as html_head; the charset must
    // lead so the parser never re-decodes.
    $this->assertMatchesRegularExpression('/<head>\s*<meta charset="utf-8"/', $head);
    $this->assertStringContainsString('name="viewport"', $head);
    $this->assertStringContainsString('rel="icon"', $head);

    // The FlowDrop bundle CSS is the stylesheet the skin <style> must outrank,
    // so it has to be inside <head>. No stylesheet may follow </head>.
    $this->assertStringContainsString('lib/flowdrop/build/flowdrop.css', $head);
    $this->assertStringNotContainsString('<link rel="stylesheet"', substr($html, $head_end));
  }

}
