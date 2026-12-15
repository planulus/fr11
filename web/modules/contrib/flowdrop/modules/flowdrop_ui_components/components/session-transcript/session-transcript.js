/**
 * @file
 * FlowDrop Session Transcript Component JavaScript
 *
 * Turns each reply's escaped plain text into escape-first Markdown, clamps a
 * long reply with "Show all" and copies the source text. Without this script
 * the reply stays as escaped plain text.
 *
 * @param {object} Drupal The Drupal API namespace.
 * @param {Function} once The "once" deduplication library.
 */

((Drupal, once) => {
  const CLAMP_PX = 300;
  const FEEDBACK_MS = 2000;

  /**
   * Shows a short message next to the buttons, then clears it.
   *
   * @param {HTMLElement} status
   *   The status element.
   * @param {string} message
   *   The text.
   * @param {boolean} [isError]
   *   Whether to draw the message in the error colour.
   */
  function say(status, message, isError = false) {
    status.textContent = message;
    status.classList.toggle('fd-transcript__status--error', isError);
    window.clearTimeout(status.fdTimer);
    status.fdTimer = window.setTimeout(() => {
      status.textContent = '';
      status.classList.remove('fd-transcript__status--error');
    }, FEEDBACK_MS);
  }

  const observers = new WeakMap();

  /**
   * Sets up one reply.
   *
   * @param {HTMLElement} root
   *   The reply's body element.
   */
  function setup(root) {
    const bubble = root.querySelector('[data-fd-bubble]');
    const md = root.querySelector('[data-fd-md]');
    const more = root.querySelector('[data-fd-more]');
    const copy = root.querySelector('[data-fd-copy-text]');
    const status = root.querySelector('[data-fd-status]');
    if (!bubble || !md) {
      return;
    }
    // The server printed the Markdown source as escaped text.
    const source = md.textContent || '';
    md.innerHTML = Drupal.flowdropMarkdown.render(source);
    md.classList.add('fd-transcript__md--rendered');

    if (more) {
      // The clamp is visual: the button keeps one label and the expanded
      // state is read from aria-expanded.
      const measure = () => {
        // scrollHeight is the full content height, clamped or not.
        const tall = bubble.scrollHeight > CLAMP_PX + 8;
        const open = more.getAttribute('aria-expanded') === 'true';
        if (!tall) {
          more.setAttribute('aria-expanded', 'false');
        }
        more.hidden = !tall;
        bubble.classList.toggle(
          'fd-transcript__bubble--clamped',
          tall && !open,
        );
      };
      more.addEventListener('click', () => {
        const open = more.getAttribute('aria-expanded') === 'true';
        more.setAttribute('aria-expanded', open ? 'false' : 'true');
        measure();
      });
      measure();
      if (typeof ResizeObserver === 'function') {
        // Follow the width only: toggling the clamp changes the height.
        let width = bubble.clientWidth;
        const observer = new ResizeObserver(() => {
          if (bubble.clientWidth !== width) {
            width = bubble.clientWidth;
            measure();
          }
        });
        observer.observe(bubble);
        observers.set(root, observer);
      }
    }

    if (copy && status) {
      copy.hidden = false;
      copy.addEventListener('click', () => {
        if (!navigator.clipboard || !navigator.clipboard.writeText) {
          say(status, Drupal.t('Copy is not available here'), true);
          return;
        }
        navigator.clipboard.writeText(source).then(
          () => say(status, Drupal.t('Copied')),
          () => say(status, Drupal.t('Could not copy'), true),
        );
      });
    }
  }

  /**
   * Behavior for session transcript replies.
   *
   * @type {object}
   */
  Drupal.behaviors.flowdropSessionTranscript = {
    attach(context) {
      once('flowdrop-session-transcript', '[data-fd-reply]', context).forEach(
        setup,
      );
    },
    detach(context, settings, trigger) {
      if (trigger !== 'unload') {
        return;
      }
      once
        .remove('flowdrop-session-transcript', '[data-fd-reply]', context)
        .forEach((root) => {
          const observer = observers.get(root);
          if (observer) {
            observer.disconnect();
            observers.delete(root);
          }
        });
    },
  };
})(Drupal, once);
