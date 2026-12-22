/**
 * @file
 * The summarize explorer: instruction presets.
 */

((Drupal, once) => {
  'use strict';

  Drupal.behaviors.aieSummarizePresets = {
    attach(context) {
      once('aie-summarize-presets', '[data-aie-summarize-presets]', context).forEach((group) => {
        const form = group.closest('form');
        const field = form ? form.querySelector('textarea[name="instructions"]') : null;
        if (!field) {
          return;
        }
        const buttons = group.querySelectorAll('[data-aie-summarize-preset]');
        // A preset shows as pressed while the instructions are its text.
        const update = () => {
          buttons.forEach((button) => {
            button.setAttribute('aria-pressed', field.value.trim() === button.dataset.aieSummarizePreset ? 'true' : 'false');
          });
        };
        buttons.forEach((button) => {
          button.addEventListener('click', () => {
            field.value = button.dataset.aieSummarizePreset;
            field.dispatchEvent(new Event('input', { bubbles: true }));
          });
        });
        field.addEventListener('input', update);
        group.hidden = false;
        update();
      });
    },
  };
})(Drupal, once);
