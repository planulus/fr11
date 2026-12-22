/**
 * @file
 * Export and Import, shared by the explorers.
 *
 * Export JSON writes the JSON held in a button's data attribute to a file the
 * browser downloads. Import reads a chosen file into the textarea of the
 * import dialog, so the form can be submitted with it. Opening and closing
 * the dialog itself is handled by explorer-ui.js.
 */

((Drupal, once) => {
  'use strict';

  /**
   * Offers JSON as a file download.
   *
   * @param {string} json
   *   The JSON to write.
   * @param {string} name
   *   The file name.
   */
  const download = (json, name) => {
    const blob = new Blob([`${json}\n`], { type: 'application/json' });
    const link = document.createElement('a');
    link.href = URL.createObjectURL(blob);
    link.download = name;
    document.body.append(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(link.href), 1000);
  };

  /**
   * Formats JSON for reading, leaving it as it is when it cannot be parsed.
   *
   * @param {string} json
   *   The JSON.
   *
   * @return {string}
   *   The formatted JSON.
   */
  const pretty = (json) => {
    try {
      return JSON.stringify(JSON.parse(json), null, 2);
    } catch (error) {
      return json;
    }
  };

  Drupal.behaviors.aiApiExplorerExport = {
    attach(context) {
      // An archive Export answers with a download, so the page stays open.
      // Drupal core remembers the values of the last submit and blocks a
      // second submit with the same values, which would block the next
      // Export of the same run. Forget them once the submit is on its way.
      once(
        'aie-export-archive',
        '[name^="aie_explorer_export_archive__"]',
        context,
      ).forEach((button) => {
        button.addEventListener('click', () => {
          setTimeout(() => {
            button.form?.removeAttribute('data-drupal-form-submit-last');
          }, 0);
        });
      });

      once('aie-export', '[data-aie-export]', context).forEach((button) => {
        button.addEventListener('click', () => {
          download(
            pretty(button.dataset.aieExport),
            button.dataset.aieExportName || 'run.json',
          );
        });
      });

      once('aie-import-file', '[data-aie-import-file]', context).forEach(
        (input) => {
          input.addEventListener('change', () => {
            const file = input.files && input.files[0];
            const dialog = input.closest('dialog') || document;
            const json = dialog.querySelector('[data-aie-import-json]');
            if (!file || !json) {
              return;
            }
            const reader = new FileReader();
            reader.addEventListener('load', () => {
              json.value = pretty(String(reader.result));
              // Let anything watching the field know, as setting the value
              // in script fires no event of its own.
              json.dispatchEvent(new Event('input', { bubbles: true }));
            });
            reader.readAsText(file);
          });
        },
      );
    },
  };
})(Drupal, once);
