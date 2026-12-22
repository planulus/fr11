/**
 * @file
 * The translate explorer: swap the languages.
 */

((Drupal, once) => {
  'use strict';

  Drupal.behaviors.aieTranslateSwap = {
    attach(context) {
      once('aie-translate-swap', '[data-aie-translate-swap]', context).forEach((button) => {
        const form = button.closest('form');
        const source = form.querySelector('select[name="source"]');
        const target = form.querySelector('select[name="target"]');
        const update = () => {
          button.disabled = source.value === '';
          button.title = source.value === '' ? Drupal.t('Pick a source language to swap') : Drupal.t('Swap languages');
        };
        button.addEventListener('click', () => {
          if (source.value === '') {
            return;
          }
          const value = source.value;
          source.value = target.value;
          target.value = value;
          update();
        });
        source.addEventListener('change', update);
        update();
      });
    },
  };
})(Drupal, once);
