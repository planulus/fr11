import { expect, test as base, type Page } from '@playwright/test';
import { execSync } from 'node:child_process';

// Every test collects the page errors and console errors it causes, and fails
// when there are any, so an error thrown during a click, a search or a toggle
// is not lost.
const test = base.extend<{ pageErrors: string[] }>({
  pageErrors: [
    async ({ page }, use) => {
      const errors: string[] = [];
      page.on('pageerror', (e) => errors.push(`pageerror: ${e.message}`));
      page.on('console', (m) => {
        if (m.type() === 'error') {
          errors.push(`console: ${m.text()}`);
        }
      });
      await use(errors);
      expect(errors).toEqual([]);
    },
    { auto: true },
  ],
});

// Seeds its own job, so it does not depend on whatever runs the dev site has:
// a completed job whose output holds a nested list, an empty list, a Markdown
// string with a <script> in it, and a *_us number. It is deleted afterwards.
const OUTPUT = {
  title: 'Hello',
  items: [
    { name: 'alpha', n: 1 },
    { name: 'beta', n: 2 },
  ],
  empty_list: [],
  doc: '# Heading\n\nSome **bold** text and <script>window.__xss=1</script> here.\n\n- one\n- two',
  duration_us: 7960,
};

let jobId = '';
// A failed job with an error message, for the no-JavaScript test.
let failedJobId = '';
// A pipeline with a two-iteration loop, for the timeline tests.
let pipelineId = '';
let timelineJobIds: string[] = [];

function drush(php: string): string {
  const encoded = Buffer.from(php).toString('base64');
  return execSync(`ddev drush ev "eval(base64_decode('${encoded}'));"`, {
    encoding: 'utf8',
  }).trim();
}

test.beforeAll(() => {
  const output = JSON.stringify(OUTPUT);
  jobId = drush(
    `$job = \\Drupal::entityTypeManager()->getStorage('flowdrop_job')->create([` +
      `'bundle' => 'default', 'label' => 'E2E inspector', 'node_type_id' => 'text_output',` +
      `'status' => 'completed', 'input_data' => '[]',` +
      `'output_data' => ${JSON.stringify(output)},` +
      `'metadata' => '{"node_id":"e2e.inspector.1"}']); $job->save(); echo $job->id();`,
  );
  expect(jobId).toMatch(/^\d+$/);

  failedJobId = drush(
    `$job = \\Drupal::entityTypeManager()->getStorage('flowdrop_job')->create([` +
      `'bundle' => 'default', 'label' => 'E2E failed', 'node_type_id' => 'text_output',` +
      `'status' => 'failed', 'input_data' => '{"q":"in"}', 'output_data' => '{"a":"out"}',` +
      `'error_message' => 'E2E boom',` +
      `'metadata' => '{"node_id":"e2e.failed.1","config":{"c":"cfg"}}']); $job->save(); echo $job->id();`,
  );
  expect(failedJobId).toMatch(/^\d+$/);

  // Jobs of a looped run: an input, two iterations of a model step, a tool
  // call under the first, and an output after the loop.
  const jobs = [
    ['Input', 'e2e.input.1', 'completed', { execution_order: 1, execution_time_us: 1000 }],
    ['Reason #1', 'e2e.reason.1', 'completed', { execution_order: 2, execution_time_us: 5000, loops: { 'e2e.loop.1': 0 }, node_type_id: 'flowdrop_node_processor_reason' }],
    ['Search', 'e2e.search.1', 'completed', { execution_order: 3, execution_time_us: 2000, loops: { 'e2e.loop.1': 0 }, tool_invocation: true, invoked_by: 'e2e.reason.1' }],
    ['Reason #2', 'e2e.reason.1', 'completed', { execution_order: 4, execution_time_us: 4000, loops: { 'e2e.loop.1': 1 }, node_type_id: 'flowdrop_node_processor_reason' }],
    ['Output', 'e2e.output.1', 'completed', { execution_order: 9, execution_time_us: 1000 }],
  ] as const;
  const ids = drush(
    `$s = \\Drupal::entityTypeManager()->getStorage('flowdrop_job'); $ids = [];` +
      `foreach (json_decode(${JSON.stringify(JSON.stringify(jobs))}, TRUE) as [$label, $node, $status, $meta]) {` +
      `$meta['node_id'] = $node;` +
      `$j = $s->create(['bundle' => 'default', 'label' => $label, 'node_type_id' => 'text_output', 'status' => $status,` +
      `'input_data' => '[]', 'output_data' => json_encode(['said' => $label]), 'metadata' => json_encode($meta)]);` +
      `$j->save(); $ids[] = $j->id(); }` +
      `$p = \\Drupal::entityTypeManager()->getStorage('flowdrop_pipeline')->create(['bundle' => 'default', 'label' => 'E2E timeline', 'status' => 'completed', 'job_id' => $ids]);` +
      `$p->save(); echo $p->id() . ',' . implode(',', $ids);`,
  ).split(',');
  pipelineId = ids[0];
  timelineJobIds = ids.slice(1);
  expect(pipelineId).toMatch(/^\d+$/);
});

test.afterAll(() => {
  if (pipelineId) {
    drush(
      `$p = \\Drupal::entityTypeManager()->getStorage('flowdrop_pipeline')->load(${pipelineId}); if ($p) { $p->delete(); } ` +
        `$s = \\Drupal::entityTypeManager()->getStorage('flowdrop_job'); ` +
        `foreach ([${timelineJobIds.join(',')}] as $id) { $j = $s->load($id); if ($j) { $j->delete(); } }`,
    );
  }
  for (const id of [jobId, failedJobId]) {
    if (id) {
      drush(
        `$s = \\Drupal::entityTypeManager()->getStorage('flowdrop_job'); ` +
          `$j = $s->load(${id}); if ($j) { $j->delete(); }`,
      );
    }
  }
});

// The inspector opens on Input; the fixture's data under test is its output.
async function open(page: Page): Promise<void> {
  await page.goto(`/admin/flowdrop/jobs/${jobId}`);
  await expect(page.locator('.fd-inspector--enhanced')).toBeVisible();
  await page.getByRole('tab', { name: 'Output' }).click();
}

test('the inspector lists Input first and opens on it', async ({ page }) => {
  await page.goto(`/admin/flowdrop/jobs/${jobId}`);
  const tabs = page.getByRole('tab');
  await expect(tabs.first()).toHaveText('Input');
  await expect(tabs.nth(1)).toHaveText('Output');
  await expect(page.getByRole('tab', { name: 'Input' })).toHaveAttribute('aria-selected', 'true');
});

test('the tree opens and closes', async ({ page }) => {
  await open(page);
  const items = page.locator('.fd-inspector__row[data-path="items"]');
  const first = page.locator('.fd-inspector__row[data-path="items[0]"]');
  await expect(items.locator('.fd-inspector__caret')).toHaveAttribute(
    'aria-expanded',
    'true',
  );
  await expect(first).toBeVisible();
  // The caret is named by its key, and aria-expanded carries the state.
  await expect(items.locator('.fd-inspector__caret')).toHaveAccessibleName('items');

  await items.locator('.fd-inspector__caret').click();
  await expect(first).toHaveCount(0);
  await expect(items.locator('.fd-inspector__caret')).toHaveAttribute(
    'aria-expanded',
    'false',
  );

  await items.locator('.fd-inspector__caret').click();
  await expect(first).toBeVisible();
});

test('search narrows the tree and counts matches', async ({ page }) => {
  await open(page);
  await page.getByLabel('Search data').fill('beta');
  await expect(page.locator('.fd-inspector__hits')).toHaveText('1 match');
  await expect(
    page.locator('.fd-inspector__row[data-path="items[1].name"]'),
  ).toBeVisible();
  await expect(page.locator('.fd-inspector__row[data-path="title"]')).toHaveCount(0);
  await expect(page.locator('.fd-inspector__row[data-path="items[0]"]')).toHaveCount(0);

  await page.getByLabel('Search data').fill('nothing-like-this');
  await expect(page.locator('.fd-inspector__hits')).toHaveText('No matches');
});

test('a search that matches a container key shows what is under it', async ({ page }) => {
  await open(page);
  await page.getByLabel('Search data').fill('items');
  await expect(page.locator('.fd-inspector__hits')).toHaveText('1 match');
  await expect(page.locator('.fd-inspector__row[data-path="items"]')).toBeVisible();
  await expect(page.locator('.fd-inspector__row[data-path="items[0]"]')).toBeVisible();
  await expect(page.locator('.fd-inspector__row[data-path="items[1].name"]')).toBeVisible();
  await expect(page.locator('.fd-inspector__row[data-path="title"]')).toHaveCount(0);
});

test('focus stays on the control after Show and Markdown/Plain', async ({ page }) => {
  await open(page);
  const show = page.locator('.fd-inspector__row[data-path="doc"] .fd-inspector__open-text');
  await show.focus();
  await page.keyboard.press('Enter');
  await expect(page.locator('.fd-inspector__textblock')).toBeVisible();
  // Not <body>: the same control, redrawn, has focus.
  await expect(
    page.locator('.fd-inspector__row[data-path="doc"] [data-fd-act="text"]'),
  ).toBeFocused();
  expect(await page.evaluate(() => document.activeElement?.tagName)).not.toBe('BODY');

  await page.locator('[data-fd-act="mode"][data-mode="plain"]').focus();
  await page.keyboard.press('Enter');
  await expect(page.locator('.fd-inspector__tb--plain')).toBeVisible();
  await expect(page.locator('[data-fd-act="mode"][data-mode="plain"]')).toBeFocused();

  await page.locator('.fd-inspector__row[data-path="doc"] [data-fd-act="text"]').focus();
  await page.keyboard.press('Enter');
  await expect(page.locator('.fd-inspector__textblock')).toHaveCount(0);
  await expect(
    page.locator('.fd-inspector__row[data-path="doc"] [data-fd-act="text"]'),
  ).toBeFocused();
});

test.describe('without JavaScript', () => {
  test.use({ javaScriptEnabled: false });

  test('every panel shows its data, and the tab bar is hidden', async ({ page }) => {
    await page.goto(`/admin/flowdrop/jobs/${failedJobId}`);
    // Input, Output, Configuration, Metadata and Error.
    const pres = page.locator('.fd-inspector__pre');
    await expect(pres).toHaveCount(5);
    for (let i = 0; i < 5; i += 1) {
      await expect(pres.nth(i)).toBeVisible();
    }
    await expect(page.locator('.fd-inspector__pre').filter({ hasText: 'E2E boom' })).toBeVisible();
    await expect(page.locator('.fd-inspector__pre').filter({ hasText: '"q": "in"' })).toBeVisible();
    await expect(page.locator('.fd-inspector__tabs')).toBeHidden();
    await expect(page.locator('[role="tab"]')).toHaveCount(0);
    // The node ID is plain text, not a button that does nothing.
    await expect(page.locator('code.fd-run-header__id')).toHaveText('e2e.failed.1');
    await expect(page.locator('button.fd-run-header__copy')).toHaveCount(0);
  });
});

test('Raw shows an empty list as text', async ({ page }) => {
  await open(page);
  await page.getByRole('tab', { name: 'Input' }).click();
  await expect(page.locator('.fd-inspector__none')).toContainText(
    'This job received no input.',
  );
  await page.getByRole('button', { name: 'Raw' }).click();
  await expect(page.locator('.fd-inspector__raw')).toHaveText(/\[\]/);
  expect(await page.locator('.fd-inspector__raw').innerText()).toContain('[]');
});

test('Markdown renders a heading and keeps a <script> as text', async ({ page }) => {
  await open(page);
  await page.locator('.fd-inspector__row[data-path="doc"] .fd-inspector__open-text').click();
  const block = page.locator('.fd-inspector__textblock .fd-inspector__tb');
  // Headings are clamped below the page outline: # renders as h4.
  await expect(block.locator('h4')).toHaveText('Heading');
  await expect(block.locator('h1')).toHaveCount(0);
  await expect(block.locator('strong')).toHaveText('bold');
  await expect(block.locator('li')).toHaveCount(2);
  await expect(block.locator('script')).toHaveCount(0);
  await expect(block).toContainText('<script>window.__xss=1</script>');
  expect(await page.evaluate(() => (window as any).__xss)).toBeUndefined();

  await page.getByRole('button', { name: 'Plain' }).click();
  await expect(page.locator('.fd-inspector__tb--plain')).toContainText('# Heading');
});

test('copy path is reachable by keyboard', async ({ page, context }) => {
  await context.grantPermissions(['clipboard-read', 'clipboard-write']);
  await open(page);
  await page.locator('.fd-inspector__row[data-path="items"] .fd-inspector__caret').focus();
  await page.keyboard.press('Tab');
  const copyPath = page.locator(
    '.fd-inspector__row[data-path="items"] [data-fd-act="copypath"]',
  );
  await expect(copyPath).toBeFocused();
  await expect(copyPath).toBeVisible();
  await expect(copyPath).toHaveCSS('opacity', '1');
  await page.keyboard.press('Enter');
  await expect(page.locator('.fd-inspector__status')).toHaveText('Copied path items');
  expect(await page.evaluate(() => navigator.clipboard.readText())).toBe('items');
});

test('a *_us number gets a duration hint', async ({ page }) => {
  await open(page);
  await expect(
    page.locator('.fd-inspector__row[data-path="duration_us"] .fd-inspector__hint'),
  ).toHaveText('7.96 ms');
});

test('the node ID button copies the node ID', async ({ page, context }) => {
  await context.grantPermissions(['clipboard-read', 'clipboard-write']);
  await open(page);
  const copy = page.locator('.fd-run-header__copy');
  await expect(copy).toHaveText('e2e.inspector.1');
  await copy.focus();
  await page.keyboard.press('Enter');
  await expect(page.locator('.fd-run-header__copied')).toHaveText('Copied');
  expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(
    'e2e.inspector.1',
  );
});

test('the page has no action buttons', async ({ page }) => {
  await open(page);
  for (const name of ['Run again', 'Cancel', 'Resume', 'Retry', 'Delete']) {
    await expect(page.getByRole('button', { name })).toHaveCount(0);
    await expect(page.getByRole('link', { name })).toHaveCount(0);
  }
});

test.describe('the run timeline', () => {
  async function openPipeline(page: Page): Promise<void> {
    await page.goto(`/admin/flowdrop/pipelines/${pipelineId}`);
    await expect(page.locator('.fd-run-timeline')).toBeVisible();
  }

  test('groups come in order with the caption and the split', async ({ page }) => {
    await openPipeline(page);
    await expect(page.locator('.fd-run-timeline__gname')).toHaveText([
      'Before the loop',
      'Iteration 1 of 2',
      'Iteration 2 of 2',
      'After the loop',
    ]);
    await expect(page.locator('.fd-run-timeline__caption')).toContainText(
      'Representational, not exact',
    );
    await expect(page.locator('.fd-run-timeline__split')).toBeVisible();
    // The tool call is nested under the model step that made it.
    await expect(
      page.locator('.fd-run-timeline__rows--calls .fd-run-timeline__label'),
    ).toHaveText(['Search']);
  });

  test('a group collapses and expands from the keyboard', async ({ page }) => {
    await openPipeline(page);
    const group = page.locator('details.fd-run-timeline__group').nth(1);
    const header = group.locator('summary');
    const row = group.locator('.fd-run-timeline__row').first();
    await expect(row).toBeVisible();
    await header.focus();
    await page.keyboard.press('Enter');
    await expect(group).not.toHaveAttribute('open', '');
    await expect(row).toBeHidden();
    await page.keyboard.press('Enter');
    await expect(group).toHaveAttribute('open', '');
    await expect(row).toBeVisible();
  });
});

// The session page reads a real session rather than seeding one: session 1072
// on the dev site is a ReAct run with one turn, one run, tools and a long
// reply. The test only reads it, and skips where the session does not exist.
test.describe('the session page', () => {
  const SESSION_ID = 1072;

  async function openSession(page: Page): Promise<void> {
    const response = await page.goto(`/admin/flowdrop/sessions/${SESSION_ID}`);
    test.skip(
      response?.status() === 404,
      `Session ${SESSION_ID} is not on this site`,
    );
    await expect(page.locator('.fd-transcript')).toBeVisible();
  }

  test('renders the transcript', async ({ page }) => {
    await openSession(page);
    await expect(page.locator('.fd-transcript__title').first()).toHaveText('Turn 1');
    await expect(page.locator('.fd-transcript__bubble--user').first()).toBeVisible();
    await expect(page.locator('.fd-transcript .fd-run-card').first()).toBeVisible();
    await expect(page.locator('.fd-transcript__tools-label').first()).toHaveText('Tools called');
    await expect(page.locator('.fd-transcript__bubble--reply').first()).toBeVisible();
    // The page is read-only.
    for (const name of ['Resume', 'Cancel', 'Retry', 'Answer']) {
      await expect(page.getByRole('button', { name })).toHaveCount(0);
    }
  });

  test('"Show inputs" opens an inspector', async ({ page }) => {
    await openSession(page);
    const details = page.locator('details.fd-transcript__inputs').first();
    await expect(details).not.toHaveAttribute('open', '');
    await details.locator('summary').click();
    await expect(details).toHaveAttribute('open', '');
    await expect(details.getByRole('tab', { name: 'Inputs' })).toBeVisible();
  });

  test('"Show all" expands a long reply', async ({ page }) => {
    await openSession(page);
    const bubble = page.locator('.fd-transcript__bubble--reply').first();
    const more = page.locator('[data-fd-more]').first();
    test.skip(await more.isHidden(), 'The reply is not clamped');
    await expect(more).toHaveText('Show all');
    await expect(more).toHaveAttribute('aria-expanded', 'false');
    const clamped = (await bubble.boundingBox())?.height ?? 0;
    await more.click();
    // One fixed label; the expanded state is read from aria-expanded.
    await expect(more).toHaveText('Show all');
    await expect(more).toHaveAttribute('aria-expanded', 'true');
    expect((await bubble.boundingBox())?.height ?? 0).toBeGreaterThan(clamped);
    await more.click();
    await expect(more).toHaveAttribute('aria-expanded', 'false');
  });

  test('reply headings stay below the page outline', async ({ page }) => {
    await openSession(page);
    const levels = await page
      .locator('.fd-transcript__md--rendered :is(h1, h2, h3, h4, h5, h6)')
      .evaluateAll((els) => els.map((e) => Number(e.tagName.slice(1))));
    for (const level of levels) {
      expect(level).toBeGreaterThanOrEqual(4);
    }
  });

  test('a turn title is a heading', async ({ page }) => {
    await openSession(page);
    await expect(
      page.locator('h3.fd-transcript__title').first(),
    ).toHaveText('Turn 1');
  });
});

// Skips the test when a page the dev site may not have answers 404. It asks
// with page.request, which logs nothing to the page console: navigating to the
// 404 would log "Failed to load resource", and pageErrors would fail the test
// before the skip took effect.
async function skipIfMissing(page: Page, path: string, label: string): Promise<void> {
  const response = await page.request.get(path);
  test.skip(response.status() === 404, `${label} is not on this site`);
}

// The snapshot page reads real snapshots: 2764 is a StateGraph loop snapshot
// with no run link, 2768 a synchronous one linked to its jobs. Both are only
// read, and each test skips where the snapshot does not exist.
test.describe('the snapshot page', () => {
  async function openSnapshot(page: Page, id: number): Promise<void> {
    const path = `/admin/flowdrop/snapshots/${id}`;
    await skipIfMissing(page, path, `Snapshot ${id}`);
    await page.goto(path);
    await expect(page.locator('.fd-snapshot')).toBeVisible();
  }

  test('2764 groups its nodes by iteration and shows where it stopped', async ({ page }) => {
    await openSnapshot(page, 2764);
    const heads = page.locator('.fd-node-state-list__ghead .fd-run-rows__gname');
    await expect(heads.first()).toBeVisible();
    expect(await heads.allTextContents()).toEqual(
      expect.arrayContaining([expect.stringMatching(/^Iteration 1 of \d+$/)]),
    );
    await expect(page.locator('.fd-node-state-list__chip--current')).toHaveText('stopped here');
  });

  test('2768 links its nodes to their jobs', async ({ page }) => {
    await openSnapshot(page, 2768);
    const links = page.locator('a.fd-node-state-list__job');
    await expect(links.first()).toBeVisible();
    expect(await links.first().getAttribute('href')).toMatch(/\/admin\/flowdrop\/jobs\/\d+/);
  });
});

// At 400 px the page container must not be wider than the viewport. Gin's own
// breadcrumb overflow is out of scope, so the container is measured, not the
// document.
test.describe('narrow screens', () => {
  test.use({ viewport: { width: 400, height: 900 } });

  for (const [label, path, container] of [
    ['session 1072', '/admin/flowdrop/sessions/1072', '.fd-session'],
    ['snapshot 2764', '/admin/flowdrop/snapshots/2764', '.fd-snapshot'],
  ] as const) {
    test(`${label} does not scroll sideways`, async ({ page }) => {
      await skipIfMissing(page, path, label);
      await page.goto(path);
      const box = page.locator(container);
      await expect(box).toBeVisible();
      const [scroll, client] = await box.evaluate((el) => [el.scrollWidth, el.clientWidth]);
      expect(scroll).toBeLessThanOrEqual(client + 1);
    });
  }
});
