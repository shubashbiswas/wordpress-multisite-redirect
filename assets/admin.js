/**
 * Geo Regional Router Admin JavaScript
 */
(function ($) {
	'use strict';

	$(document).ready(function () {
		// Market Management: Add new market row
		var nextMarketIndex = $('#grr-markets-tbody tr.grr-market-row').length;
		$('#grr-add-market-btn').on('click', function (e) {
			e.preventDefault();
			var tpl = $('#grr-market-row-template').html();
			if (!tpl) return;
			var rowHtml = tpl.replace(/__INDEX__/g, String(nextMarketIndex++));
			$('#grr-markets-tbody').append(rowHtml);
		});

		// Market Management: Remove market row
		$(document).on('click', '.grr-remove-market-btn', function (e) {
			e.preventDefault();
			$(this).closest('tr.grr-market-row').remove();
		});

		// Market Management: Reset EU row to official EU-27 countries
		$('#grr-fill-eu-preset').on('click', function (e) {
			e.preventDefault();
			var preset = $(this).data('eu-preset');
			var $euRow = $('#grr-markets-tbody tr.grr-market-row[data-market-code="eu"]');
			if ($euRow.length && preset) {
				$euRow.find('.grr-countries-input').val(preset);
			}
		});

		// Diagnostics Simulator Preset Buttons
		$('.grr-sim-preset').on('click', function (e) {
			e.preventDefault();
			var $btn = $(this);
			$('#grr_sim_country').val($btn.data('country'));
			$('#grr_sim_path').val($btn.data('path'));
			$('#grr_sim_cookie').val($btn.data('cookie'));
			$('#grr-run-sim-btn').trigger('click');
		});

		// Run non-destructive routing simulator
		$('#grr-run-sim-btn').on('click', function (e) {
			e.preventDefault();

			var $btn = $(this);
			var $results = $('#grr-sim-results');
			var country = $('#grr_sim_country').val();
			var cookie = $('#grr_sim_cookie').val();
			var path = $('#grr_sim_path').val();

			$btn.prop('disabled', true).text('Evaluating...');
			$results.hide();

			$.ajax({
				url: window.grrAdmin.ajaxUrl,
				type: 'POST',
				data: {
					action: 'grr_run_diagnostic',
					nonce: window.grrAdmin.nonce,
					sim_country: country,
					sim_cookie: cookie,
					sim_path: path
				},
				success: function (response) {
					$btn.prop('disabled', false).text('Run Routing Simulation');

					if (response.success) {
						var data = response.data;
						var boxClass = data.should_redirect ? 'is-redirect' : 'is-noredirect';
						var statusBadge = data.should_redirect
							? '<span class="grr-status-badge grr-status-redirect">WOULD REDIRECT (302)</span>'
							: '<span class="grr-status-badge grr-status-noredirect">STAY / NO REDIRECT</span>';

						var html = '<div class="grr-sim-result-box ' + boxClass + '">';
						html += '<h4>Simulation Results (' + escapeHtml(data.country) + ')</h4>';
						html += '<table class="grr-sim-table">';
						html += '<tr><td>Evaluation Status:</td><td>' + statusBadge + '</td></tr>';
						html += '<tr><td>Decision Source:</td><td><code>' + escapeHtml(data.decision_source) + '</code></td></tr>';
						html += '<tr><td>Validated Preference:</td><td><code>' + escapeHtml(data.preferred_market) + '</code></td></tr>';
						html += '<tr><td>Target Market:</td><td><code>' + escapeHtml(data.target_market) + '</code> (Blog ID ' + escapeHtml(data.target_site_id) + ')</td></tr>';
						html += '<tr><td>Requested Path:</td><td><code>' + escapeHtml(data.input_path) + '</code></td></tr>';
						html += '<tr><td>Simulated Request URL:</td><td><code>' + escapeHtml(data.current_url) + '</code></td></tr>';
						html += '<tr><td>Calculated Target URL:</td><td><code>' + escapeHtml(data.target_url) + '</code></td></tr>';
						html += '<tr><td>Decision Reason:</td><td><em>' + escapeHtml(data.reason) + '</em></td></tr>';
						html += '</table></div>';

						$results.html(html).slideDown();
					} else {
						$results.html('<div class="notice notice-error"><p>' + escapeHtml(response.data.message) + '</p></div>').slideDown();
					}
				},
				error: function () {
					$btn.prop('disabled', false).text('Run Routing Simulation');
					$results.html('<div class="notice notice-error"><p>An error occurred while contacting the server.</p></div>').slideDown();
				}
			});
		});

		// Clear log file
		$('#grr-clear-log-btn').on('click', function (e) {
			e.preventDefault();
			if (!confirm('Are you sure you want to clear the debug log file?')) {
				return;
			}

			var $btn = $(this);
			var $status = $('#grr-log-status');
			$btn.prop('disabled', true);
			$status.text('Clearing...');

			$.ajax({
				url: window.grrAdmin.ajaxUrl,
				type: 'POST',
				data: {
					action: 'grr_clear_log',
					nonce: window.grrAdmin.nonce
				},
				success: function (response) {
					if (response.success) {
						$status.text(response.data.message).css('color', '#00a32a');
						$('.grr-log-preview').remove();
					} else {
						$status.text(response.data.message).css('color', '#d63638');
						$btn.prop('disabled', false);
					}
				},
				error: function () {
					$status.text('Server connection error.').css('color', '#d63638');
					$btn.prop('disabled', false);
				}
			});
		});

		// Manual MaxMind DB update
		$('#grr-update-maxmind-btn').on('click', function (e) {
			e.preventDefault();
			var $btn = $(this);
			var $status = $('#grr-update-maxmind-status');
			$btn.prop('disabled', true);
			$status.text('Downloading & extracting...').css('color', '#50575e');

			$.ajax({
				url: window.grrAdmin.ajaxUrl,
				type: 'POST',
				data: {
					action: 'grr_update_maxmind',
					nonce: window.grrAdmin.nonce
				},
				success: function (response) {
					$btn.prop('disabled', false);
					var msg = (response.data && response.data.message) ? response.data.message : 'Done.';
					$status.text(msg).css('color', response.success ? '#00a32a' : '#d63638');
				},
				error: function () {
					$btn.prop('disabled', false);
					$status.text('Server connection error.').css('color', '#d63638');
				}
			});
		});

		// Manual Cloudflare IP ranges sync
		$('#grr-sync-cloudflare-btn').on('click', function (e) {
			e.preventDefault();
			var $btn = $(this);
			var $status = $('#grr-sync-cloudflare-status');
			$btn.prop('disabled', true);
			$status.text('Syncing...').css('color', '#50575e');

			$.ajax({
				url: window.grrAdmin.ajaxUrl,
				type: 'POST',
				data: {
					action: 'grr_sync_cloudflare',
					nonce: window.grrAdmin.nonce
				},
				success: function (response) {
					$btn.prop('disabled', false);
					var msg = (response.data && response.data.message) ? response.data.message : 'Done.';
					$status.text(msg).css('color', response.success ? '#00a32a' : '#d63638');
				},
				error: function () {
					$btn.prop('disabled', false);
					$status.text('Server connection error.').css('color', '#d63638');
				}
			});
		});

		// Copy dynamic .htaccess snippet
		$('#grr-copy-htaccess-btn').on('click', function (e) {
			e.preventDefault();
			var text = $('#grr-htaccess-preview').val();
			var $status = $('#grr-copy-htaccess-status');
			if (!text) return;

			if (navigator.clipboard && navigator.clipboard.writeText) {
				navigator.clipboard.writeText(text).then(function () {
					$status.text('Copied!').css('color', '#00a32a');
				}).catch(function () {
					$('#grr-htaccess-preview').trigger('select');
					$status.text('Select & press Ctrl+C to copy.').css('color', '#50575e');
				});
			} else {
				$('#grr-htaccess-preview').trigger('select');
				document.execCommand('copy');
				$status.text('Copied!').css('color', '#00a32a');
			}
		});

		function escapeHtml(text) {
			if (text === null || text === undefined) return '';
			return String(text)
				.replace(/&/g, '&amp;')
				.replace(/</g, '&lt;')
				.replace(/>/g, '&gt;')
				.replace(/"/g, '&quot;')
				.replace(/'/g, '&#039;');
		}
	});
})(jQuery);
