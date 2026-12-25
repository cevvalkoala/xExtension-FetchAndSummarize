<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/bootstrap.php';

final class FetchAndSummarizeExtension extends Minz_Extension {
	/** @var array<int,int> */
	private array $autoQueuedPerFeed = [];

	public function init(): void {
		parent::init();
		$this->registerTranslates();
		$this->registerHook('js_vars', [$this, 'jsVars']);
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
			'modelsUrl' => Minz_Url::display(['c' => 'extension', 'a' => 'configure', 'params' => ['e' => $this->getName(), 'fas_action' => 'models']], 'php'),
			'feedOptionUrl' => Minz_Url::display(['c' => 'extension', 'a' => 'configure', 'params' => ['e' => $this->getName(), 'fas_action' => 'set_feed_auto_summarize']], 'php'),
			'autoSummarizeFeeds' => $this->getAutoSummarizeFeedIds(),
			'i18n' => [
				'button' => _t('ext.fetch_and_summarize.button'),
				'loading' => _t('ext.fetch_and_summarize.loading'),
				'queued' => _t('ext.fetch_and_summarize.queued'),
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
		if (in_array($ajaxAction, ['models', 'summarize', 'set_feed_auto_summarize'], true)) {
			FetchAndSummarize\AjaxActions::dispatch($this, $ajaxAction);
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

}
