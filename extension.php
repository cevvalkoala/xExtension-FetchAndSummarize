<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/bootstrap.php';

final class FetchAndSummarizeExtension extends Minz_Extension {
	private const SUMMARY_CACHE_FILE = 'summaries.json';

	/** @var array<int,int> */
	private array $autoQueuedPerFeed = [];

	public function init(): void {
		parent::init();
		$this->registerTranslates();
		$this->registerHook('js_vars', [$this, 'jsVars']);
		$this->registerHook('entries_read', [$this, 'onEntriesRead']);
		$this->registerHook('freshrss_user_maintenance', [$this, 'onUserMaintenance']);
		$this->registerHook('feed_before_actualize', [$this, 'onFeedBeforeActualize']);
		$this->registerHook('entry_before_add', [$this, 'onEntryBeforeAdd']);
		Minz_View::appendStyle($this->getFileUrl('fetchandsummarize.css'));
		Minz_View::appendScript($this->getFileUrl('fetchandsummarize.js'), cond: false, defer: true, async: false);
		Minz_View::appendScript($this->getFileUrl('fetchandsummarize-configure.js'), cond: false, defer: true, async: false);
		Minz_View::appendScript($this->getFileUrl('fetchandsummarize-feed.js'), cond: false, defer: true, async: false);
	}

	/** @param array<string,mixed> $vars @return array<string,mixed> */
	public function jsVars(array $vars): array {
		$vars['fetch_and_summarize'] = [
			'url' => Minz_Url::display(['c' => 'extension', 'a' => 'configure', 'params' => ['e' => $this->getName(), 'fas_action' => 'summarize']], 'php'),
			'cachedUrl' => Minz_Url::display(['c' => 'extension', 'a' => 'configure', 'params' => ['e' => $this->getName(), 'fas_action' => 'cached_summary']], 'php'),
			'modelsUrl' => Minz_Url::display(['c' => 'extension', 'a' => 'configure', 'params' => ['e' => $this->getName(), 'fas_action' => 'models']], 'php'),
			'feedOptionUrl' => Minz_Url::display(['c' => 'extension', 'a' => 'configure', 'params' => ['e' => $this->getName(), 'fas_action' => 'set_feed_auto_summarize']], 'php'),
			'autoSummarizeFeeds' => $this->getAutoSummarizeFeedIds(),
			'i18n' => [
				'button' => _t('ext.fetch_and_summarize.button'),
				'loading' => _t('ext.fetch_and_summarize.loading'),
				'error' => _t('ext.fetch_and_summarize.error'),
				'summaryFeed' => _t('ext.fetch_and_summarize.summary_source_feed'),
				'summaryArticle' => _t('ext.fetch_and_summarize.summary_source_article'),
				'loadModels' => _t('ext.fetch_and_summarize.configure.load_models'),
				'loadingModels' => _t('ext.fetch_and_summarize.configure.loading_models'),
				'modelsLoaded' => _t('ext.fetch_and_summarize.configure.models_loaded'),
				'noModels' => _t('ext.fetch_and_summarize.configure.no_models'),
				'modelsError' => _t('ext.fetch_and_summarize.configure.models_error'),
				'feedOptionTitle' => _t('ext.fetch_and_summarize.feed_option.title'),
				'feedOptionLabel' => _t('ext.fetch_and_summarize.feed_option.label'),
				'feedOptionWarning' => _t('ext.fetch_and_summarize.feed_option.warning'),
				'feedOptionConfirm' => _t('ext.fetch_and_summarize.feed_option.confirm'),
				'feedOptionSaving' => _t('ext.fetch_and_summarize.feed_option.saving'),
				'feedOptionSavedEnabled' => _t('ext.fetch_and_summarize.feed_option.saved_enabled'),
				'feedOptionSavedDisabled' => _t('ext.fetch_and_summarize.feed_option.saved_disabled'),
				'feedOptionError' => _t('ext.fetch_and_summarize.feed_option.error'),
			],
		];
		return $vars;
	}

	public function handleConfigureAction(): void {
		parent::handleConfigureAction();
		if (!FreshRSS_Auth::hasAccess()) {
			Minz_Error::error(403);
		}
		if (!Minz_Request::isPost()) {
			return;
		}
		if (!FreshRSS_Auth::isCsrfOk()) {
			Minz_Error::error(403);
		}
		$ajaxAction = Minz_Request::paramString('fas_action', plaintext: true);
		if (in_array($ajaxAction, ['models', 'summarize', 'set_feed_auto_summarize', 'cached_summary'], true)) {
			FetchAndSummarize\AjaxActions::dispatch($this, $ajaxAction);
			return;
		}
		if ($ajaxAction === 'clear_summary_cache') {
			try {
				$this->removeFile(self::SUMMARY_CACHE_FILE);
				$cleared = !$this->hasFile(self::SUMMARY_CACHE_FILE);
			} catch (Throwable $e) {
				$cleared = false;
			}
			if ($cleared) {
				Minz_Request::setGoodNotification(_t('ext.fetch_and_summarize.configure.cache_cleared'));
			} else {
				Minz_Request::setBadNotification(_t('ext.fetch_and_summarize.configure.cache_clear_failed'));
			}
			return;
		}

		$provider = Minz_Request::paramString('provider', plaintext: true);
		$model = trim(Minz_Request::paramString('model', plaintext: true));
		$apiUrl = trim(Minz_Request::paramString('api_url', plaintext: true));
		$prompt = is_string($_POST['prompt'] ?? null) ? $_POST['prompt'] : '';
		$key = Minz_Request::paramString('api_key', plaintext: true);
		$clearKey = Minz_Request::paramBoolean('clear_api_key');
		$rawLimit = Minz_Request::paramString('auto_summarize_limit', plaintext: true);

		try {
			$config = FetchAndSummarize\Settings::validate($provider, $model, $apiUrl, $prompt);
			$autoSummarizeLimit = FetchAndSummarize\Settings::validateAutoSummarizeLimit($rawLimit);
			$oldProvider = $this->getSetting('provider', 'openai');
			$oldApiUrl = $this->getSetting('api_url', FetchAndSummarize\Settings::DEFAULT_URLS[$oldProvider] ?? '');
			$updatedKey = FetchAndSummarize\Settings::configurationApiKey(
				$oldProvider,
				$oldApiUrl,
				$provider,
				$config['api_url'],
				$this->getSetting('api_key'),
				$key,
				$clearKey
			);
		} catch (InvalidArgumentException $e) {
			Minz_Request::setBadNotification($e->getMessage());
			return;
		}

		$userConfiguration = FreshRSS_Context::userConf();
		$extensions = $userConfiguration->extensions;
		$current = $extensions[$this->getName()] ?? [];
		if (!is_array($current)) {
			$current = [];
		}
		$extensions[$this->getName()] = array_merge($current, $config, [
			'api_key' => $updatedKey,
			'auto_summarize_limit' => $autoSummarizeLimit,
		]);
		$userConfiguration->_attribute('extensions', $extensions);
		$userConfiguration->save();
		Minz_Request::setGoodNotification(_t('ext.fetch_and_summarize.saved'));
	}

	public function getSetting(string $key, string $default = ''): string {
		$extensions = FreshRSS_Context::userConf()->extensions;
		$configuration = $extensions[$this->getName()] ?? [];
		$value = is_array($configuration) ? ($configuration[$key] ?? null) : null;
		return is_string($value) ? $value : $default;
	}

	public function getAutoSummarizeLimit(): int {
		$extensions = FreshRSS_Context::userConf()->extensions;
		$configuration = $extensions[$this->getName()] ?? [];
		$value = is_array($configuration) ? ($configuration['auto_summarize_limit'] ?? null) : null;
		if (is_int($value) && $value >= 0 && $value <= FetchAndSummarize\Settings::MAX_AUTO_SUMMARIZE_LIMIT) {
			return $value;
		}
		if (is_string($value)) {
			try {
				return FetchAndSummarize\Settings::validateAutoSummarizeLimit($value);
			} catch (InvalidArgumentException) {
				return FetchAndSummarize\Settings::DEFAULT_AUTO_SUMMARIZE_LIMIT;
			}
		}
		return FetchAndSummarize\Settings::DEFAULT_AUTO_SUMMARIZE_LIMIT;
	}

	/** @return list<int> */
	public function getAutoSummarizeFeedIds(): array {
		$extensions = FreshRSS_Context::userConf()->extensions;
		$configuration = $extensions[$this->getName()] ?? [];
		$value = is_array($configuration) ? ($configuration['auto_summarize_feeds'] ?? null) : null;
		return FetchAndSummarize\Settings::normalizeFeedIds($value);
	}

	public function getAutoQueue(): FetchAndSummarize\AutoQueue {
		return new FetchAndSummarize\AutoQueue($this->getExtensionUserPath());
	}

	/** @param list<int|string> $ids */
	public function onEntriesRead(array $ids, bool $isRead): void {
		if (!$isRead || $ids === []) {
			return;
		}
		try {
			$this->removeCachedSummaries(array_map('strval', $ids));
		} catch (Throwable $e) {
			Minz_Log::warning('FetchAndSummarize cache cleanup on mark-read failed (' . get_class($e) . ').');
		}
	}

	public function onUserMaintenance(): void {
		$this->pruneReadCachedSummaries();
	}

	public function onFeedBeforeActualize(FreshRSS_Feed $feed): FreshRSS_Feed {
		$this->autoQueuedPerFeed[$feed->id()] = 0;
		return $feed;
	}

	public function onEntryBeforeAdd(FreshRSS_Entry $entry): FreshRSS_Entry {
		try {
			if ($entry->isRead()) {
				return $entry;
			}
			$link = trim($entry->link());
			$guid = trim($entry->guid());
			if ($link === '' || $guid === '') {
				return $entry;
			}
			$feedId = (int)$entry->feedId();
			if ($feedId < 1 || !in_array($feedId, $this->getAutoSummarizeFeedIds(), true)) {
				return $entry;
			}
			if (FetchAndSummarize\Summarizer::hasPrependedSummary((string)$entry->content(false))) {
				return $entry;
			}
			$limit = $this->getAutoSummarizeLimit();
			$queuedCount = $this->autoQueuedPerFeed[$feedId] ?? 0;
			if ($limit > 0 && $queuedCount >= $limit) {
				return $entry;
			}
			if ($this->getAutoQueue()->enqueue($feedId, $entry->guid(), time())) {
				$this->autoQueuedPerFeed[$feedId] = $queuedCount + 1;
			}
		} catch (Throwable $e) {
			Minz_Log::warning('FetchAndSummarize auto-summarize enqueue failed (' . get_class($e) . ').');
		}
		return $entry;
	}

	/** @param array{provider:string,model:string,api_url:string,prompt:string} $settings @return array{summary:string,source:string}|null */
	public function getCachedSummary(string $entryId, string $link, string $feedContent, array $settings): ?array {
		if (!FetchAndSummarize\EntryId::isValid($entryId)) {
			return null;
		}
		$signature = self::summaryCacheSignature($link, $feedContent, $settings);
		foreach ($this->readSummaryCache() as $cache) {
			if ($cache['id'] === $entryId && $cache['signature'] === $signature) {
				return ['summary' => $cache['summary'], 'source' => $cache['source']];
			}
		}
		return null;
	}

	/** @param array{provider:string,model:string,api_url:string,prompt:string} $settings */
	public function cacheSummary(string $entryId, string $link, string $feedContent, array $settings, string $summary, string $source): void {
		if (!FetchAndSummarize\EntryId::isValid($entryId) || $summary === '' || strlen($summary) > FetchAndSummarize\ProviderClient::MAX_SUMMARY_BYTES || !in_array($source, ['article', 'feed'], true)) {
			return;
		}
		$entries = array_values(array_filter($this->readSummaryCache(), static fn (array $item): bool => $item['id'] !== $entryId));
		$entries[] = [
			'id' => $entryId,
			'signature' => self::summaryCacheSignature($link, $feedContent, $settings),
			'summary' => $summary,
			'source' => $source,
		];
		$this->saveFile(self::SUMMARY_CACHE_FILE, self::encodeSummaryCache($entries));
	}

	/** @param list<string> $entryIds */
	public function removeCachedSummaries(array $entryIds): void {
		$remove = [];
		foreach ($entryIds as $entryId) {
			if (FetchAndSummarize\EntryId::isValid($entryId)) {
				$remove[$entryId] = true;
			}
		}
		if ($remove === []) {
			return;
		}
		$entries = $this->readSummaryCache();
		if ($entries === []) {
			return;
		}
		$filtered = array_values(array_filter($entries, static fn (array $item): bool => !isset($remove[$item['id']])));
		if (count($filtered) === count($entries)) {
			return;
		}
		if ($filtered === []) {
			$this->removeFile(self::SUMMARY_CACHE_FILE);
			return;
		}
		$this->saveFile(self::SUMMARY_CACHE_FILE, self::encodeSummaryCache($filtered));
	}

	public function pruneReadCachedSummaries(): void {
		try {
			$entries = $this->readSummaryCache();
			if ($entries === []) {
				return;
			}
			$dao = FreshRSS_Factory::createEntryDao();
			$toRemove = [];
			foreach ($entries as $item) {
				$entry = $dao->searchById($item['id']);
				if ($entry === null || $entry->isRead()) {
					$toRemove[] = $item['id'];
				}
			}
			if ($toRemove !== []) {
				$this->removeCachedSummaries($toRemove);
			}
		} catch (Throwable $e) {
			Minz_Log::warning('FetchAndSummarize cache pruning failed (' . get_class($e) . ').');
		}
	}

	/** @return list<array{id:string,signature:string,summary:string,source:string}> */
	private function readSummaryCache(): array {
		$stored = $this->getFile(self::SUMMARY_CACHE_FILE);
		if (!is_string($stored) || $stored === '') {
			return [];
		}
		$decoded = json_decode($stored, true);
		$entries = is_array($decoded) ? ($decoded['entries'] ?? null) : null;
		if (!is_array($entries)) {
			return [];
		}
		$valid = [];
		foreach ($entries as $entry) {
			if (!is_array($entry) || !is_string($entry['id'] ?? null) || !FetchAndSummarize\EntryId::isValid($entry['id']) || !is_string($entry['signature'] ?? null) || !is_string($entry['summary'] ?? null) || strlen($entry['summary']) > FetchAndSummarize\ProviderClient::MAX_SUMMARY_BYTES || !in_array($entry['source'] ?? null, ['article', 'feed'], true)) {
				continue;
			}
			$valid[] = ['id' => $entry['id'], 'signature' => $entry['signature'], 'summary' => $entry['summary'], 'source' => $entry['source']];
		}
		return $valid;
	}

	/** @param list<array{id:string,signature:string,summary:string,source:string}> $entries */
	private static function encodeSummaryCache(array $entries): string {
		return json_encode(['entries' => $entries], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
	}


	/** @param array{provider:string,model:string,api_url:string,prompt:string} $settings */
	private static function summaryCacheSignature(string $link, string $feedContent, array $settings): string {
		return hash('sha256', serialize([
			$link,
			hash('sha256', $feedContent),
			$settings['provider'],
			$settings['model'],
			$settings['api_url'],
			FetchAndSummarize\Settings::prompt($settings['prompt']),
		]));
	}
}
