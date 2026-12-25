<?php
declare(strict_types=1);

namespace FetchAndSummarize;

final class QueueWorker {
	/**
	 * @param callable(\FetchAndSummarizeExtension,string,string):array{summary:string,source:'article'|'feed'}|null $summarizer
	 * @param callable(string):string|null $labelForSource
	 * @param callable():int|null $clock
	 * @param callable(string):void|null $progress Receives status messages without article URLs or contents.
	 * @return array{locked:bool,invalid_config:bool,processed:int,summarized:int,removed:int,retried:int,kept_missing:int}
	 */
	public static function run(
		\FetchAndSummarizeExtension $extension,
		object $entryDao,
		AutoQueue $queue,
		int $maxItems = 0,
		int $maxSeconds = 0,
		?callable $summarizer = null,
		?callable $labelForSource = null,
		?callable $clock = null,
		?callable $progress = null
	): array {
		$stats = [
			'locked' => false,
			'invalid_config' => false,
			'processed' => 0,
			'summarized' => 0,
			'removed' => 0,
			'retried' => 0,
			'kept_missing' => 0,
		];
		$lock = $queue->acquireWorkerLock();
		if ($lock === null) {
			$stats['locked'] = true;
			return $stats;
		}
		$summarizer ??= static fn (\FetchAndSummarizeExtension $ext, string $link, string $feedContent): array => Summarizer::summarize($ext, $link, $feedContent);
		$labelForSource ??= static function (string $source): string {
			$key = $source === 'feed'
				? 'ext.fetch_and_summarize.summary_source_feed'
				: 'ext.fetch_and_summarize.summary_source_article';
			if (function_exists('_t')) {
				$translated = _t($key);
				if (is_string($translated) && $translated !== '' && $translated !== $key) {
					return $translated;
				}
			}
			return $source === 'feed'
				? 'Summary source: text provided in the feed item.'
				: 'Summary source: article fetched from the publisher\'s server.';
		};
		$clock ??= static fn (): int => time();

		try {
			try {
				$provider = $extension->getSetting('provider', 'openai');
				Settings::validate(
					$provider,
					$extension->getSetting('model'),
					$extension->getSetting('api_url', Settings::DEFAULT_URLS[$provider] ?? ''),
					$extension->getSetting('prompt')
				);
				if ($provider !== 'ollama' && trim($extension->getSetting('api_key')) === '') {
					throw new \InvalidArgumentException('Missing API key.');
				}
			} catch (\Throwable $e) {
				self::logWarning('FetchAndSummarize auto-summarize worker skipped due to invalid settings (' . get_class($e) . ').');
				$stats['invalid_config'] = true;
				return $stats;
			}

			if ($progress !== null) {
				$progress('Checking the queue...');
			}
			$items = $queue->snapshot();
			if ($progress !== null) {
				$progress('Queued items at start: ' . count($items) . '.');
			}
			if ($items === []) {
				return $stats;
			}
			$startTime = $clock();
			$maxItems = max(0, $maxItems);
			$maxSeconds = max(0, $maxSeconds);
			$initialAutomatic = [];
			foreach ($items as $item) {
				if (!$item['manual']) $initialAutomatic[serialize([$item['feed_id'], $item['guid']])] = true;
			}
			$visited = [];

			while (true) {
				if ($maxItems > 0 && $stats['processed'] >= $maxItems) {
					break;
				}
				if ($maxSeconds > 0 && ($clock() - $startTime) >= $maxSeconds) {
					break;
				}
				// Re-read between jobs so a manual request arriving during an AI call can run next.
				$items = $queue->snapshot();
				$item = null;
				foreach ($items as $candidate) {
					$key = serialize([$candidate['feed_id'], $candidate['guid'], $candidate['manual']]);
					if ($candidate['manual'] && !isset($visited[$key])) {
						$item = $candidate;
						break;
					}
				}
				if ($item === null) {
					foreach ($items as $candidate) {
						$key = serialize([$candidate['feed_id'], $candidate['guid'], $candidate['manual']]);
						$identity = serialize([$candidate['feed_id'], $candidate['guid']]);
						if (!$candidate['manual'] && isset($initialAutomatic[$identity]) && !isset($visited[$key])) {
							$item = $candidate;
							break;
						}
					}
				}
				if ($item === null) break;
				$visited[serialize([$item['feed_id'], $item['guid'], $item['manual']])] = true;

				$feedId = $item['feed_id'];
				$guid = $item['guid'];
				$isManual = $item['manual'];
				if (!$isManual && !in_array($feedId, $extension->getAutoSummarizeFeedIds(), true)) {
					$queue->remove($feedId, $guid, false);
					$stats['removed']++;
					continue;
				}

				$entry = $entryDao->searchByGuid($feedId, $guid);
				if ($entry === null) {
					if (($clock() - $item['queued_at']) < AutoQueue::MISSING_GRACE_SECONDS) {
						$stats['kept_missing']++;
					} else {
						$queue->remove($feedId, $guid, $isManual);
						$stats['removed']++;
					}
					continue;
				}

				$feedContent = (string)$entry->content(false);
				$link = trim((string)$entry->link());
				$alreadySummarized = Summarizer::hasPrependedSummary($feedContent);
				if ((!$isManual && $entry->isRead()) || $alreadySummarized || $link === '') {
					$queue->remove($feedId, $guid, $alreadySummarized || $link === '' ? null : $isManual);
					$stats['removed']++;
					continue;
				}

				$stats['processed']++;
				if ($progress !== null) {
					$progress('Processing article ' . $stats['processed'] . ' (fetching and requesting a summary; this may take several minutes)...');
				}
				try {
					$result = $summarizer($extension, $link, $feedContent);
					$saved = $queue->withSummaryWriteLock(static function () use ($entryDao, $feedId, $guid, $entry, $result, $labelForSource, $clock, $isManual): bool {
						$fresh = $entryDao->searchByGuid($feedId, $guid);
						if ($fresh === null || (!$isManual && $fresh->isRead())) return false;
						if ($fresh->hash() !== $entry->hash() || $fresh->link() !== $entry->link()) {
							throw new \RuntimeException('The article changed while it was being summarized.');
						}
						return Summarizer::saveSummary($entryDao, $fresh, $result['summary'], $labelForSource($result['source']), $clock());
					});
					if ($saved) $stats['summarized']++;
					$queue->remove($feedId, $guid, $saved ? null : $isManual);
					if ($progress !== null) {
						$progress('Finished article ' . $stats['processed'] . '.');
					}
				} catch (\Throwable $e) {
					self::logWarning('FetchAndSummarize auto-summarize worker failed (' . get_class($e) . ').');
					$nextAttempts = $item['attempts'] + 1;
					if ($nextAttempts >= AutoQueue::MAX_ATTEMPTS) {
						$queue->remove($feedId, $guid, $isManual);
						$stats['removed']++;
					} else {
						$queue->updateItem($feedId, $guid, $nextAttempts, $isManual);
						$stats['retried']++;
					}
					if ($progress !== null) {
						$progress('Article ' . $stats['processed'] . ' failed; ' . ($nextAttempts >= AutoQueue::MAX_ATTEMPTS ? 'retry limit reached.' : 'it will be retried on a later run.'));
					}
				}
			}
		} finally {
			$queue->releaseWorkerLock($lock);
		}

		return $stats;
	}

	private static function logWarning(string $message): void {
		if (class_exists('Minz_Log')) {
			\Minz_Log::warning($message);
		}
	}
}
