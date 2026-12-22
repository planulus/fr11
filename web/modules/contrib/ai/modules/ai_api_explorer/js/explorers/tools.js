/**
 * @file
 * The tools explorer: search the tools, short groups, output views.
 *
 * - The search field filters the tool list and opens groups with matches.
 * - Long groups show their first rows and a "Show more" button.
 * - Output cards show the rest of a long table. The switch between the
 *   table and the raw output is ExplorerUi::viewSwitch().
 */

((Drupal, once) => {
  'use strict';

  // Rows a group shows before "Show more"; a group only a little longer
  // shows all of its rows.
  const groupRows = 5;
  const groupSlack = 2;

  /**
   * Shows the first rows of a group, the picked tool and a "Show more" button.
   *
   * @param {HTMLElement} group
   *   The details element of a group.
   */
  const collapseGroup = (group) => {
    const rows = [...group.querySelectorAll('[data-aie-tools-row]')];
    group.querySelector('[data-aie-tools-show]')?.remove();
    const hidden = rows.length > groupRows + groupSlack
      ? rows.filter((row, index) => index >= groupRows && !row.querySelector('input:checked'))
      : [];
    rows.forEach((row) => {
      row.hidden = hidden.includes(row);
    });
    if (!hidden.length) {
      return;
    }
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'aie-tools__link aie-tools__show';
    button.dataset.aieToolsShow = '';
    button.textContent = Drupal.formatPlural(hidden.length, 'Show 1 more', 'Show @count more');
    button.addEventListener('click', () => {
      hidden.forEach((row) => {
        row.hidden = false;
      });
      hidden[0].querySelector('input')?.focus();
      button.remove();
    });
    group.querySelector('.aie-tools__rows').appendChild(button);
  };

  Drupal.behaviors.aieToolsList = {
    attach(context) {
      once('aie-tools-list', '[data-aie-tools-groups]', context).forEach((list) => {
        const groups = [...list.querySelectorAll('[data-aie-tools-group]')];
        const opened = new Map(groups.map((group) => [group, group.open]));
        groups.forEach(collapseGroup);

        const form = list.closest('form');
        const search = form?.querySelector('[data-aie-tools-search]');
        if (!search) {
          return;
        }
        const empty = form.querySelector('[data-aie-tools-empty]');
        const emptyQuery = empty?.querySelector('[data-aie-tools-empty-query]');
        // The line is said once the typing stops, with the query as it is
        // then: Drupal.announce() reads every call, so each key would add a
        // sentence. Nothing is said if a tool matches again by then.
        let said = '';
        const announce = Drupal.debounce(() => {
          const typed = search.value.trim();
          if (empty.hidden || typed === said) {
            return;
          }
          said = typed;
          // Drupal.announce() writes its text as HTML, so the query goes
          // through the placeholder, which escapes it.
          Drupal.announce(Drupal.t('No tools match @query.', { '@query': typed }));
        }, 200);

        search.addEventListener('input', () => {
          const typed = search.value.trim();
          const query = typed.toLowerCase();
          groups.forEach((group) => {
            if (query === '') {
              group.hidden = false;
              group.open = opened.get(group);
              collapseGroup(group);
              return;
            }
            group.querySelector('[data-aie-tools-show]')?.remove();
            let matches = 0;
            group.querySelectorAll('[data-aie-tools-row]').forEach((row) => {
              const match = row.dataset.aieToolsRow.includes(query);
              row.hidden = !match;
              matches += match ? 1 : 0;
            });
            group.hidden = matches === 0;
            group.open = matches > 0;
          });
          if (!empty) {
            return;
          }
          const nothing = query !== '' && !groups.some((group) => !group.hidden);
          if (emptyQuery) {
            emptyQuery.textContent = typed;
          }
          empty.hidden = !nothing;
          if (!nothing) {
            said = '';
          }
          announce();
        });
      });
    },
  };

  Drupal.behaviors.aieToolsOutput = {
    attach(context) {
      once('aie-tools-output', '[data-aie-tools-output]', context).forEach((output) => {
        const more = output.querySelector('[data-aie-tools-more]');
        if (more) {
          more.addEventListener('click', () => {
            const open = more.getAttribute('aria-expanded') !== 'true';
            more.setAttribute('aria-expanded', open ? 'true' : 'false');
            more.textContent = open ? more.dataset.aieToolsLess : more.dataset.aieToolsLabel;
            output.querySelectorAll('[data-aie-tools-extra]').forEach((row) => {
              row.hidden = !open;
            });
          });
        }
      });
    },
  };
})(Drupal, once);
