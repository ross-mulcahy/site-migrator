/**
 * Site Migrator admin JavaScript.
 *
 * Handles AJAX polling, Test Connection, and migration controls.
 */
(function () {
	'use strict';

	var config = window.siteMigratorAdmin || {};
	var pollingIntervals = {};

	document.addEventListener('DOMContentLoaded', function () {
		initMappingSelect();
		initTestConnection();
		initRunMigration();
		initDryRun();
		initViewLogs();
		initRerun();
		startPollingActiveJobs();
	});

	/**
	 * Enable/disable the Run Migration button based on mapping selection.
	 */
	function initMappingSelect() {
		var select = document.getElementById('sm-mapping-select');
		var button = document.getElementById('sm-run-migration');
		var dryRunBtn = document.getElementById('sm-dry-run');

		if (!select) return;

		select.addEventListener('change', function () {
			var hasValue = !!this.value;
			if (button) button.disabled = !hasValue;
			if (dryRunBtn) dryRunBtn.disabled = !hasValue;
		});

		// Trigger initial state.
		if (select.value) {
			if (button) button.disabled = false;
			if (dryRunBtn) dryRunBtn.disabled = false;
		}
	}

	/**
	 * Test Connection buttons on the Settings page.
	 */
	function initTestConnection() {
		document.querySelectorAll('.sm-test-connection').forEach(function (btn) {
			btn.addEventListener('click', function () {
				var networkId = this.dataset.networkId;
				var row = document.getElementById('sm-network-' + networkId);

				btn.disabled = true;
				btn.textContent = 'Testing...';

				ajaxPost('site_migrator_test_connection', { network_id: networkId }, function (response) {
					btn.disabled = false;
					btn.textContent = 'Test';

					if (response.success) {
						if (row) {
							var statusCell = row.querySelector('.sm-status');
							if (statusCell) statusCell.innerHTML = '<span style="color:green;">&#x1F7E2;</span> Connected';
							var verifiedCell = row.querySelector('.sm-last-verified');
							if (verifiedCell) verifiedCell.textContent = 'Just now';
						}
						showNotice('success', response.data.message);
					} else {
						showNotice('error', response.data.message);
					}
				});
			});
		});
	}

	/**
	 * Run Migration button.
	 */
	function initRunMigration() {
		var btn = document.getElementById('sm-run-migration');
		if (!btn) return;

		btn.addEventListener('click', function () {
			var select = document.getElementById('sm-mapping-select');
			if (!select || !select.value) return;

			btn.disabled = true;
			btn.textContent = 'Starting migration...';

			ajaxPost('site_migrator_run_migration', { mapping_id: select.value }, function (response) {
				btn.disabled = false;
				btn.textContent = 'Run Migration';

				var notice = document.getElementById('sm-migration-notice');

				if (response.success) {
					if (notice) {
						notice.style.display = 'block';
						notice.className = 'notice notice-success';
						notice.innerHTML = '<p>' + response.data.message + '</p>';
					}

					if (response.data.job_id) {
						startPolling(response.data.job_id);
					}

					// Reload page after a short delay to show new job.
					setTimeout(function () { location.reload(); }, 2000);
				} else {
					if (notice) {
						notice.style.display = 'block';
						notice.className = 'notice notice-error';
						notice.innerHTML = '<p>' + response.data.message + '</p>';
					}
				}
			});
		});
	}

	/**
	 * Dry Run button.
	 */
	function initDryRun() {
		var btn = document.getElementById('sm-dry-run');
		if (!btn) return;

		btn.addEventListener('click', function () {
			var select = document.getElementById('sm-mapping-select');
			if (!select || !select.value) return;

			btn.disabled = true;
			btn.textContent = 'Validating...';

			ajaxPost('site_migrator_dry_run', { mapping_id: select.value }, function (response) {
				btn.disabled = false;
				btn.textContent = 'Dry Run';

				var notice = document.getElementById('sm-migration-notice');
				var reportPanel = document.getElementById('sm-dry-run-report');
				var reportContent = document.getElementById('sm-dry-run-content');

				if (response.success) {
					if (notice) {
						notice.style.display = 'block';
						notice.className = 'notice notice-success';
						notice.innerHTML = '<p>' + escapeHtml(response.data.message) + '</p>';
					}

					if (reportPanel && reportContent) {
						reportPanel.style.display = 'block';
						reportContent.innerHTML = formatDryRunReport(response.data.report);
					}
				} else {
					if (notice) {
						notice.style.display = 'block';
						notice.className = 'notice notice-error';
						notice.innerHTML = '<p>' + escapeHtml(response.data.message) + '</p>';
					}

					if (reportPanel) {
						reportPanel.style.display = 'none';
					}
				}
			});
		});
	}

	/**
	 * Format a dry-run report into readable HTML.
	 */
	function formatDryRunReport(report) {
		if (!report) return '<p>No report data.</p>';

		var html = '';

		// Destination info.
		if (report.destination) {
			var dest = report.destination;
			html += '<h4>Destination</h4>';
			html += '<table class="widefat" style="margin-bottom:12px;">';
			html += '<tr><td><strong>Domain</strong></td><td>' + escapeHtml(dest.domain || '') + '</td></tr>';
			html += '<tr><td><strong>Path</strong></td><td>' + escapeHtml(dest.path || '') + '</td></tr>';
			html += '<tr><td><strong>Strategy</strong></td><td>' + escapeHtml(dest.strategy || '') + '</td></tr>';
			html += '<tr><td><strong>Action</strong></td><td>' + escapeHtml(dest.action || '') + '</td></tr>';
			if (dest.existing_site) {
				html += '<tr><td><strong>Existing Site ID</strong></td><td>' + dest.existing_site + '</td></tr>';
			}
			html += '</table>';
		}

		// Summary sections.
		var summary = report.summary || {};

		if (summary.posts) {
			html += '<h4>Posts (' + (summary.posts.total || 0) + ' total)</h4>';
			html += '<table class="widefat" style="margin-bottom:12px;">';
			if (summary.posts.by_type) {
				for (var type in summary.posts.by_type) {
					if (summary.posts.by_type.hasOwnProperty(type)) {
						html += '<tr><td>' + escapeHtml(type) + '</td><td>' + summary.posts.by_type[type] + '</td></tr>';
					}
				}
			}
			if (summary.posts.by_status) {
				for (var status in summary.posts.by_status) {
					if (summary.posts.by_status.hasOwnProperty(status)) {
						html += '<tr><td>Status: ' + escapeHtml(status) + '</td><td>' + summary.posts.by_status[status] + '</td></tr>';
					}
				}
			}
			html += '</table>';
		}

		if (summary.terms) {
			html += '<h4>Terms (' + (summary.terms.total || 0) + ' total)</h4>';
			html += '<table class="widefat" style="margin-bottom:12px;">';
			html += '<tr><td>New</td><td>' + (summary.terms.new || 0) + '</td></tr>';
			html += '<tr><td>Existing (will reuse)</td><td>' + (summary.terms.existing || 0) + '</td></tr>';
			if (summary.terms.missing_taxonomies && summary.terms.missing_taxonomies.length) {
				html += '<tr><td style="color:#d63638;">Missing taxonomies</td><td>' + escapeHtml(summary.terms.missing_taxonomies.join(', ')) + '</td></tr>';
			}
			html += '</table>';
		}

		if (summary.options) {
			html += '<h4>Options (' + (summary.options.total || 0) + ' total)</h4>';
			html += '<table class="widefat" style="margin-bottom:12px;">';
			if (summary.options.included && summary.options.included.length) {
				html += '<tr><td>Will import</td><td>' + escapeHtml(summary.options.included.join(', ')) + '</td></tr>';
			}
			if (summary.options.skipped && summary.options.skipped.length) {
				html += '<tr><td style="color:#dba617;">Skipped (not in allowlist)</td><td>' + escapeHtml(summary.options.skipped.join(', ')) + '</td></tr>';
			}
			html += '</table>';
		}

		if (summary.users) {
			html += '<h4>Users (' + (summary.users.total || 0) + ' total)</h4>';
			html += '<table class="widefat" style="margin-bottom:12px;">';
			html += '<tr><td>Found on network</td><td>' + (summary.users.found || 0) + '</td></tr>';
			if (summary.users.missing && summary.users.missing.length) {
				html += '<tr><td style="color:#dba617;">Not found (will skip)</td><td>' + escapeHtml(summary.users.missing.join(', ')) + '</td></tr>';
			}
			html += '</table>';
		}

		if (summary.media) {
			html += '<h4>Media (' + (summary.media.total || 0) + ' total)</h4>';
			if (summary.media.missing_urls > 0) {
				html += '<p style="color:#d63638;">' + summary.media.missing_urls + ' item(s) missing source URL.</p>';
			} else {
				html += '<p>All media entries have source URLs.</p>';
			}
		}

		return html || '<p>Empty report.</p>';
	}

	/**
	 * View Logs buttons.
	 */
	function initViewLogs() {
		document.querySelectorAll('.sm-view-logs').forEach(function (btn) {
			btn.addEventListener('click', function () {
				var jobId = this.dataset.jobId;
				fetchLogs(jobId);
			});
		});
	}

	/**
	 * Re-run buttons.
	 */
	function initRerun() {
		document.querySelectorAll('.sm-rerun').forEach(function (btn) {
			btn.addEventListener('click', function () {
				var mappingId = this.dataset.mappingId;
				var select = document.getElementById('sm-mapping-select');

				if (select) {
					select.value = mappingId;
					select.dispatchEvent(new Event('change'));
				}

				window.scrollTo(0, 0);
			});
		});
	}

	/**
	 * Poll active jobs on page load.
	 */
	function startPollingActiveJobs() {
		document.querySelectorAll('.sm-job-card').forEach(function (card) {
			var jobId = card.dataset.jobId;
			if (jobId) {
				startPolling(jobId);
			}
		});
	}

	/**
	 * Start polling a job's status every 3 seconds.
	 */
	function startPolling(jobId) {
		if (pollingIntervals[jobId]) return;

		pollingIntervals[jobId] = setInterval(function () {
			ajaxPost('site_migrator_poll_job', { job_id: jobId }, function (response) {
				if (!response.success) {
					clearInterval(pollingIntervals[jobId]);
					delete pollingIntervals[jobId];
					return;
				}

				var status = response.data.status;
				if (!status) return;

				// Update job card if it exists.
				updateJobCard(jobId, status);

				// Stop polling if terminal state.
				if (['complete', 'failed', 'cancelled'].indexOf(status.status) !== -1) {
					clearInterval(pollingIntervals[jobId]);
					delete pollingIntervals[jobId];
				}
			});
		}, 3000);
	}

	/**
	 * Update a job card's progress display.
	 */
	function updateJobCard(jobId, status) {
		var card = document.querySelector('.sm-job-card[data-job-id="' + jobId + '"]');
		if (!card) return;

		var progress = status.progress || {};
		var totalItems = 0;
		var doneItems = 0;

		for (var step in progress) {
			if (progress.hasOwnProperty(step)) {
				totalItems += progress[step].total || 0;
				doneItems += progress[step].done || 0;
			}
		}

		var percent = totalItems > 0 ? Math.round((doneItems / totalItems) * 100) : 0;

		// Update overall progress bar.
		var bar = card.querySelector('div > div');
		if (bar) {
			bar.style.width = percent + '%';
			var label = bar.querySelector('span');
			if (label) label.textContent = percent + '%';
		}
	}

	/**
	 * Fetch and display logs for a job.
	 */
	function fetchLogs(jobId) {
		ajaxPost('site_migrator_poll_job', { job_id: jobId }, function (response) {
			var panel = document.getElementById('sm-logs-panel');
			var content = document.getElementById('sm-logs-content');

			if (!panel || !content) return;

			panel.style.display = 'block';

			if (response.success && response.data.logs) {
				var logs = response.data.logs;
				var lines = logs.map(function (entry) {
					var time = entry[0] || '';
					var level = (entry[1] || '').toUpperCase();
					var msg = entry[2] || '';
					return '[' + time + '] [' + level + '] ' + msg;
				});
				content.textContent = lines.join('\n');
			} else {
				content.textContent = 'No logs available.';
			}

			panel.scrollIntoView({ behavior: 'smooth' });
		});
	}

	/**
	 * Send an AJAX POST request.
	 */
	function ajaxPost(action, data, callback) {
		var formData = new FormData();
		formData.append('action', action);
		formData.append('_nonce', config.nonce || '');

		for (var key in data) {
			if (data.hasOwnProperty(key)) {
				formData.append(key, data[key]);
			}
		}

		var xhr = new XMLHttpRequest();
		xhr.open('POST', config.ajaxUrl || '/wp-admin/admin-ajax.php');
		xhr.onload = function () {
			var response;
			try {
				response = JSON.parse(xhr.responseText);
			} catch (e) {
				response = { success: false, data: { message: 'Invalid response.' } };
			}
			callback(response);
		};
		xhr.onerror = function () {
			callback({ success: false, data: { message: 'Network error.' } });
		};
		xhr.send(formData);
	}

	/**
	 * Show an admin notice.
	 */
	function showNotice(type, message) {
		var existing = document.querySelector('.sm-inline-notice');
		if (existing) existing.remove();

		var div = document.createElement('div');
		div.className = 'notice notice-' + type + ' is-dismissible sm-inline-notice';
		div.innerHTML = '<p>' + escapeHtml(message) + '</p>';

		var wrap = document.querySelector('.wrap');
		if (wrap && wrap.firstChild) {
			wrap.insertBefore(div, wrap.firstChild.nextSibling);
		}
	}

	/**
	 * Escape HTML for safe insertion.
	 */
	function escapeHtml(str) {
		var div = document.createElement('div');
		div.appendChild(document.createTextNode(str));
		return div.innerHTML;
	}
})();
