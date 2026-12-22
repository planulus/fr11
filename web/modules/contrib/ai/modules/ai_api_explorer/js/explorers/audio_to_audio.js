/**
 * @file
 * The audio to audio explorer: the run button and hint follow the task.
 */

((Drupal, once) => {
  'use strict';

  /**
   * Parses JSON from a data attribute.
   *
   * @param {string|undefined} value
   *   The attribute value.
   *
   * @return {object}
   *   The parsed object, or an empty one.
   */
  const parse = (value) => {
    try {
      const data = JSON.parse(value || '{}');
      return data && typeof data === 'object' ? data : {};
    }
    catch (error) {
      return {};
    }
  };

  // The button keeps its name, so Drupal still knows it was pressed; the
  // server reads the task from the radios, not from the label.
  Drupal.behaviors.aieAtaTask = {
    attach(context) {
      once('aie-ata-task', '[data-aie-ata-tasks]', context).forEach((group) => {
        const form = group.closest('form');
        const tasks = parse(group.dataset.aieAtaTasks);
        if (!form) {
          return;
        }
        const update = () => {
          const checked = group.querySelector('input[type="radio"]:checked');
          const task = checked ? tasks[checked.value] : null;
          if (!task) {
            return;
          }
          const hint = form.querySelector('[data-aie-ata-hint]');
          if (hint) {
            hint.textContent = task.hint;
          }
          form.querySelectorAll('[data-aie-run-submit]').forEach((button) => {
            button.value = task.action;
            button.dataset.aieRunLabel = task.running;
          });
        };
        group.addEventListener('change', update);
        update();
      });
    },
  };
})(Drupal, once);
