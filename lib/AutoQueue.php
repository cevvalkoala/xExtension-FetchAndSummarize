<?php
declare(strict_types=1);

namespace FetchAndSummarize;

final class AutoQueue {
	public const QUEUE_FILE = 'auto_queue.json';
	public const QUEUE_LOCK_FILE = 'auto_queue.lock';
	public const WORKER_LOCK_FILE = 'auto_worker.lock';
	public const SUMMARY_WRITE_LOCK_FILE = 'summary_write.lock';
	public const MISSING_GRACE_SECONDS = 300;
	public const MAX_ATTEMPTS = 3;

	private string $directory;

	public function __construct(string $directory) {
		$this->directory = rtrim($directory, "/\\");
	}

	public function enqueue(int $feedId, string $guid, int $now, bool $manual = false): bool {
		if ($feedId < 1 || trim($guid) === '') {
			return false;
		}
		return $this->withQueueLock(function () use ($feedId, $guid, $now, $manual): bool {
			$items = $this->readItemsUnlocked();
			$newItem = null;
			foreach ($items as $index => $item) {
				if ($item['feed_id'] === $feedId && $item['guid'] === $guid) {
					if ($manual && !$item['manual']) {
						$item['manual'] = true;
						$item['attempts'] = 0;
						$newItem = $item;
						array_splice($items, $index, 1);
						break;
					}
					return false;
				}
			}
			$newItem ??= [
				'feed_id' => $feedId,
				'guid' => $guid,
				'queued_at' => $now,
				'attempts' => 0,
				'manual' => $manual,
			];
			if ($manual) {
				// Keep manual requests FIFO, ahead of automatic work, including queues written by older versions.
				$manualItems = [];
				$automaticItems = [];
				foreach ($items as $item) {
					if ($item['manual']) $manualItems[] = $item;
					else $automaticItems[] = $item;
				}
				$items = array_merge($manualItems, [$newItem], $automaticItems);
			} else {
				$items[] = $newItem;
			}
			$this->writeItemsUnlocked($items);
			return true;
		});
	}

	/**
	 * @return list<array{feed_id:int,guid:string,queued_at:int,attempts:int,manual:bool}>
	 */
	public function snapshot(): array {
		if (!is_file($this->queuePath())) {
			return [];
		}
		return $this->withQueueLock(fn (): array => $this->readItemsUnlocked());
	}

	// The worker's snapshot may be stale if an automatic job was promoted to manual in the meantime.
	public function updateItem(int $feedId, string $guid, int $attempts, ?bool $expectedManual = null): void {
		if ($feedId < 1 || trim($guid) === '' || !is_file($this->queuePath())) {
			return;
		}
		$attempts = max(0, $attempts);
		$this->withQueueLock(function () use ($feedId, $guid, $attempts, $expectedManual): void {
			$items = $this->readItemsUnlocked();
			$changed = false;
			foreach ($items as &$item) {
				if ($item['feed_id'] === $feedId && $item['guid'] === $guid && ($expectedManual === null || $item['manual'] === $expectedManual)) {
					$item['attempts'] = $attempts;
					$changed = true;
					break;
				}
			}
			unset($item);
			if ($changed) {
				$this->writeItemsUnlocked($items);
			}
		});
	}

	// An expected type prevents stale automatic cleanup from deleting a promoted manual request.
	public function remove(int $feedId, string $guid, ?bool $expectedManual = null): void {
		if ($feedId < 1 || trim($guid) === '' || !is_file($this->queuePath())) {
			return;
		}
		$this->withQueueLock(function () use ($feedId, $guid, $expectedManual): void {
			$items = $this->readItemsUnlocked();
			$filtered = array_values(array_filter(
				$items,
				static fn (array $item): bool => !($item['feed_id'] === $feedId && $item['guid'] === $guid && ($expectedManual === null || $item['manual'] === $expectedManual))
			));
			if (count($filtered) === count($items)) {
				return;
			}
			if ($filtered === []) {
				$path = $this->queuePath();
				if (is_file($path)) {
					@unlink($path);
				}
				return;
			}
			$this->writeItemsUnlocked($filtered);
		});
	}

	public function count(): int {
		if (!is_file($this->queuePath())) {
			return 0;
		}
		return count($this->snapshot());
	}

	/**
	 * @return resource|null Returns the open lock handle if acquired, or null if another worker holds it.
	 */
	public function acquireWorkerLock() {
		$this->ensureDirectory();
		$handle = @fopen($this->path(self::WORKER_LOCK_FILE), 'c+');
		if (!is_resource($handle)) {
			throw new \RuntimeException('Could not open auto-summarize worker lock file.');
		}
		if (!flock($handle, LOCK_EX | LOCK_NB)) {
			fclose($handle);
			return null;
		}
		return $handle;
	}

	/**
	 * @param resource|null $handle
	 */
	public function releaseWorkerLock($handle): void {
		if (is_resource($handle)) {
			@flock($handle, LOCK_UN);
			@fclose($handle);
		}
	}

	/**
	 * @template T
	 * @param callable():T $callback
	 * @return T
	 */
	private function withQueueLock(callable $callback): mixed {
		return $this->withLock(self::QUEUE_LOCK_FILE, $callback);
	}

	/**
	 * @template T
	 * @param callable():T $callback
	 * @return T
	 */
	public function withSummaryWriteLock(callable $callback): mixed {
		return $this->withLock(self::SUMMARY_WRITE_LOCK_FILE, $callback);
	}

	/**
	 * @template T
	 * @param callable():T $callback
	 * @return T
	 */
	private function withLock(string $filename, callable $callback): mixed {
		$this->ensureDirectory();
		$handle = @fopen($this->path($filename), 'c+');
		if (!is_resource($handle)) {
			throw new \RuntimeException('Could not open extension lock file.');
		}
		try {
			if (!flock($handle, LOCK_EX)) {
				throw new \RuntimeException('Could not acquire extension lock.');
			}
			return $callback();
		} finally {
			@flock($handle, LOCK_UN);
			@fclose($handle);
		}
	}

	/**
	 * @return list<array{feed_id:int,guid:string,queued_at:int,attempts:int,manual:bool}>
	 */
	private function readItemsUnlocked(): array {
		$path = $this->queuePath();
		if (!is_file($path)) {
			return [];
		}
		$raw = @file_get_contents($path);
		if (!is_string($raw) || $raw === '') {
			throw new \RuntimeException('Could not read the summary queue; the existing file was left untouched.');
		}
		$decoded = json_decode($raw, true);
		$items = is_array($decoded) ? ($decoded['items'] ?? null) : null;
		if (!is_array($items) || !array_is_list($items)) {
			throw new \RuntimeException('The summary queue is invalid; the existing file was left untouched.');
		}
		$valid = [];
		foreach ($items as $item) {
			if (
				!is_array($item)
				|| !is_int($item['feed_id'] ?? null)
				|| $item['feed_id'] < 1
				|| !is_string($item['guid'] ?? null)
				|| trim($item['guid']) === ''
				|| !is_int($item['queued_at'] ?? null)
				|| !is_int($item['attempts'] ?? null)
				|| $item['attempts'] < 0
				|| (array_key_exists('manual', $item) && !is_bool($item['manual']))
			) {
				throw new \RuntimeException('The summary queue contains an invalid item; the existing file was left untouched.');
			}
			$valid[] = [
				'feed_id' => $item['feed_id'],
				'guid' => $item['guid'],
				'queued_at' => $item['queued_at'],
				'attempts' => $item['attempts'],
				'manual' => ($item['manual'] ?? false) === true,
			];
		}
		return $valid;
	}

	/**
	 * @param list<array{feed_id:int,guid:string,queued_at:int,attempts:int,manual:bool}> $items
	 */
	private function writeItemsUnlocked(array $items): void {
		$encoded = json_encode(
			['items' => array_values($items)],
			JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
		);
		$tmp = @tempnam($this->directory, 'fas_q_');
		if (!is_string($tmp)) {
			throw new \RuntimeException('Could not create temporary auto-summarize queue file.');
		}
		try {
			$written = @file_put_contents($tmp, $encoded, LOCK_EX);
			if ($written === false || $written !== strlen($encoded)) {
				throw new \RuntimeException('Could not write temporary auto-summarize queue file.');
			}
			if (!@rename($tmp, $this->queuePath())) {
				throw new \RuntimeException('Could not atomically replace auto-summarize queue file.');
			}
		} catch (\Throwable $e) {
			if (is_file($tmp)) {
				@unlink($tmp);
			}
			throw $e;
		}
	}

	private function ensureDirectory(): void {
		if ($this->directory === '') {
			throw new \RuntimeException('Auto-summarize queue directory is empty.');
		}
		if (!is_dir($this->directory) && !@mkdir($this->directory, 0770, true) && !is_dir($this->directory)) {
			throw new \RuntimeException('Could not create auto-summarize queue directory.');
		}
	}

	private function queuePath(): string {
		return $this->path(self::QUEUE_FILE);
	}

	private function path(string $filename): string {
		return $this->directory . DIRECTORY_SEPARATOR . $filename;
	}
}
