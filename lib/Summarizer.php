<?php
declare(strict_types=1);

namespace FetchAndSummarize;

final class Summarizer {
	public const SUMMARY_CLASS = 'fetchandsummarize-summary';
	public const SEPARATOR_CLASS = 'fetchandsummarize-separator';
	private const SUMMARY_MARKER = 'class="' . self::SUMMARY_CLASS . '"';

	/**
	 * @return array{summary:string,source:'article'|'feed'}
	 */
	public static function summarize(
		\FetchAndSummarizeExtension $extension,
		string $link,
		string $feedContent,
		?ArticleFetcher $fetcher = null,
		?ArticleExtractor $extractor = null,
		?ProviderClient $client = null
	): array {
		$provider = $extension->getSetting('provider', 'openai');
		$config = Settings::validate(
			$provider,
			$extension->getSetting('model'),
			$extension->getSetting('api_url', Settings::DEFAULT_URLS[$provider] ?? ''),
			$extension->getSetting('prompt')
		);
		$config['api_key'] = $extension->getSetting('api_key');
		return self::summarizeWithConfig($config, $link, $feedContent, $fetcher, $extractor, $client);
	}

	/**
	 * @param array{provider:string,model:string,api_url:string,prompt:string,api_key:string} $config
	 * @return array{summary:string,source:'article'|'feed'}
	 */
	public static function summarizeWithConfig(
		array $config,
		string $link,
		string $feedContent,
		?ArticleFetcher $fetcher = null,
		?ArticleExtractor $extractor = null,
		?ProviderClient $client = null
	): array {
		if ($config['provider'] !== 'ollama' && trim($config['api_key']) === '') {
			throw new \InvalidArgumentException('Save an API key in the extension settings before requesting a summary.');
		}
		$fetcher ??= new ArticleFetcher();
		$extractor ??= new ArticleExtractor();
		$client ??= new ProviderClient();
		$feedExcerpt = false;
		try {
			// FreshRSS stores entry links HTML-encoded (for example, "&amp;" between query parameters).
			$page = $fetcher->fetch(htmlspecialchars_decode($link, ENT_QUOTES));
			$text = $extractor->extract($page['html']);
		} catch (\RuntimeException $fetchError) {
			try {
				$cleanFeedContent = self::stripPrependedSummary($feedContent);
				$text = $extractor->extractFeedContent($cleanFeedContent);
				$feedExcerpt = true;
			} catch (\RuntimeException) {
				throw $fetchError;
			}
		}
		$summary = $client->summarize($config, $text, $feedExcerpt);
		return [
			'summary' => $summary,
			'source' => $feedExcerpt ? 'feed' : 'article',
		];
	}

	public static function hasPrependedSummary(string $html): bool {
		return str_contains($html, self::SUMMARY_MARKER);
	}

	public static function stripPrependedSummary(string $html): string {
		if (!self::hasPrependedSummary($html)) {
			return $html;
		}
		$pattern = '/^\s*<div class="' . preg_quote(self::SUMMARY_CLASS, '/') . '">.*?<\/div>\s*(?:<hr class="' . preg_quote(self::SEPARATOR_CLASS, '/') . '"\s*\/?>\s*)?/su';
		$stripped = preg_replace($pattern, '', $html, 1);
		return is_string($stripped) ? $stripped : $html;
	}

	/** Save against a freshly loaded entry without resetting its feed hash or read/favorite state. */
	public static function saveSummary(object $entryDao, object $entry, string $summary, string $sourceLabel, int $now): bool {
		$content = (string)$entry->content(false);
		if (self::hasPrependedSummary($content)) {
			return false;
		}
		$values = $entry->toArray();
		$values['content'] = self::formatPrependedSummary($summary, $sourceLabel) . $content;
		$values['lastModified'] = $now;
		// FreshRSS 1.28 uses lastUserModified for API synchronization; newer releases also use lastModified.
		$values['lastUserModified'] = max((int)($values['lastUserModified'] ?? 0), $now);
		$values['is_read'] = null;
		$values['is_favorite'] = null;
		if ($entryDao->updateEntry($values) === false) {
			throw new \RuntimeException('The summary could not be saved to the article.');
		}
		return true;
	}

	public static function formatPrependedSummary(string $summary, string $sourceLabel): string {
		$escapedLabel = htmlspecialchars($sourceLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$normalized = str_replace(["\r\n", "\r"], "\n", trim($summary));
		$paragraphs = preg_split('/\n{2,}/', $normalized) ?: [$normalized];
		$bodyParts = [];
		foreach ($paragraphs as $paragraph) {
			if ($paragraph === '') {
				continue;
			}
			$escapedParagraph = htmlspecialchars($paragraph, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
			$bodyParts[] = '<p>' . str_replace("\n", "<br />\n", $escapedParagraph) . '</p>';
		}
		return '<div class="' . self::SUMMARY_CLASS . '"><p><strong>' . $escapedLabel . '</strong></p>'
			. implode('', $bodyParts)
			. '</div><hr class="' . self::SEPARATOR_CLASS . '" />';
	}
}
