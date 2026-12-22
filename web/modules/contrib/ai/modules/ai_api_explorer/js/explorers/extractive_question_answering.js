/**
 * @file
 * The extractive question answering explorer: show a candidate answer.
 *
 * The server highlights the best answer; picking another candidate moves the
 * highlight to where that answer sits in the passage.
 */

((Drupal, once) => {
  'use strict';

  Drupal.behaviors.aieExtractiveQuestionAnswering = {
    attach(context) {
      once('aie-eqa', '[data-aie-eqa]', context).forEach((output) => {
        const passage = output.querySelector('[data-aie-eqa-passage]');
        const range = output.querySelector('[data-aie-eqa-range]');
        const buttons = output.querySelectorAll('[data-aie-eqa-pick]');
        if (!passage || !buttons.length) {
          return;
        }
        // Split by code point, so the offsets match PHP's mb_* functions
        // also for characters outside the Basic Multilingual Plane.
        const chars = Array.from(passage.textContent);

        const reveal = () => {
          const mark = passage.querySelector('mark');
          if (mark && passage.scrollHeight > passage.clientHeight) {
            passage.scrollTop = Math.max(0, mark.offsetTop - passage.offsetTop - passage.clientHeight / 3);
          }
        };

        const show = (button) => {
          const start = parseInt(button.dataset.start, 10);
          const end = parseInt(button.dataset.end, 10);
          if (Number.isNaN(start) || Number.isNaN(end)) {
            passage.replaceChildren(document.createTextNode(chars.join('')));
          }
          else {
            const mark = document.createElement('mark');
            mark.textContent = chars.slice(start, end).join('');
            passage.replaceChildren(
              document.createTextNode(chars.slice(0, start).join('')),
              mark,
              document.createTextNode(chars.slice(end).join('')),
            );
          }
          buttons.forEach((other) => {
            other.setAttribute('aria-pressed', other === button ? 'true' : 'false');
          });
          if (range) {
            range.textContent = button.dataset.range || '';
          }
          reveal();
        };

        buttons.forEach((button) => {
          button.addEventListener('click', () => show(button));
        });
        reveal();
      });
    },
  };
})(Drupal, once);
