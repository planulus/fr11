/**
 * @file
 * The speech to text explorer: output hints, expected text and timed lines.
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

  Drupal.behaviors.aieSttFormat = {
    attach(context) {
      once('aie-stt-format', '[data-aie-stt-format-hint]', context).forEach((hint) => {
        const form = hint.closest('form');
        const hints = parse(hint.dataset.aieSttFormatHint);
        if (!form) {
          return;
        }
        form.addEventListener('change', (event) => {
          if (event.target.name === 'format' && hints[event.target.value]) {
            hint.textContent = hints[event.target.value];
          }
        });
      });
    },
  };

  // The Output choice sets the response format, so the provider's own field
  // would only contradict it. Fields loaded for another model have no name,
  // so the options tell it apart.
  Drupal.behaviors.aieSttResponseFormat = {
    attach(context) {
      once('aie-stt-response-format', '[data-aie-explorer="speech_to_text_generator"] select', context).forEach((select) => {
        if (select.name.endsWith('[response_format]') || select.querySelector('option[value="verbose_json"]')) {
          const item = select.closest('.js-form-item');
          if (item) {
            item.hidden = true;
          }
        }
      });
    },
  };

  Drupal.behaviors.aieSttExpected = {
    attach(context) {
      once('aie-stt-expected', '[data-aie-stt-expected]', context).forEach((field) => {
        const form = field.closest('form');
        const texts = parse(field.dataset.aieSttExpected);
        if (!form) {
          return;
        }
        // Only text filled in from a clip is replaced; typed text stays.
        let filled = Object.values(texts).includes(field.value) ? field.value : null;
        const fill = (choice) => {
          if (field.value.trim() === '' || field.value === filled) {
            field.value = texts[choice] || '';
            filled = field.value;
          }
        };
        const checked = form.querySelector('input[name="audio[choice]"]:checked');
        if (checked && 'aieSttExpectedFill' in field.dataset) {
          fill(checked.value);
        }
        form.addEventListener('change', (event) => {
          if (event.target.name === 'audio[choice]') {
            fill(event.target.value);
          }
        });
      });
    },
  };

  Drupal.behaviors.aieSttSegments = {
    attach(context) {
      once('aie-stt-segments', '[data-aie-stt-segments]', context).forEach((list) => {
        const scope = list.closest('.aie-run') || list.parentElement;
        const audio = scope ? scope.querySelector('[data-aie-audio]') : null;
        const lines = [...list.querySelectorAll('[data-aie-stt-start]')];
        if (!audio) {
          lines.forEach((line) => {
            line.disabled = true;
          });
          return;
        }
        const range = (line) => [Number(line.dataset.aieSttStart), Number(line.dataset.aieSttEnd)];

        const highlight = () => {
          const time = audio.currentTime;
          // Before the first play and after the end, nothing is current.
          const started = !audio.ended && (!audio.paused || time > 0);
          lines.forEach((line, index) => {
            const start = range(line)[0];
            // A line stays current through a pause until the next one starts.
            const next = lines[index + 1] ? range(lines[index + 1])[0] : Infinity;
            const current = started && time >= start && time < next;
            line.classList.toggle('is-current', current);
            if (current) {
              line.setAttribute('aria-current', 'time');
            }
            else {
              line.removeAttribute('aria-current');
            }
          });
        };

        lines.forEach((line) => {
          line.addEventListener('click', () => {
            // Only one player plays at a time.
            document.querySelectorAll('[data-aie-audio]').forEach((other) => {
              if (other !== audio) {
                other.pause();
              }
            });
            audio.currentTime = range(line)[0];
            const playing = audio.play();
            if (playing && playing.catch) {
              playing.catch(() => {});
            }
            highlight();
          });
        });
        ['timeupdate', 'seeked', 'play', 'pause', 'ended'].forEach((type) => audio.addEventListener(type, highlight));
      });
    },
  };
})(Drupal, once);
