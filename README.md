# Fetch and Summarize

A per-user FreshRSS extension that fetches each article's original web page, extracts its text, and requests an AI summary. If a publisher blocks server-side fetching, the extension can fall back to the text included in the FreshRSS feed entry; this may be only an excerpt. It does not save raw article HTML or extracted article text. Manual summaries created via the **F&S** button are cached per user until the article is marked as read (or deleted), while optional per-feed automatic summaries are generated asynchronously by a CLI worker and prepended to stored entry content so mobile RSS apps (Capy Reader, FeedMe, etc.) receive them via FreshRSS APIs.

## This extension is built completely via AI.
I don't know much about FreshRSS extensions and I'm just a novice with PHP. So, I won't claim that I thoroughly understand how it works. But I tested it on my personal single-user FreshRSS setup for weeks without issues.

I understand most people have reservations about using slopcoded applications. Still, feel free to analyze, use, debug, revise, or otherwise comment on the code. The code is yours, hoping it will make your RSS setup a bit more useful.

## Requirements

- FreshRSS 1.28.2 or newer.
- PHP 8.1 or newer with `curl`, `dom`, `xml`, `mbstring`, and `filter` extensions enabled.
- Outbound HTTPS access to the selected provider. Ollama must be reachable from the FreshRSS server.

## Installation
Assuming you already have a running FreshRSS instance, installing the extension is just about dropping its folder into FreshRSS's `extensions/` directory and enabling it from the web UI.

### 1. Put the files in place

The goal is to have the extension's files at `<FreshRSS>/extensions/xExtension-FetchAndSummarize/`:

```bash
cd /.../FreshRSS/extensions
# or depending on your setup, /.../FreshRSS/public/extensions
sudo git clone https://github.com/cevvalkoala/xExtension-FetchAndSummarize
# make sure the web server user can read it (skip if not applicable)
sudo chown -R www-data:www-data xExtension-FetchAndSummarize
```

### 2. Enable it in FreshRSS

1. Open FreshRSS → **Settings (gear) → Extensions**.
2. Find **Fetch and Summarize** in the list and click **Enable**.
3. Click on the gears icon next to the extension's name, to open its configuration page.
4. Select a provider, set the API URL, enter the API key if required.
5. Click **Load models**. The models provided by your provider (or Ollama setup) will be listed in the box. Choose the one you like. Click **Save**.
6. Open the normal article stream and use **F&S** on an article.
7. Optionally, open a feed's manage/options page (or the subscription drawer) and enable **Automatically summarize new unread items in this feed**. Existing unread entries are not queued; only newly received unread items are queued.

The **F&S Unread** batch toolbar has been removed in version 2.0.0 in favor of per-feed automatic summarization backed by an async queue.

The summary action accepts only a FreshRSS entry ID and looks up its link in the current user's entry store. The feed-option action accepts only a positive feed ID and enabled flag (`1` or `0`), verifying the feed belongs to the current user. Neither action accepts article URLs from the browser. The configuration page can clear the current user's saved manual summary cache; save any settings changes first. Summaries already displayed in open tabs remain until reloaded, and requests in progress may repopulate the cache.

### 3. Schedule the auto-summarize queue worker (required for per-feed auto-summarization)

Feed refreshes never call the AI provider directly. During `entry_before_add`, opted-in feeds only enqueue `(feed_id, guid)` into a locked, atomic per-user queue (`auto_queue.json`). This prevents slow AI calls from stalling feed refreshes, sticking feed locks, or leaving uncommitted entries behind.

Schedule `cli/process-queue.php` via cron **as the same OS user that runs FreshRSS** (for example, `www-data`) so `auto_queue.json`, lock files, and SQLite databases (if used) stay writable by both web and CLI processes:

```cron
* * * * * www-data php /path/to/FreshRSS/extensions/xExtension-FetchAndSummarize/cli/process-queue.php --user=<username> --max-items=10 --max-seconds=300
```

Options:
- `--user=<username>` (required): FreshRSS username whose queue to process.
- `--freshrss-path=<dir>` (optional): FreshRSS installation root; defaults to three directories above `cli/process-queue.php`.
- `--max-items=<n>` (optional, default `0` = unlimited): maximum items attempted per invocation.
- `--max-seconds=<n>` (optional, default `0` = unlimited): wall-clock budget checked between items.

Overlapping cron invocations exit cleanly via `auto_worker.lock`. If provider settings or the API key are missing/invalid, the worker logs a safe warning and exits without dropping queued items.

**Mobile app first-sync timing:** Because summaries are generated asynchronously after ingestion, if Capy Reader, FeedMe, or another client syncs a brand-new item *before* `cli/process-queue.php` finishes summarizing it, that client may keep its locally cached un-summarized copy (depending on whether it re-fetches entries whose `lastModified` timestamp changed). Running the worker frequently (for example, every 1–2 minutes) reduces this window.

## Provider settings

The API URL is a base URL; the extension adds the provider endpoint. HTTPS is required for hosted providers. URLs cannot contain credentials, queries, or fragments. Model names are entered manually; there is no model-catalog request.

| Provider | Default API URL | Endpoint | Example model | API key |
| --- | --- | --- | --- | --- |
| OpenAI | `https://api.openai.com/v1` | `/chat/completions` | `gpt-4o-mini` | Required |
| Anthropic | `https://api.anthropic.com` | `/v1/messages` | `claude-3-7-sonnet-latest` | Required |
| Google Gemini | `https://generativelanguage.googleapis.com` | `/v1beta/models/{model}:generateContent` | `gemini-2.5-flash` | Required |
| OpenRouter | `https://openrouter.ai/api/v1` | `/chat/completions` | `openai/gpt-4o-mini` | Required |
| Ollama | `http://127.0.0.1:11435` | `/api/chat` | `llama3.2` | Not used |

Use **Load models** after choosing the provider and entering its API key to request model names. Keys are sent from the browser only to this FreshRSS server and are used server-side for the provider request; model lookup does not save them. The model field remains editable for custom or unavailable model names. For Ollama, the model must already be installed on the Ollama server. Ollama's default API port is commonly `11434`; this extension uses the planned example `11435`, so set the base URL to the port actually configured on your host. A typical same-host endpoint is `http://127.0.0.1:11434`.

When FreshRSS runs in a container, `127.0.0.1` addresses that container, not the Docker host. Configure the API URL to a service name or host address reachable from the FreshRSS container, and restrict that network path. Do not expose Ollama's unauthenticated API to an untrusted network.

## Configuration and privacy

Provider, model, API URL, prompt, key, opted-in feed IDs (`auto_summarize_feeds`), and the per-feed-per-refresh enqueue cap (`auto_summarize_limit`, default `10`, range `0–1000`, `0` = unlimited) are stored in the current user's FreshRSS configuration. **AI cost warning:** enabling auto-summarization on a high-volume feed queues every newly received unread item (up to `auto_summarize_limit` per refresh) and can incur significant API costs. The key field is always blank after saving; leaving it blank preserves the saved key only while the provider and API URL remain unchanged. Changing provider or URL clears the old key to prevent forwarding it to another endpoint. **Clear the saved API key** removes it explicitly.

The per-user manual summary cache (`summaries.json`) contains entry IDs, summaries, source labels, and non-reversible signatures; it does not contain API keys or article text. It has no entry or byte cap: manual summaries remain cached while entries are unread and are removed when entries are marked read (via FreshRSS's `entries_read` hook for single/direct reads, and during `freshrss_user_maintenance` for bulk mark-read actions or deleted entries). Auto-summarized entries are stored directly in FreshRSS's entry `content` with escaped semantic HTML (`<div>`, `<p>`, `<strong>`, `<br />`, `<hr />`) and never persist raw model HTML. The worker passes `is_read => null` and `is_favorite => null` to `EntryDAO::updateEntry()` so any read/star actions taken while an AI request was in flight are preserved. The queue file (`auto_queue.json`) contains only `(feed_id, guid, queued_at, attempts)`. Protect the data directory and backups with host filesystem permissions. Use HTTPS for FreshRSS and handle backups as sensitive data.

With hosted providers, extracted article text and the custom prompt are sent to that third party. Ollama can keep model processing on your own server, subject to its network configuration. Review each provider's privacy terms before use.

Article fetching is restricted to HTTP(S) public-routable destinations. Every resolved address is checked, the connection is pinned to a checked address, the connected address is verified, and every redirect is checked again. Private, loopback, link-local, reserved, and non-public addresses are rejected. The fetcher does not forward browser cookies or authorization headers. These controls apply to article URLs, not administrator-configured provider URLs.

Custom provider URLs, especially Ollama URLs, are server-side network destinations. Only trusted FreshRSS users should be permitted to configure them. On multi-user installations, restrict who can enable/configure this extension and apply outbound firewall controls; per-user settings alone do not make custom endpoints safe for untrusted users.

Fetched pages, feed excerpts, and model responses are treated as untrusted data. Article or feed text is sent as plain text with an explicit untrusted-data instruction; feed-provided text is identified to the model as potentially incomplete. Manual summary output is inserted with text-only DOM APIs; auto-summarized output prepended to entry content is escaped with `htmlspecialchars()`. Raw article HTML and extracted article/feed text are not persisted. JavaScript-rendered, paywalled, anti-bot-protected, or otherwise inaccessible pages may only provide the shorter text available in the feed, or may not yield usable text at all.

## Timeouts and limits

Article fetching has an 8-second connection timeout, a 45-second total budget, at most four redirects, and a 2 MB response cap. Extracted article text is capped at 50,000 bytes. Provider requests have an 8-second connection timeout and a 180-second total timeout, with no automatic retries. Make sure PHP's `max_execution_time`, PHP-FPM/FastCGI request timeout, and any reverse-proxy/web-server timeout allow at least four minutes plus overhead; otherwise the host may terminate the request before the provider returns.

## Development tests

Run the dependency-free test harness with PHP 8.1+ and the required extensions:

```sh
php tests/run.php
node tests/frontend.test.js
```

The tests use fake provider transports and fake DNS/HTTP transports. They do not call public websites or AI services. Manual live verification should use a public article URL and each configured provider; verify the Ollama URL from the FreshRSS host itself.

## License

This extension is dedicated to the public domain under CC0 1.0 Universal. See `LICENSE` for the full legal code.
