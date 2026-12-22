/**
 * @file
 * The object detection explorer: the value of the minimum confidence.
 */

((Drupal, once) => {
  'use strict';

  Drupal.behaviors.aieObjectDetectionMin = {
    attach(context) {
      once('aie-od-min', '[data-aie-od-min]', context).forEach((range) => {
        const output = range.closest('.form-item').querySelector('[data-aie-od-min-value]');
        if (!output) {
          return;
        }
        const update = () => {
          output.textContent = Number(range.value).toFixed(2);
        };
        range.addEventListener('input', update);
        update();
      });
    },
  };
})(Drupal, once);
