/**
 * MarkdownPress — Admin JavaScript
 * Handles generate/clear AJAX actions and status polling.
 */
(function($) {
    'use strict';

    var polling = null;

    function updateJsonSchemaAvailability() {
        var isHttpFetch = $('#mdp-content-method').val() === 'http';
        $('#mdp-append-json-schema')
            .prop('disabled', !isHttpFetch)
            .prop('checked', isHttpFetch ? $('#mdp-append-json-schema').prop('checked') : false);
    }

    $('#mdp-content-method').on('change', updateJsonSchemaAvailability);
    updateJsonSchemaAvailability();

    // Generate Now button.
    $('#mdp-generate-now').on('click', function(e) {
        e.preventDefault();
        var $btn = $(this);

        if ($btn.prop('disabled')) return;
        $btn.prop('disabled', true).text(mdpAdmin.starting);

        $.post(mdpAdmin.ajaxUrl, {
            action: 'mdp_generate_now',
            nonce: mdpAdmin.nonce,
        }, function(response) {
            if (response.success) {
                var data = response.data;
                $btn.text(mdpAdmin.generating);
                showProgress(data.status);

                // Start polling for status updates.
                if (data.remaining > 0) $('#mdp-stop-generation').show();
                startPolling();
            } else {
                alert(mdpAdmin.error + (response.data || mdpAdmin.unknown));
                $btn.prop('disabled', false).text(mdpAdmin.start);
            }
        }).fail(function() {
            alert(mdpAdmin.failed);
            $btn.prop('disabled', false).text(mdpAdmin.start);
        });
    });

    // Stop Generation button.
    $('#mdp-stop-generation').on('click', function(e) {
        e.preventDefault();
        var $btn = $(this);

        if (!confirm(mdpAdmin.stopConfirm)) return;

        $btn.prop('disabled', true).text(mdpAdmin.stopping);

        $.post(mdpAdmin.ajaxUrl, {
            action: 'mdp_stop_generation',
            nonce: mdpAdmin.nonce,
        }, function(response) {
            if (response.success) {
                stopPolling();
                location.reload();
            } else {
                alert(mdpAdmin.error + (response.data || mdpAdmin.unknown));
                $btn.prop('disabled', false).text(mdpAdmin.stop);
            }
        });
    });

    // Clear Cache button.
    $('#mdp-clear-cache').on('click', function(e) {
        e.preventDefault();

        if (!confirm(mdpAdmin.clearConfirm)) {
            return;
        }

        var $btn = $(this);
        $btn.prop('disabled', true);

        $.post(mdpAdmin.ajaxUrl, {
            action: 'mdp_clear_cache',
            nonce: mdpAdmin.nonce,
        }, function(response) {
            if (response.success) {
                location.reload();
            } else {
                alert(mdpAdmin.error + (response.data || mdpAdmin.unknown));
            }
            $btn.prop('disabled', false);
        });
    });

    // Status polling.
    function startPolling() {
        if (polling) return;

        polling = setInterval(function() {
            $.post(mdpAdmin.ajaxUrl, {
                action: 'mdp_get_status',
                nonce: mdpAdmin.nonce,
            }, function(response) {
                if (!response.success) return;

                var data = response.data;
                var status = data.status;

                showProgress(status);

                // Update card numbers.
                // If queue is empty, generation is done.
                if (data.remaining === 0) {
                    stopPolling();
                    $('#mdp-generate-now')
                        .prop('disabled', false)
                        .text(mdpAdmin.start);
                    $('#mdp-status-text').text(mdpAdmin.done);
                    $('#mdp-status-detail').text(status.processed + ' / ' + status.total);

                    // Reload after a moment to update all stats.
                    setTimeout(function() {
                        location.reload();
                    }, 2000);
                }
            });
        }, 5000);
    }

    function stopPolling() {
        if (polling) {
            clearInterval(polling);
            polling = null;
        }
    }

    function showProgress(status) {
        var $progress = $('#mdp-progress');
        $progress.show();

        var pct = status.total > 0 ? Math.round(status.processed / status.total * 100) : 0;
        $progress.find('.mdp-progress-fill').css('width', pct + '%');
        $('#mdp-progress-text').text(status.processed + ' / ' + status.total + ' (' + pct + '%)');
        $('#mdp-status-text').text(mdpAdmin.working);
        $('#mdp-status-detail').text(status.processed + ' / ' + status.total);

        // Refresh logs during processing if there are errors.
        if (status.errors > 0) {
            loadLogs(true);
        }
    }

    // --- Logs functionality ---

    function loadLogs(autoScroll) {
        var $container = $('#mdp-logs-container');
        if (!$container.length) return;

        $.post(mdpAdmin.ajaxUrl, {
            action: 'mdp_get_logs',
            nonce: mdpAdmin.nonce,
        }, function(response) {
            if (response.success) {
                if (!response.data.logs) {
                    $container.text(mdpAdmin.empty);
                } else {
                    $container.text(response.data.logs);
                    if (autoScroll) {
                        $container.scrollTop($container[0].scrollHeight);
                    }
                }
            }
        });
    }

    $('#mdp-refresh-logs').on('click', function(e) {
        e.preventDefault();
        var $btn = $(this);
        $btn.find('.dashicons').addClass('mdp-spin');
        loadLogs(true);
        setTimeout(function() {
            $btn.find('.dashicons').removeClass('mdp-spin');
        }, 800);
    });

    $('#mdp-clear-logs').on('click', function(e) {
        e.preventDefault();
        if (!confirm(mdpAdmin.clearLog)) return;

        $.post(mdpAdmin.ajaxUrl, {
            action: 'mdp_clear_logs',
            nonce: mdpAdmin.nonce,
        }, function(response) {
            if (response.success) {
                loadLogs();
            }
        });
    });

    // If already processing on page load, start polling.
    if ($('#mdp-status-text').text().trim() === mdpAdmin.working) {
        startPolling();
    }

    $('#mdp-logs-section').on('toggle', function() {
        if (this.open) loadLogs(true);
    });
})(jQuery);
