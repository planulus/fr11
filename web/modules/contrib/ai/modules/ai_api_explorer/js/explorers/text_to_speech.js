/**
 * @file
 * The text to speech explorer: text length, voice picking, voice samples
 * and format hints.
 */

((Drupal, once, $) => {
  'use strict';

  // Spoken English runs at about 15 characters a second.
  const CHARACTERS_PER_SECOND = 15;

  Drupal.behaviors.aieTextToSpeechCount = {
    attach(context) {
      once('aie-tts-count', '[data-aie-tts-count]', context).forEach((count) => {
        const form = count.closest('form');
        const text = form ? form.querySelector('textarea[name="text"]') : null;
        if (!text) {
          return;
        }
        const update = () => {
          const length = text.value.length;
          const seconds = Math.max(1, Math.round(length / CHARACTERS_PER_SECOND));
          count.textContent = length
            ? Drupal.formatPlural(length, '1 character', '@count characters') + ' · ' + Drupal.t('about @seconds s of audio', { '@seconds': seconds })
            : '';
        };
        text.addEventListener('input', update);
        count.hidden = false;
        update();
      });
    },
  };

  Drupal.behaviors.aieTextToSpeechVoices = {
    attach(context) {
      once('aie-tts-voices', '[data-aie-tts-voices]', context).forEach((section) => {
        const form = section.closest('form');
        const compare = section.querySelector('[data-aie-tts-compare]');
        const boxes = Array.from(section.querySelectorAll('input[type="checkbox"][name^="voices["]'));
        const run = form ? form.querySelector('[data-aie-run-submit]') : null;
        const max = Number(section.dataset.aieTtsMax) || 3;
        if (!compare || !boxes.length) {
          return;
        }
        if (run && !run.dataset.aieTtsLabel) {
          run.dataset.aieTtsLabel = run.value;
        }
        // The order voices were picked in, so the oldest one makes room.
        let picked = boxes.filter((box) => box.checked);

        const update = () => {
          const count = picked.length;
          if (run) {
            run.value = compare.checked && count > 1
              ? Drupal.t('Generate @count versions', { '@count': count })
              : run.dataset.aieTtsLabel;
          }
        };

        // A model change can leave no voice picked: pick its default.
        if (!picked.length) {
          const fallback = boxes.find((box) => box.value === section.dataset.aieTtsVoices && !box.disabled)
            || boxes.find((box) => !box.disabled);
          if (fallback) {
            fallback.checked = true;
            picked = [fallback];
          }
        }

        boxes.forEach((box) => {
          box.addEventListener('change', () => {
            picked = picked.filter((other) => other !== box);
            if (box.checked) {
              picked.push(box);
            }
            const limit = compare.checked ? max : 1;
            while (picked.length > limit) {
              picked.shift().checked = false;
            }
            // One voice stays picked.
            if (!picked.length) {
              box.checked = true;
              picked = [box];
            }
            update();
          });
        });

        compare.addEventListener('change', () => {
          if (!compare.checked) {
            picked.slice(1).forEach((box) => {
              box.checked = false;
            });
            picked = picked.slice(0, 1);
          }
          update();
        });
        update();
      });
    },
  };

  Drupal.behaviors.aieTextToSpeechFormat = {
    attach(context) {
      once('aie-tts-format', '[data-aie-tts-format-hint]', context).forEach((hint) => {
        const section = hint.parentElement;
        let hints = {};
        try {
          hints = JSON.parse(hint.dataset.aieTtsFormatHint);
        }
        catch (error) {
          return;
        }
        section.querySelectorAll('input[name="format"]').forEach((radio) => {
          radio.addEventListener('change', () => {
            if (radio.checked) {
              hint.textContent = hints[radio.value] || '';
            }
          });
        });
      });
    },
  };

  // Each voice chip gets a play button. The first play asks the server for
  // a sample through the voice's hidden AJAX button; later plays reuse it.
  const sampleButtons = new WeakMap();
  let sampleAudio = null;
  let sampleButton = null;

  const stopSample = () => {
    if (sampleAudio) {
      sampleAudio.pause();
    }
    if (sampleButton) {
      sampleButton.setAttribute('aria-pressed', 'false');
      sampleButton.querySelector('[data-aie-tts-icon="play"]').hidden = false;
      sampleButton.querySelector('[data-aie-tts-icon="pause"]').hidden = true;
    }
    sampleAudio = null;
    sampleButton = null;
  };

  const playSample = (button) => {
    const same = sampleButton === button;
    stopSample();
    if (same) {
      return;
    }
    sampleAudio = new Audio(button.dataset.aieTtsSampleUrl);
    sampleButton = button;
    button.setAttribute('aria-pressed', 'true');
    button.querySelector('[data-aie-tts-icon="play"]').hidden = true;
    button.querySelector('[data-aie-tts-icon="pause"]').hidden = false;
    sampleAudio.addEventListener('ended', () => {
      if (sampleButton === button) {
        stopSample();
      }
    });
    sampleAudio.play().catch(() => {
      if (sampleButton === button) {
        stopSample();
      }
    });
  };

  Drupal.behaviors.aieTextToSpeechSamples = {
    attach(context) {
      once('aie-tts-sample', 'input[data-aie-tts-sample]', context).forEach((input) => {
        const section = input.closest('[data-aie-tts-voices]');
        const samples = input.closest('.aie-text-to-speech__samples');
        const box = section
          ? Array.from(section.querySelectorAll('input[name^="voices["]')).find((item) => item.value === input.dataset.aieTtsSample)
          : null;
        const item = box ? box.closest('.js-form-item, .form-item') : null;
        if (!item || !$) {
          return;
        }
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'aie-text-to-speech__play';
        button.setAttribute('aria-label', input.getAttribute('aria-label'));
        button.setAttribute('aria-pressed', 'false');
        button.title = input.title;
        button.innerHTML = '<span data-aie-tts-icon="play">' + samples.dataset.aieTtsPlayIcon + '</span>'
          + '<span data-aie-tts-icon="pause" hidden>' + samples.dataset.aieTtsPauseIcon + '</span>';
        button.addEventListener('click', () => {
          if (button.dataset.aieTtsSampleUrl) {
            playSample(button);
          }
          else if (!button.classList.contains('is-loading')) {
            stopSample();
            button.classList.add('is-loading');
            button.setAttribute('aria-busy', 'true');
            $(input).trigger('mousedown');
          }
        });
        sampleButtons.set(input, button);
        item.classList.add('aie-text-to-speech__chip--sample');
        item.appendChild(button);
      });
    },
  };

  /**
   * Plays the sample the server sent, or says why there is none.
   *
   * @param {Drupal.Ajax} ajax
   *   The Ajax object of the voice's hidden button.
   * @param {object} response
   *   The command: url and mime, or error.
   */
  Drupal.AjaxCommands.prototype.aieTtsSample = (ajax, response) => {
    const button = sampleButtons.get(ajax.element);
    if (!button) {
      return;
    }
    button.classList.remove('is-loading');
    button.removeAttribute('aria-busy');
    if (response.error) {
      button.classList.add('is-error');
      button.title = response.error;
      if (Drupal.announce) {
        Drupal.announce(response.error);
      }
      return;
    }
    button.classList.remove('is-error');
    button.title = button.getAttribute('aria-label');
    button.dataset.aieTtsSampleUrl = response.url;
    playSample(button);
  };
})(Drupal, once, window.jQuery);
