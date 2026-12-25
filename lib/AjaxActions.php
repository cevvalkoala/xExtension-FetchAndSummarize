<?php
declare(strict_types=1);

namespace FetchAndSummarize;

final class AjaxActions {
	public static function dispatch(\FetchAndSummarizeExtension $extension, string $action): never {
		if (!\FreshRSS_Auth::hasAccess()) {
			self::respond(403, ['error' => 'Your FreshRSS session is not authorized for this action.']);
		}
		if (!\Minz_Request::isPost()) {
			self::respond(405, ['error' => 'Use the extension settings or an article action.']);
		}
		if (!\FreshRSS_Auth::isCsrfOk()) {
			self::respond(403, ['error' => 'The security token expired. Reload FreshRSS and try again.']);
		}
		if ($action === 'models') {
			self::models($extension);
		}
		if ($action === 'summarize') {
			self::summarize($extension);
		}
		if ($action === 'set_feed_auto_summarize') {
			self::setFeedAutoSummarize($extension);
		}
		self::respond(400, ['error' => 'The requested extension action is invalid.']);
	}

	private static function setFeedAutoSummarize(\FetchAndSummarizeExtension $extension): never {
		$feedId = filter_var(
			\Minz_Request::paramString('feed_id', plaintext: true),
			FILTER_VALIDATE_INT,
			['options' => ['min_range' => 1]]
		);
		if ($feedId === false) {
			self::respond(400, ['error' => 'The feed identifier is invalid.']);
		}
		$rawEnabled = \Minz_Request::paramString('enabled', plaintext: true);
		if ($rawEnabled !== '1' && $rawEnabled !== '0') {
			self::respond(400, ['error' => 'The auto-summarize setting must be enabled or disabled.']);
		}
		$enabled = $rawEnabled === '1';

		try {
			$feed = \FreshRSS_Factory::createFeedDao()->searchById($feedId);
			if ($feed === null) {
				self::respond(404, ['error' => 'This feed is no longer available in your FreshRSS account.']);
			}
			$userConfiguration = \FreshRSS_Context::userConf();
			$extensions = $userConfiguration->extensions;
			$current = $extensions[$extension->getName()] ?? [];
			if (!is_array($current)) {
				$current = [];
			}
			$feedIds = Settings::normalizeFeedIds($current['auto_summarize_feeds'] ?? []);
			if ($enabled) {
				$feedIds[] = $feedId;
				$feedIds = Settings::normalizeFeedIds($feedIds);
			} else {
				$feedIds = array_values(array_filter($feedIds, static fn (int $id): bool => $id !== $feedId));
			}
			$current['auto_summarize_feeds'] = $feedIds;
			$extensions[$extension->getName()] = $current;
			$userConfiguration->_attribute('extensions', $extensions);
			$userConfiguration->save();
			self::respond(200, [
				'feedId' => $feedId,
				'enabled' => $enabled,
				'autoSummarizeFeeds' => $feedIds,
			]);
		} catch (\Throwable $e) {
			\Minz_Log::warning('FetchAndSummarize feed option update failed (' . get_class($e) . ').');
			self::respond(500, ['error' => 'The feed auto-summarize option could not be saved.']);
		}
	}

	private static function models(\FetchAndSummarizeExtension $extension): never {
		try {
			$provider = \Minz_Request::paramString('provider', plaintext: true);
			$submittedKey = \Minz_Request::paramString('api_key', plaintext: true);
			$lookup = Settings::validateModelLookup(
				$provider,
				trim(\Minz_Request::paramString('api_url', plaintext: true)),
				$submittedKey
			);
			$savedProvider = $extension->getSetting('provider', 'openai');
			$lookup['api_key'] = Settings::modelLookupKey(
				$lookup['provider'],
				$lookup['api_url'],
				$lookup['api_key'],
				$savedProvider,
				$extension->getSetting('api_url', Settings::DEFAULT_URLS[$savedProvider] ?? ''),
				$extension->getSetting('api_key')
			);
			if ($provider !== 'ollama' && trim($lookup['api_key']) === '') {
				self::respond(400, ['error' => 'Enter an API key before loading provider models.']);
			}
			self::respond(200, ['models' => (new ProviderClient())->listModels($lookup)]);
		} catch (\InvalidArgumentException $e) {
			self::respond(400, ['error' => $e->getMessage()]);
		} catch (\Throwable $e) {
			\Minz_Log::warning('FetchAndSummarize model lookup failed (' . get_class($e) . ').');
			$message = $e instanceof \RuntimeException ? $e->getMessage() : 'The provider models could not be loaded. Check the provider settings and try again.';
			self::respond(422, ['error' => $message]);
		}
	}

	private static function summarize(\FetchAndSummarizeExtension $extension): never {
		$id = \Minz_Request::paramString('id', plaintext: true);
		if (!EntryId::isValid($id)) {
			self::respond(400, ['error' => 'The article identifier is invalid.']);
		}
		$dao = \FreshRSS_Factory::createEntryDao();
		$entry = $dao->searchById($id);
		if ($entry === null || trim($entry->link()) === '') {
			self::respond(404, ['error' => 'This article is no longer available in your FreshRSS account.']);
		}

		try {
			$feedContent = (string)$entry->content(false);
			if (Summarizer::hasPrependedSummary($feedContent)) {
				self::respond(200, ['alreadySummarized' => true, 'message' => _t('ext.fetch_and_summarize.already_summarized')]);
			}
			$provider = $extension->getSetting('provider', 'openai');
			$config = Settings::validate(
				$provider,
				$extension->getSetting('model'),
				$extension->getSetting('api_url', Settings::DEFAULT_URLS[$provider] ?? ''),
				$extension->getSetting('prompt')
			);
			$config['api_key'] = $extension->getSetting('api_key');
			if ($provider !== 'ollama' && trim($config['api_key']) === '') {
				throw new \InvalidArgumentException('Save an API key in the extension settings before requesting a summary.');
			}
			$queue = $extension->getAutoQueue();
			$enqueueManual = static function () use ($queue, $entry): void {
				$feedId = (int)$entry->feedId();
				$guid = $entry->guid();
				if ($feedId < 1 || trim($guid) === '') {
					throw new \RuntimeException('This article cannot be added to the summary queue.');
				}
				$queue->enqueue($feedId, $guid, time(), true);
			};
			$lock = $queue->acquireWorkerLock();
			if ($lock === null) {
				$enqueueManual();
				self::respond(200, ['queued' => true]);
			}
			try {
				$queued = $queue->count() > 0;
				if ($queued) {
					$enqueueManual();
				} else {
					$result = Summarizer::summarizeWithConfig($config, $entry->link(), $feedContent);
					$label = _t($result['source'] === 'feed' ? 'ext.fetch_and_summarize.summary_source_feed' : 'ext.fetch_and_summarize.summary_source_article');
					$saveStatus = $queue->withSummaryWriteLock(static function () use ($dao, $id, $entry, $result, $label): string {
						$fresh = $dao->searchById($id);
						if ($fresh === null) return 'missing';
						if ($fresh->hash() !== $entry->hash() || $fresh->link() !== $entry->link()) return 'changed';
						return Summarizer::saveSummary($dao, $fresh, $result['summary'], $label, time()) ? 'saved' : 'existing';
					});
				}
			} finally {
				$queue->releaseWorkerLock($lock);
			}
			if ($queued) {
				self::respond(200, ['queued' => true]);
			}
			if ($saveStatus === 'missing') {
				self::respond(404, ['error' => 'This article is no longer available in your FreshRSS account.']);
			}
			if ($saveStatus === 'changed') {
				self::respond(409, ['error' => 'The article changed while it was being summarized. Reload it and try again.']);
			}
			if ($saveStatus === 'existing') {
				self::respond(200, ['alreadySummarized' => true, 'message' => _t('ext.fetch_and_summarize.already_summarized')]);
			}
			try {
				if (function_exists('invalidateHttpCache')) {
					invalidateHttpCache();
				}
			} catch (\Throwable $e) {
				\Minz_Log::warning('FetchAndSummarize HTTP cache invalidation failed (' . get_class($e) . ').');
			}
			self::respond(200, $result);
		} catch (\InvalidArgumentException $e) {
			self::respond(400, ['error' => $e->getMessage()]);
		} catch (\Throwable $e) {
			// Do not log exception messages: transport libraries may include URLs or other sensitive data.
			\Minz_Log::warning('FetchAndSummarize request failed (' . get_class($e) . ').');
			$message = $e instanceof \RuntimeException ? $e->getMessage() : 'The article could not be summarized. Check the extension settings and try again.';
			self::respond(422, ['error' => $message]);
		}
	}

	/** @param array<string,mixed> $payload */
	private static function respond(int $status, array $payload): never {
		http_response_code($status);
		header('Content-Type: application/json; charset=utf-8');
		header('Cache-Control: no-store');
		header('X-Content-Type-Options: nosniff');
		echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
		exit;
	}
}
