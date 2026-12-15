/**
 * @file
 * FlowDrop Run Header Component JavaScript
 *
 * Turns each [data-fd-copy] element, which the server renders as plain <code>,
 * into a button that copies its value to the clipboard and says so in the
 * neighbouring live region. No alert(), no HTML is ever built.
 *
 * @param {object} Drupal The Drupal API namespace.
 * @param {Function} once The "once" deduplication library.
 */

((Drupal, once) => {
  const FEEDBACK_MS = 1600;

  Drupal.behaviors.flowdropRunHeader = {
    attach(context) {
      once('flowdrop-run-header', '[data-fd-copy]', context).forEach(
        (source) => {
          const button = document.createElement('button');
          button.type = 'button';
          button.className = 'fd-run-header__copy';
          button.dataset.fdCopy = source.dataset.fdCopy || '';
          const label = source.dataset.fdCopyLabel || Drupal.t('Copy');
          button.title = label;
          button.setAttribute(
            'aria-label',
            `${label}: ${source.dataset.fdCopy || ''}`,
          );
          button.append(...source.childNodes);
          source.replaceWith(button);
          const status = button.parentElement.querySelector('[data-fd-copied]');
          let timer = 0;
          const flash = (message) => {
            if (!status) {
              return;
            }
            status.textContent = message;
            window.clearTimeout(timer);
            timer = window.setTimeout(() => {
              status.textContent = '';
            }, FEEDBACK_MS);
          };
          button.addEventListener('click', () => {
            if (!navigator.clipboard || !navigator.clipboard.writeText) {
              flash(Drupal.t('Copy is not available here'));
              return;
            }
            navigator.clipboard.writeText(button.dataset.fdCopy || '').then(
              () => flash(Drupal.t('Copied')),
              () => flash(Drupal.t('Copy was blocked')),
            );
          });
        },
      );
    },
  };
})(Drupal, once);
