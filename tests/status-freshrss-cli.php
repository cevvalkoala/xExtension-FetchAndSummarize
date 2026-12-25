<?php
declare(strict_types=1);

require_once getenv('FAS_TEST_PROJECT_ROOT') . '/lib/bootstrap.php';

function cliInitUser(string $user): void {}

final class Minz_Translate {
	public static function reset(string $language): void {}
}

final class FreshRSS_Context {
	public static function userConf(): object {
		return (object)['language' => 'en'];
	}
}

final class Minz_ExtensionManager {
	public static function isExtensionEnabled(string $name): bool {
		return $name === 'FetchAndSummarize';
	}

	public static function findExtension(string $name): ?FetchAndSummarizeExtension {
		return $name === 'FetchAndSummarize' ? new FetchAndSummarizeExtension() : null;
	}
}

final class FetchAndSummarizeExtension {
	public function getAutoQueue(): FetchAndSummarize\AutoQueue {
		return new FetchAndSummarize\AutoQueue((string)getenv('FAS_TEST_QUEUE_DIR'));
	}
}
