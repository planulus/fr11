/**
 * @file
 * Shared viewers for explorer results: audio, compare and boxes.
 */

((Drupal, once) => {
  'use strict';

  const RATES = [1, 1.25, 1.5, 2, 0.75];

  /**
   * Formats seconds as m:ss.
   *
   * @param {number} seconds
   *   The time in seconds.
   *
   * @return {string}
   *   The formatted time.
   */
  const clock = (seconds) => {
    const value = Number.isFinite(seconds) ? Math.max(0, seconds) : 0;
    const minutes = Math.floor(value / 60);
    return `${minutes}:${String(Math.floor(value % 60)).padStart(2, '0')}`;
  };

  /**
   * Describes the shape of an image or video, such as "2:3 portrait".
   *
   * @param {number} width
   *   The width in pixels.
   * @param {number} height
   *   The height in pixels.
   *
   * @return {string}
   *   The shape and the size.
   */
  Drupal.aieFormatShape = (width, height) => {
    const ratio = width / height;
    const size = `${width} × ${height}`;
    if (Math.abs(ratio - 1) < 0.02) {
      return Drupal.t('1:1 square · @size', { '@size': size });
    }
    const common = [[2, 3], [3, 4], [4, 5], [9, 16], [1, 2], [3, 2], [4, 3], [5, 4], [16, 9], [2, 1]];
    const match = common.find(([w, h]) => Math.abs(w / h - ratio) < 0.02);
    const args = {
      '@ratio': match ? `${match[0]}:${match[1]}` : `${ratio.toFixed(2)}:1`,
      '@size': size,
    };
    return ratio < 1 ? Drupal.t('@ratio portrait · @size', args) : Drupal.t('@ratio landscape · @size', args);
  };

  /**
   * Fills the facts line of a shared video player, and pauses the others.
   */
  Drupal.behaviors.aieVideo = {
    attach(context) {
      once('aie-video', '[data-aie-video]', context).forEach((video) => {
        const facts = video.parentElement.querySelector('[data-aie-video-facts]');
        const show = () => {
          if (!video.videoWidth) {
            return;
          }
          // The box takes the shape of the video, which may differ a little
          // from the shape of the image it was made from.
          video.style.setProperty('--aie-video-ratio', (video.videoWidth / video.videoHeight).toFixed(4));
          if (!facts) {
            return;
          }
          facts.textContent = [
            Drupal.aieFormatShape(video.videoWidth, video.videoHeight),
            Drupal.aieFormatLength(video.duration),
          ].filter(Boolean).join(' · ');
          facts.hidden = false;
        };
        video.addEventListener('loadedmetadata', show);
        // One video or audio plays at a time.
        video.addEventListener('play', () => {
          (video.closest('.aie') || document).querySelectorAll('video, audio').forEach((other) => {
            if (other !== video && !other.paused) {
              other.pause();
            }
          });
        });
        show();
      });
    },
  };

  const AudioContextClass = window.AudioContext || window.webkitAudioContext;

  /**
   * Reads the peaks of an audio file, one per bar.
   *
   * @param {Blob} blob
   *   The audio file.
   * @param {number} count
   *   How many peaks.
   *
   * @return {Promise<number[]>}
   *   Peaks between 0 and 1, or an empty array when the audio cannot be read.
   */
  const peaks = (blob, count) =>
    blob
      .arrayBuffer()
      .then((buffer) => {
        const context = new AudioContextClass();
        return context.decodeAudioData(buffer).finally(() => context.close());
      })
      .then((audio) => {
        const data = audio.getChannelData(0);
        const size = Math.max(1, Math.floor(data.length / count));
        const result = [];
        for (let bar = 0; bar < count; bar++) {
          let max = 0;
          for (let i = bar * size; i < Math.min(data.length, (bar + 1) * size); i++) {
            max = Math.max(max, Math.abs(data[i]));
          }
          result.push(max);
        }
        const top = Math.max(...result, 0.0001);
        return result.map((value) => value / top);
      })
      .catch(() => []);

  Drupal.behaviors.aieAudioPlayer = {
    attach(context) {
      once('aie-player', '[data-aie-player]', context).forEach((player) => {
        const audio = player.querySelector('[data-aie-audio]');
        const play = player.querySelector('[data-aie-play]');
        const seek = player.querySelector('[data-aie-seek]');
        const time = player.querySelector('[data-aie-time]');
        const rate = player.querySelector('[data-aie-rate]');
        const canvas = player.querySelector('[data-aie-wave]');
        const error = player.querySelector('[data-aie-player-error]');
        let bars = [];

        const draw = () => {
          const ratio = window.devicePixelRatio || 1;
          const width = canvas.clientWidth;
          const height = canvas.clientHeight;
          if (!width || !height) {
            return;
          }
          canvas.width = width * ratio;
          canvas.height = height * ratio;
          const ctx = canvas.getContext('2d');
          ctx.scale(ratio, ratio);
          const style = getComputedStyle(player);
          const played = style.getPropertyValue('--aie-primary').trim() || '#0550e6';
          const rest = style.getPropertyValue('--aie-border').trim() || '#d4d4d8';
          const count = Math.max(1, Math.floor(width / 4));
          const position = audio.duration ? audio.currentTime / audio.duration : 0;
          for (let i = 0; i < count; i++) {
            const peak = bars.length ? bars[Math.floor((i / count) * bars.length)] : 0.25;
            const barHeight = Math.max(2, peak * (height - 4));
            ctx.fillStyle = (i + 0.5) / count <= position ? played : rest;
            ctx.fillRect(i * 4, (height - barHeight) / 2, 2, barHeight);
          }
        };

        const update = () => {
          const total = audio.duration || 0;
          time.textContent = `${clock(audio.currentTime)} / ${clock(total)}`;
          seek.value = total ? Math.round((audio.currentTime / total) * 1000) : 0;
          seek.setAttribute('aria-valuetext', time.textContent);
          draw();
        };

        const setPlaying = (playing) => {
          play.querySelector('.aie-player__icon-play').hidden = playing;
          play.querySelector('.aie-player__icon-pause').hidden = !playing;
          play.setAttribute('aria-label', playing ? play.dataset.labelPause : play.dataset.labelPlay);
        };

        // Says that the audio cannot be played, and leaves the download.
        const fail = () => {
          if (player.classList.contains('aie-player--failed')) {
            return;
          }
          audio.pause();
          player.classList.add('aie-player--failed');
          play.disabled = true;
          error.hidden = false;
          error.textContent = error.dataset.message;
        };

        play.addEventListener('click', () => {
          if (audio.paused) {
            // Only one player plays at a time.
            document.querySelectorAll('[data-aie-audio]').forEach((other) => {
              if (other !== audio) {
                other.pause();
              }
            });
            const playing = audio.play();
            if (playing) {
              // A pause while it starts is not a failure.
              playing.catch((exception) => {
                if (exception.name !== 'AbortError') {
                  fail();
                }
              });
            }
          }
          else {
            audio.pause();
          }
        });
        audio.addEventListener('play', () => setPlaying(true));
        audio.addEventListener('pause', () => setPlaying(false));
        audio.addEventListener('ended', () => setPlaying(false));
        audio.addEventListener('timeupdate', update);
        audio.addEventListener('loadedmetadata', update);
        audio.addEventListener('error', fail);
        seek.addEventListener('input', () => {
          if (audio.duration) {
            audio.currentTime = (seek.value / 1000) * audio.duration;
            update();
          }
        });
        rate.addEventListener('click', () => {
          const next = RATES[(RATES.indexOf(audio.playbackRate) + 1) % RATES.length];
          audio.playbackRate = next;
          rate.textContent = `${next}×`;
          rate.setAttribute('aria-label', Drupal.t('Playback speed @rate', { '@rate': rate.textContent }));
        });
        if (window.ResizeObserver) {
          new ResizeObserver(draw).observe(canvas);
        }
        draw();
        // The file is loaded once: the waveform reads it, and the player
        // plays the same copy unless it already started from the URL.
        if (!AudioContextClass || !window.fetch) {
          audio.preload = 'metadata';
          return;
        }
        fetch(audio.getAttribute('src'), { credentials: 'same-origin' })
          .then((response) => {
            if (!response.ok) {
              throw new Error(response.statusText);
            }
            return response.blob();
          })
          .then((blob) => {
            // Switch to the copy before preloading, or the browser starts
            // loading the URL again.
            if (audio.paused && !audio.currentTime) {
              player.aieObjectUrl = URL.createObjectURL(blob);
              audio.src = player.aieObjectUrl;
            }
            audio.preload = 'metadata';
            return peaks(blob, 160);
          })
          .catch(() => {
            // The player loads the URL itself, and says if that fails.
            audio.preload = 'metadata';
            audio.load();
            return [];
          })
          .then((result) => {
            bars = result;
            draw();
          });
      });
    },
    detach(context, settings, trigger) {
      if (trigger !== 'unload') {
        return;
      }
      once.remove('aie-player', '[data-aie-player]', context).forEach((player) => {
        if (player.aieObjectUrl) {
          URL.revokeObjectURL(player.aieObjectUrl);
        }
      });
    },
  };

  Drupal.behaviors.aieCompare = {
    attach(context) {
      once('aie-compare', '[data-aie-compare]', context).forEach((wrap) => {
        const slider = wrap.querySelector('[data-aie-compare-slider]');
        const side = wrap.querySelector('[data-aie-compare-side]');
        const range = wrap.querySelector('[data-aie-compare-range]');
        range.addEventListener('input', () => {
          slider.style.setProperty('--aie-pos', `${range.value}%`);
        });
        wrap.querySelectorAll('[data-aie-compare-mode]').forEach((button) => {
          button.addEventListener('click', () => {
            const sideBySide = button.dataset.aieCompareMode === 'side';
            slider.hidden = sideBySide;
            side.hidden = !sideBySide;
            wrap.querySelectorAll('[data-aie-compare-mode]').forEach((other) => {
              other.setAttribute('aria-pressed', other === button ? 'true' : 'false');
            });
          });
        });
      });
    },
  };

  Drupal.behaviors.aieBoxes = {
    attach(context) {
      once('aie-boxes', '[data-aie-boxes]', context).forEach((wrap) => {
        const stage = wrap.querySelector('.aie-boxes');
        const min = wrap.querySelector('[data-aie-box-min]');
        const minValue = wrap.querySelector('[data-aie-box-min-value]');
        const labels = wrap.querySelectorAll('[data-aie-box-label]');

        const apply = () => {
          const threshold = min.value / 100;
          minValue.textContent = threshold.toFixed(2);
          const off = new Set([...labels].filter((button) => button.getAttribute('aria-pressed') === 'false').map((button) => button.dataset.aieBoxLabel));
          wrap.querySelectorAll('[data-aie-box]').forEach((box) => {
            const score = box.dataset.score === '' ? 1 : Number(box.dataset.score);
            box.classList.toggle('is-hidden', off.has(box.dataset.label) || score < threshold);
          });
        };

        // A label sits above its box, unless the box is too close to the
        // top of the image to leave room for it.
        const place = () => {
          wrap.querySelectorAll('[data-aie-box]').forEach((box) => {
            const tag = box.querySelector('.aie-bbox__tag');
            box.classList.toggle('aie-bbox--tag-inside', Boolean(tag) && box.offsetTop < tag.offsetHeight);
          });
        };

        const highlight = (label) => {
          stage.classList.toggle('is-highlighting', label !== null);
          wrap.querySelectorAll('[data-aie-box]').forEach((box) => {
            box.classList.toggle('is-highlight', box.dataset.label === label);
          });
        };

        min.addEventListener('input', () => {
          apply();
          place();
        });
        labels.forEach((button) => {
          button.addEventListener('click', () => {
            button.setAttribute('aria-pressed', button.getAttribute('aria-pressed') === 'true' ? 'false' : 'true');
            apply();
          });
          ['mouseenter', 'focus'].forEach((type) => button.addEventListener(type, () => highlight(button.dataset.aieBoxLabel)));
          ['mouseleave', 'blur'].forEach((type) => button.addEventListener(type, () => highlight(null)));
        });
        apply();
        place();
        if (window.ResizeObserver) {
          new ResizeObserver(place).observe(stage);
        }
        // The label height is only known once the image has a size.
        stage.querySelector('img')?.addEventListener('load', place);
      });
    },
  };
})(Drupal, once);
