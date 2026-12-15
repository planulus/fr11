import { expect, test as base, type Page } from '@playwright/test';

// Read-only checks of the admin listings: each page loads without errors, has
// the expected title, and shows status, workflow and date cells the same way.
// Nothing is seeded and nothing is clicked except sort headers and pagers.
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

const LISTINGS: ReadonlyArray<readonly [string, string]> = [
  ['/admin/flowdrop/workflows', 'Workflows'],
  ['/admin/flowdrop/pipelines', 'Pipelines'],
  ['/admin/flowdrop/jobs', 'Jobs'],
  ['/admin/flowdrop/sessions', 'Sessions'],
  ['/admin/flowdrop/snapshots', 'Snapshots'],
  ['/admin/flowdrop/interrupts', 'My pending interrupts'],
  ['/admin/flowdrop/triggers', 'Triggers'],
  ['/admin/flowdrop/config/node-types', 'Node types'],
  ['/admin/flowdrop/config/categories', 'Node categories'],
  ['/admin/flowdrop/config/port-shapes', 'Port shapes'],
  ['/admin/flowdrop/config/trusted-publishers', 'Trusted publishers'],
  ['/admin/flowdrop/structure/job-types', 'Job types'],
  ['/admin/flowdrop/structure/pipeline-types', 'Pipeline types'],
  ['/admin/flowdrop/stategraph/checkpoints', 'Checkpoints'],
];

const TIMESTAMP = /\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/;

// Data rows of the first table: the "no items" placeholder row is left out.
async function rowCount(page: Page): Promise<number> {
  return page.locator('table tbody tr:not(:has(td.empty))').count();
}

// The cells under the column whose header text starts with `name`, or null
// when the table has no such column.
async function columnCells(page: Page, name: string): Promise<Locator | null> {
  const headers = await page.locator('table thead th').allInnerTexts();
  const index = headers.findIndex((h) => h.trim().split('\n')[0].trim() === name);
  if (index < 0) {
    return null;
  }
  return page.locator(`table tbody tr:not(:has(td.empty)) td:nth-child(${index + 1})`);
}

type Locator = ReturnType<Page['locator']>;

async function checkPage(page: Page, path: string, h1: string | null): Promise<void> {
  const response = await page.goto(path);
  expect(response?.status(), `${path} status`).toBeLessThan(400);
  if (h1 !== null) {
    await expect(page.locator('h1')).toHaveText(h1);
    // The page title (the breadcrumb and menu source) carries the same words.
    expect(await page.title(), `${path} <title>`).toMatch(
      new RegExp(`^${h1.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}\\b`),
    );
  } else {
    await expect(page.locator('h1').first()).toBeVisible();
  }

  if ((await rowCount(page)) === 0) {
    return;
  }

  const status = await columnCells(page, 'Status');
  if (status) {
    for (const cell of await status.all()) {
      await expect(cell.locator('.fd-pill').first(), `${path} status cell`).toBeVisible();
    }
  }

  const workflow = await columnCells(page, 'Workflow');
  if (workflow) {
    for (const cell of await workflow.all()) {
      const text = (await cell.innerText()).trim();
      const links = cell.locator('a');
      if ((await links.count()) > 0) {
        const href = await links.first().getAttribute('href');
        expect(href, `${path} workflow link`).toMatch(/\/editor$/);
      } else if (text !== '—') {
        await expect(cell.locator('.fd-pill'), `${path} workflow cell "${text}"`).toHaveText(
          'Deleted',
        );
      }
    }
  }

  // Cell text only: aria-label and title attributes may hold timestamps. The
  // Label and Name columns are skipped: a label is data a person or a trigger
  // chose (a cron trigger names its pipelines "... <timestamp>"), not a date
  // the listing formats.
  const headers = (await page.locator('table thead th').allInnerTexts()).map(
    (h) => h.trim().split('\n')[0].trim(),
  );
  const skip = new Set(headers.flatMap((h, i) => (h === 'Label' || h === 'Name' ? [i] : [])));
  for (const row of await page.locator('table tbody tr').all()) {
    const cells = await row.locator('td').allInnerTexts();
    cells.forEach((text, i) => {
      if (!skip.has(i)) {
        expect(text, `${path} cell text`).not.toMatch(TIMESTAMP);
      }
    });
  }
}

test.describe('listing pages', () => {
  for (const [path, h1] of LISTINGS) {
    test(`${path} renders as "${h1}" with consistent cells`, async ({ page }) => {
      await checkPage(page, path, h1);
    });
  }
});

// The first workflow id that a list links to in its Workflow column.
async function firstWorkflowId(page: Page, path: string): Promise<string | null> {
  await page.goto(path);
  const links = await page
    .locator('table tbody td a[href$="/editor"]')
    .evaluateAll((els) => els.map((e) => e.getAttribute('href') ?? ''));
  for (const href of links) {
    const m = href.match(/\/admin\/flowdrop\/workflows\/([^/]+)\/editor$/);
    if (m) {
      return m[1];
    }
  }
  return null;
}

test.describe('workflow-scoped listings', () => {
  test('a workflow with pipelines lists them', async ({ page }) => {
    const id = await firstWorkflowId(page, '/admin/flowdrop/pipelines');
    test.skip(id === null, 'No pipeline on this site links to a workflow');
    await checkPage(page, `/admin/flowdrop/workflows/${id}/pipelines`, null);
  });

  test('a workflow with sessions lists them', async ({ page }) => {
    const id = await firstWorkflowId(page, '/admin/flowdrop/sessions');
    test.skip(id === null, 'No session on this site links to a workflow');
    await checkPage(page, `/admin/flowdrop/workflows/${id}/session`, null);
  });
});

test.describe('paging and sorting', () => {
  test('node types page 2 renders rows', async ({ page }) => {
    await page.goto('/admin/flowdrop/config/node-types');
    test.skip(
      (await rowCount(page)) < 50,
      'Fewer than 51 node types on this site, so there is no second page',
    );
    const first = await page.locator('table tbody tr').first().innerText();
    await checkPage(page, '/admin/flowdrop/config/node-types?page=1', 'Node types');
    expect(await rowCount(page)).toBeGreaterThan(0);
    expect(await page.locator('table tbody tr').first().innerText()).not.toBe(first);
  });

  test('a sortable header reorders and keeps rendering', async ({ page }) => {
    await page.goto('/admin/flowdrop/config/node-types');
    const labels = async (): Promise<string[]> =>
      (await (await columnCells(page, 'Label'))!.allInnerTexts()).map((t) => t.trim());
    const before = await labels();
    expect(before.length).toBeGreaterThan(1);

    await page.locator('table thead th a', { hasText: 'Label' }).first().click();
    await expect(page.locator('h1')).toHaveText('Node types');
    expect(await rowCount(page)).toBeGreaterThan(0);
    const after = await labels();
    expect(after).not.toEqual(before);
    const collator = new Intl.Collator('en', { sensitivity: 'base' });
    const sorted = [...after].sort((a, b) => collator.compare(a, b));
    const reversed = [...sorted].reverse();
    // Ascending or descending, depending on the default order that was swapped.
    expect([sorted, reversed]).toContainEqual(after);
  });
});

test('/pipelines/{id}/jobs redirects to the pipeline page', async ({ page }) => {
  await page.goto('/admin/flowdrop/pipelines');
  const hrefs = await page
    .locator('table tbody td a')
    .evaluateAll((els) => els.map((e) => e.getAttribute('href') ?? ''));
  const href = hrefs.find((h) => /^\/admin\/flowdrop\/pipelines\/\d+$/.test(h));
  test.skip(!href, 'No pipeline on this site');
  const response = await page.goto(`${href}/jobs`);
  expect(response?.status()).toBeLessThan(400);
  expect(new URL(page.url()).pathname).toBe(href);
});
