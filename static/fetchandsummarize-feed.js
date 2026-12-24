(function () {
	'use strict';

	const config = () => window.context?.extensions?.fetch_and_summarize;

	function initialize() {
		const settings = config();
		if (!settings?.feedOptionUrl || !settings.i18n) return;

		const container = document.querySelector('#feed_update[data-feed-id]');
		if (!container || container.dataset.fasFeedInitialized === 'true') return;

		const feedId = String(container.dataset.feedId || '').trim();
		if (!/^\d{1,20}$/.test(feedId)) return;

		container.dataset.fasFeedInitialized = 'true';

		const section = document.createElement('section');
		section.className = 'fetchandsummarize-feed-options';

		const heading = document.createElement('h3');
		heading.textContent = settings.i18n.feedOptionTitle;

		const warning = document.createElement('div');
		warning.className = 'alert alert-warn fetchandsummarize-feed-warning';
		warning.setAttribute('role', 'note');
		warning.textContent = settings.i18n.feedOptionWarning;

		const label = document.createElement('label');
		label.className = 'checkbox';

		const checkbox = document.createElement('input');
		checkbox.type = 'checkbox';
		checkbox.className = 'fetchandsummarize-auto-toggle';
		checkbox.id = `fas-auto-summarize-feed-${feedId}`;
		const activeFeeds = Array.isArray(settings.autoSummarizeFeeds) ? settings.autoSummarizeFeeds.map(Number) : [];
		checkbox.checked = activeFeeds.includes(Number(feedId));

		const labelText = document.createElement('span');
		labelText.textContent = ` ${settings.i18n.feedOptionLabel}`;
		label.append(checkbox, labelText);

		const status = document.createElement('p');
		status.className = 'help fetchandsummarize-feed-status';
		status.id = `fas-auto-summarize-status-${feedId}`;
		status.setAttribute('role', 'status');
		status.setAttribute('aria-live', 'polite');

		section.append(heading, warning, label, status);

		const form = container.querySelector('form');
		if (form?.parentElement) {
			form.after(section);
		} else {
			container.append(section);
		}

		checkbox.addEventListener('change', async () => {
			const desired = checkbox.checked;
			if (desired) {
				const confirmed = typeof window.confirm === 'function'
					? window.confirm(settings.i18n.feedOptionConfirm)
					: false;
				if (!confirmed) {
					checkbox.checked = false;
					return;
				}
			}

			checkbox.disabled = true;
			status.setAttribute('role', 'status');
			status.textContent = settings.i18n.feedOptionSaving;
			try {
				const response = await fetch(settings.feedOptionUrl, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
					body: new URLSearchParams({
						feed_id: feedId,
						enabled: desired ? '1' : '0',
						_csrf: window.context.csrf,
					}),
				});
				let data;
				try {
					data = await response.json();
				} catch {
					throw new Error(`FreshRSS returned a non-JSON response (HTTP ${response.status}). Reload the page and verify the extension is enabled.`);
				}
				if (!response.ok) {
					throw new Error(typeof data.error === 'string' ? data.error : settings.i18n.feedOptionError);
				}
				if (Array.isArray(data.autoSummarizeFeeds)) {
					settings.autoSummarizeFeeds = data.autoSummarizeFeeds.map(Number);
				} else {
					const next = new Set(Array.isArray(settings.autoSummarizeFeeds) ? settings.autoSummarizeFeeds.map(Number) : []);
					if (desired) next.add(Number(feedId));
					else next.delete(Number(feedId));
					settings.autoSummarizeFeeds = Array.from(next).sort((a, b) => a - b);
				}
				status.textContent = desired
					? settings.i18n.feedOptionSavedEnabled
					: settings.i18n.feedOptionSavedDisabled;
			} catch (error) {
				checkbox.checked = !desired;
				status.setAttribute('role', 'alert');
				status.textContent = error instanceof Error ? error.message : settings.i18n.feedOptionError;
			} finally {
				checkbox.disabled = false;
			}
		});
	}

	document.addEventListener('freshrss:globalContextLoaded', initialize);
	initialize();
	if (typeof MutationObserver === 'function' && document.documentElement && !window.__fetchAndSummarizeFeedObserver) {
		window.__fetchAndSummarizeFeedObserver = true;
		new MutationObserver(initialize).observe(document.documentElement, { childList: true, subtree: true });
	}
}());
