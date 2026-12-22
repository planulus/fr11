/**
 * @file
 * The speech to speech explorer: show what belongs to the picked task.
 */

((Drupal, once) => {
  'use strict';

  /**
   * Shows the settings, hints and run button of the picked task.
   *
   * @param {HTMLFormElement} form
   *   The explorer form.
   */
  const showTask = (form) => {
    const picked = form.querySelector('input[name="task"]:checked');
    const task = picked ? picked.value : 'voice';
    form.querySelectorAll('[data-aie-sts-for]').forEach((element) => {
      element.hidden = element.dataset.aieStsFor !== task;
    });
    // Retry presses the first run button of the explorer.
    const button = form.querySelector(`[data-aie-run-submit][data-aie-sts-for="${task}"]`);
    if (button && button.parentElement.firstElementChild !== button) {
      button.parentElement.prepend(button);
    }
  };

  Drupal.behaviors.aieSpeechToSpeechTask = {
    attach(context) {
      once('aie-sts-task', 'input[name="task"]', context).forEach((radio) => {
        radio.addEventListener('change', () => showTask(radio.form));
      });
      // The model settings are replaced when another model is picked.
      const forms = new Set(once('aie-sts-for', '[data-aie-sts-for]', context).map((element) => element.closest('form')));
      forms.forEach((form) => {
        if (form) {
          showTask(form);
        }
      });
    },
  };
})(Drupal, once);
