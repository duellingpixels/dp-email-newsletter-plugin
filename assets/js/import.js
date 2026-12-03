jQuery(document).ready(function ($) {
    let importing = false;
    let importConfig = null;

    // Start import button
    $('#start-import-btn').on('click', function (e) {
        e.preventDefault();

        if (importing) {
            return;
        }

        if (!confirm('This will import historical email events from Maileroo. This may take several minutes depending on the amount of data. Continue?')) {
            return;
        }

        startImport();
    });

    // Import again button
    $('#import-again-btn').on('click', function () {
        $('#import-results').hide();
        $('#import-form').show();
        $('#import-progress').hide();
        resetProgress();
    });

    /**
     * Start the import process
     */
    function startImport() {
        importing = true;
        $('#start-import-btn').prop('disabled', true).text(dpemailImport.strings.starting);
        $('#import-form').hide();
        $('#import-progress').show();
        $('#import-results').hide();

        const formData = {
            action: 'dpemail_start_import',
            nonce: dpemailImport.nonce,
            range: $('#import-range').val(),
            skip_duplicates: $('#skip-duplicates').is(':checked'),
            update_engagement: $('#update-engagement').is(':checked')
        };

        $.post(dpemailImport.ajaxUrl, formData)
            .done(function (response) {
                if (response.success) {
                    importConfig = response.data.config;
                    addLogEntry('Import started', 'info');
                    addLogEntry(`Import range: ${formData.range === 'all' ? 'All data' : 'Last ' + formData.range + ' days'}`, 'info');

                    // Start importing batches
                    importBatch(1);
                } else {
                    handleError(response.data || 'Failed to start import');
                }
            })
            .fail(function () {
                handleError('Network error starting import');
            });
    }

    /**
     * Import a batch of events
     */
    function importBatch(page) {
        updateProgress('Importing page ' + page + '...');

        const formData = {
            action: 'dpemail_import_batch',
            nonce: dpemailImport.nonce,
            page: page
        };

        $.post(dpemailImport.ajaxUrl, formData)
            .done(function (response) {
                if (response.success) {
                    const data = response.data;

                    // Update progress
                    updateProgressBar(data.percentage);
                    updateProgressDetails(data.current_page, data.total_pages, data.total_imported);

                    // Add log entry
                    addLogEntry(
                        `Page ${data.current_page}/${data.total_pages}: Imported ${data.batch_imported}, Skipped ${data.batch_skipped}`,
                        'success'
                    );

                    // Check if there's more to import
                    if (data.has_more) {
                        // Continue with next batch
                        setTimeout(function () {
                            importBatch(data.next_page);
                        }, 500); // Small delay to prevent overwhelming the server
                    } else {
                        // Import complete
                        completeImport(data);
                    }
                } else {
                    handleError(response.data || 'Failed to import batch');
                }
            })
            .fail(function () {
                handleError('Network error importing batch ' + page);
            });
    }

    /**
     * Complete the import
     */
    function completeImport(data) {
        importing = false;

        updateProgress(dpemailImport.strings.complete);
        updateProgressBar(100);
        addLogEntry('Import completed successfully!', 'success');

        // Show results
        setTimeout(function () {
            $('#import-progress').hide();
            $('#import-results').show();

            $('#result-fetched').text(data.total_fetched);
            $('#result-imported').text(data.total_imported);
            $('#result-skipped').text(data.total_skipped);
            $('#result-updated').text(data.subscribers_updated);

            $('#start-import-btn').prop('disabled', false).text('Start Import');
        }, 1000);
    }

    /**
     * Handle error
     */
    function handleError(message) {
        importing = false;
        updateProgress(dpemailImport.strings.error + ' ' + message);
        addLogEntry('Error: ' + message, 'error');
        $('#start-import-btn').prop('disabled', false).text('Start Import');
    }

    /**
     * Update progress status text
     */
    function updateProgress(text) {
        $('#progress-status').text(text);
    }

    /**
     * Update progress bar
     */
    function updateProgressBar(percentage) {
        $('#progress-bar').css('width', percentage + '%');
        $('#progress-percentage').text(percentage + '%');
    }

    /**
     * Update progress details
     */
    function updateProgressDetails(current, total, imported) {
        $('#progress-details').text(`Page ${current} of ${total} - ${imported} events imported`);
    }

    /**
     * Add log entry
     */
    function addLogEntry(message, type) {
        type = type || 'info';
        const timestamp = new Date().toLocaleTimeString();
        const entryClass = 'log-entry log-' + type;
        const icon = type === 'error' ? '❌' : type === 'success' ? '✅' : 'ℹ️';

        const entry = $('<div>')
            .addClass(entryClass)
            .html(`<span class="log-time">${timestamp}</span> <span class="log-icon">${icon}</span> <span class="log-message">${message}</span>`);

        $('#import-log').prepend(entry);

        // Limit log to 50 entries
        const entries = $('#import-log .log-entry');
        if (entries.length > 50) {
            entries.slice(50).remove();
        }
    }

    /**
     * Reset progress
     */
    function resetProgress() {
        updateProgressBar(0);
        updateProgress('Ready to import');
        $('#import-log').empty();
    }
});
