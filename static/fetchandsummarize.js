(function () {
	'use strict';

	const active = new Set();
	const batchSummaries = new Map();
	const cacheLookupsPending = new Set();
	const cacheLookupsDone = new Set();
	const config = () => window.context?.extensions?.fetch_and_summarize;

	function rememberBatchSummary(id, data) {
		const item = {
			summary: data.summary,
			source: data.source === 'feed' ? 'feed' : 'article',
		};
		batchSummaries.delete(id);
		batchSummaries.set(id, item);
		return item;
	}

	function showSummary(id, data, settings) {
		const cached = rememberBatchSummary(id, data);
		const result = document.getElementById(`fetchandsummarize-result-${id}`);
		if (!result) return;
		const sourceLine = cached.source === 'feed' ? settings.i18n.summaryFeed : settings.i18n.summaryArticle;
		const source = document.createElement('strong');
		source.textContent = sourceLine;
		const summary = document.createElement('span');
		summary.textContent = `\n\n${cached.summary}`;
		result.replaceChildren(source, summary);
		result.classList.add('fetchandsummarize-summary');
	}

	async function postJson(url, body, fallbackMessage) {
		const response = await fetch(url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: new URLSearchParams(body),
		});
		let data;
		try {
			data = await response.json();
		} catch {
			throw new Error(`FreshRSS returned a non-JSON response (HTTP ${response.status}). Reload the page and verify the extension is enabled.`);
		}
		if (!response.ok) {
			const error = new Error(typeof data.error === 'string' ? data.error : fallbackMessage);
			error.httpStatus = response.status;
			throw error;
		}
		return data;
	}

	function addButtons() {
		const settings = config();
		if (!settings) return;

		document.querySelectorAll('[id^="flux_"]').forEach((entry) => {
			if (entry.querySelector('.fetchandsummarize-button')) return;
			const button = document.createElement('button');
			button.className = 'btn fetchandsummarize-button';
			button.type = 'button';
			button.textContent = settings.i18n.button;
			button.dataset.entryId = entry.id.slice(5);
			button.setAttribute('aria-describedby', `fetchandsummarize-result-${button.dataset.entryId}`);
			const header = entry.querySelector('ul.flux_header, .flux_header');
			if (header) {
				const item = document.createElement('li');
				item.className = 'item fetchandsummarize-item';
				item.append(button);
				header.append(item);
			} else {
				const toolbar = document.createElement('div');
				toolbar.className = 'fetchandsummarize-toolbar';
				toolbar.append(button);
				entry.prepend(toolbar);
			}

			const result = document.createElement('div');
			result.className = 'fetchandsummarize-result';
			result.id = `fetchandsummarize-result-${button.dataset.entryId}`;
			result.setAttribute('aria-live', 'polite');
			result.setAttribute('role', 'status');
			const articleText = entry.querySelector('.flux_content .content > .text');
			const content = entry.querySelector('.flux_content .content');
			if (articleText?.parentElement) {
				articleText.parentElement.insertBefore(result, articleText);
			} else if (content) {
				content.prepend(result);
			} else if (header) {
				header.after(result);
			} else {
				entry.prepend(result);
			}
			const cached = batchSummaries.get(button.dataset.entryId);
			if (cached) showSummary(button.dataset.entryId, cached, settings);
		});
	}

	document.addEventListener('freshrss:openArticle', async (event) => {
		const entry = event.target.closest('[id^="flux_"]');
		if (!entry) return;
		const id = entry.id.slice(5);
		if (cacheLookupsDone.has(id) || cacheLookupsPending.has(id)) return;
		const settings = config();
		if (!settings?.cachedUrl) return;
		cacheLookupsPending.add(id);
		try {
			const data = await postJson(settings.cachedUrl, { id, _csrf: window.context.csrf }, settings.i18n.error);
			cacheLookupsDone.add(id);
			if (data.cached === true && typeof data.summary === 'string') showSummary(id, data, settings);
		} catch {
			// Cache lookup is opportunistic; article opening should not show a failure for a cache miss or stale session.
		} finally {
			cacheLookupsPending.delete(id);
		}
	});

	document.addEventListener('click', async (event) => {
		const button = event.target.closest('.fetchandsummarize-button');
		if (!button) return;
		event.preventDefault();
		const id = button.dataset.entryId;
		if (active.has(id)) return;
		const settings = config();
		const result = document.getElementById(`fetchandsummarize-result-${id}`);
		if (!settings || !result) return;

		active.add(id);
		button.disabled = true;
		button.textContent = settings.i18n.loading;
		result.setAttribute('role', 'status');
		result.textContent = settings.i18n.loading;
		try {
			const data = await postJson(settings.url, { id, _csrf: window.context.csrf }, settings.i18n.error);
			showSummary(id, data, settings);
		} catch (error) {
			result.setAttribute('role', 'alert');
			result.textContent = error instanceof Error ? error.message : settings.i18n.error;
		} finally {
			active.delete(id);
			button.disabled = false;
			button.textContent = settings.i18n.button;
		}
	});

	document.addEventListener('freshrss:globalContextLoaded', addButtons);
	document.body?.addEventListener('freshrss:load-more', addButtons);
	if (config()) addButtons();
}());
