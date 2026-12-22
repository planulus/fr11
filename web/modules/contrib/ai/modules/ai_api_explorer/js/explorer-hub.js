/**
 * @file
 * Search and filters on the list of AI API Explorers.
 */

((Drupal, once) => {
  'use strict';

  Drupal.behaviors.aieHub = {
    attach(context) {
      once('aie-hub', '[data-aie-hub]', context).forEach((hub) => {
        const search = hub.querySelector('[data-aie-hub-search]');
        const ready = hub.querySelector('[data-aie-hub-ready]');
        const filters = hub.querySelectorAll('[data-aie-hub-filter]');
        const empty = hub.querySelector('[data-aie-hub-empty]');
        let group = 'all';

        const apply = () => {
          const words = search.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
          let shown = 0;
          hub.querySelectorAll('[data-aie-hub-group]').forEach((section) => {
            let count = 0;
            section.querySelectorAll('[data-aie-hub-card]').forEach((card) => {
              const match = (group === 'all' || section.dataset.aieHubGroup === group)
                && (!ready.checked || card.dataset.ready === '1')
                && words.every((word) => card.dataset.search.includes(word));
              card.hidden = !match;
              count += match ? 1 : 0;
            });
            section.hidden = count === 0;
            section.querySelector('[data-aie-hub-count]').textContent = count;
            shown += count;
          });
          empty.hidden = shown > 0;
        };

        search.addEventListener('input', apply);
        ready.addEventListener('change', apply);
        filters.forEach((button) => {
          button.addEventListener('click', () => {
            group = button.dataset.aieHubFilter;
            filters.forEach((other) => other.setAttribute('aria-pressed', other === button ? 'true' : 'false'));
            apply();
          });
        });
      });
    },
  };
})(Drupal, once);
