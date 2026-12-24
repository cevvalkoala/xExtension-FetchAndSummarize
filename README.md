# Fetch and Summarize

A [FreshRSS](https://freshrss.org/) extension that summarizes articles with AI.

- **Summarize on demand:** click the **F&S** button on any article.
- **Summarize automatically:** switch it on for the feeds you choose. New articles are summarized in the background, and the summary appears at the top of the article, including in mobile apps that sync with FreshRSS.
- **Use the AI you like:** OpenAI, Anthropic, Google Gemini, OpenRouter, or your own Ollama server.

The extension downloads the original web page and summarizes that. If the website blocks the download, it summarizes the text included in the feed instead, and says so above the summary.

> **This extension was built entirely with AI.** I don't know much about FreshRSS extensions and I'm a novice with PHP, so I won't claim to understand every detail. I understand if you have reservations about that. You are welcome to read, use, fix, or change the code.

## What you need

- A working FreshRSS, version **1.28 or newer**
- PHP **8.1 or newer** with `curl`, `dom`, `mbstring`, and `filter` (a working FreshRSS normally has these already)
- **One** of these:
  - an API key from OpenAI, Anthropic, Google Gemini, or OpenRouter (these services usually charge for use), or
  - an [Ollama](https://ollama.com/) server that FreshRSS can reach (no API key needed)

## Installation

There are two parts. **Part 1** gives you the F&S button. **Part 2** is only needed for automatic summaries.

First, find out how your FreshRSS runs, and follow the matching instructions:

- **Docker:** you started FreshRSS with `docker run` or `docker compose`.
- **Regular server:** FreshRSS is a folder on your server, often `/var/www/freshrss/public`.

Type the commands in a terminal on the computer that runs FreshRSS.

### Part 1: Install the extension

#### Step 1. Copy the files

**Regular server.** If your FreshRSS extensions are not in `/var/www/freshrss/public`, change the path in the first line:

```sh
cd /var/www/freshrss/public/extensions
sudo git clone https://github.com/cevvalkoala/xExtension-FetchAndSummarize
sudo chown -R www-data:www-data xExtension-FetchAndSummarize
```

**Docker.** If your container is not called `freshrss`, change the name in the last line. `docker ps` lists your containers; the name is in the last column.

```sh
git clone https://github.com/cevvalkoala/xExtension-FetchAndSummarize
docker cp xExtension-FetchAndSummarize freshrss:/var/www/freshrss/public/extensions/
```

If `/var/www/freshrss/public/extensions` is not stored in a Docker volume, repeat the `docker cp` command whenever you recreate the container.

<details>
<summary>I don't have <code>git</code></summary>

On the GitHub page of this project, choose **Code → Download ZIP** and unzip it. Rename the folder to exactly `xExtension-FetchAndSummarize`, then copy it into the FreshRSS `extensions` folder (or use the `docker cp` command above).

</details>

When you are done, this file should exist:
`freshrss/public/extensions/xExtension-FetchAndSummarize/metadata.json`

#### Step 2. Turn it on

1. Open FreshRSS in your browser.
2. Click the **gear icon**, then **Extensions**.
3. Find **FetchAndSummarize** and switch it on.

#### Step 3. Connect your AI provider

1. Click the **gear icon next to FetchAndSummarize**.
2. Choose your **AI provider**. The API address is filled in for you.
3. Paste your **API key**. For Ollama, leave it empty and check the address (see [Using Ollama](#using-ollama)).
4. Click **Load models** and pick a model.
5. Click **Save settings**.

#### Step 4. Try it

Go back to your articles and click **F&S** on one of them. The summary appears above the article text, usually within a minute.

**That's it.** If you don't want automatic summaries, you can stop here.

### Part 2: Automatic summaries (optional)

> **This can cost money.** Every new article in the feeds you choose is sent to your AI provider. Start with one quiet feed.

New articles are first put on a waiting list. A small program, the *worker*, then summarizes them one by one. You need to tell your server to run that worker regularly. The standard tool for that is called **cron**.

#### Step 1. Test the worker by hand

Replace `alice` with **the name you use to log in to FreshRSS**.

**Regular server:**

```sh
sudo -u www-data php /var/www/freshrss/public/extensions/xExtension-FetchAndSummarize/cli/process-queue.php --user=alice
```

**Docker:**

```sh
docker exec --user www-data freshrss php /var/www/freshrss/public/extensions/xExtension-FetchAndSummarize/cli/process-queue.php --user=alice
```

The worker reports when it starts and while it processes articles. It prints a final line like this when it finishes. Zeros are fine, because nothing is waiting yet:

```text
processed=0 summarized=0 removed=0 retried=0 kept_missing=0
```

Fetching an article and waiting for the AI provider can take several minutes per article. Without a limit, the worker processes the entire queue, so a large backlog can take much longer. To test just one article, add `--max-items=1` to the command. `--max-seconds` is checked between articles; it does not interrupt a request already in progress.

If you see something else, check [Troubleshooting](#troubleshooting) before you continue.

`www-data` is the user that runs the web server on Debian and Ubuntu. Other systems may use `apache`, `nginx`, or `http`.

#### Step 2. Run it every minute

Open the list of scheduled tasks:

```sh
sudo crontab -e
```

If it asks for an editor, choose `nano`. Go to the end of the file and add **one** of these lines. Use the same name and paths that worked in Step 1.

**Regular server:**

```cron
* * * * * sudo -u www-data php /var/www/freshrss/public/extensions/xExtension-FetchAndSummarize/cli/process-queue.php --user=alice >/dev/null 2>&1
```

**Docker** (add this on the host, not inside the container):

```cron
* * * * * docker exec --user www-data freshrss php /var/www/freshrss/public/extensions/xExtension-FetchAndSummarize/cli/process-queue.php --user=alice >/dev/null 2>&1
```

In `nano`, save with **Ctrl+O**, **Enter**, and exit with **Ctrl+X**.

The five stars mean "every minute". They only work inside this file: don't type that line directly into the terminal. It is safe to run the worker every minute. If the previous run is still busy, the new one simply stops.

If several people use your FreshRSS, add one line for each person who wants automatic summaries.

#### Step 3. Choose your feeds

1. In FreshRSS, open **Subscription management** and click the **gear icon** of a feed.
2. Scroll down, below the feed's main settings, to **Fetch and Summarize**.
3. Tick **Automatically summarize new unread items in this feed** and confirm. It saves immediately.

Only articles that arrive **from now on** are summarized. For older ones, use the F&S button.

## Updating

**Regular server:**

```sh
sudo git -C /var/www/freshrss/public/extensions/xExtension-FetchAndSummarize pull
```

**Docker**, from the folder where you ran `git clone`:

```sh
git -C xExtension-FetchAndSummarize pull
docker cp xExtension-FetchAndSummarize freshrss:/var/www/freshrss/public/extensions/
```

Your settings are stored elsewhere and are kept.

**Coming from version 1.x?** The **F&S Unread** button is gone. Automatic summaries (Part 2) replace it.

## Troubleshooting

**The worker appears to hang**
The worker may be fetching an article or waiting for the AI provider. Older versions print nothing until the whole queue is processed. Test one item with `sudo -u www-data php /var/www/freshrss/public/extensions/xExtension-FetchAndSummarize/cli/process-queue.php --user=alice --max-items=1`. A single item can take several minutes. If it still does not finish, check FreshRSS logs and connectivity to the configured provider. Pressing Ctrl+C interrupts the run; an unfinished article can be attempted again later and may incur another provider charge.

**`cron: invalid option -- '-'`**
A line with five stars was typed into the terminal. Put it in the file opened by `sudo crontab -e` instead.

**The worker says `FreshRSS was not found in ...`**
Add your FreshRSS folder to the end of the command, for example `--freshrss-path=/srv/FreshRSS`.

**The worker says `user not found`**
Use your FreshRSS login name. To list all names, run `php cli/list-users.php` in the FreshRSS folder.

**The worker says `extension is not enabled for this user`**
Log in to FreshRSS as that user and do Part 1, Steps 2 and 3.

**The worker says `provider settings are missing or invalid`**
Open the extension's settings, check the provider, key, and model, and save. Waiting articles are not lost.

**`sudo: php: command not found`**
Run `which php` and use the full path it shows, such as `/usr/bin/php`, in place of `php`.

**The worker always shows `processed=0`**
Nothing is waiting. Check that the feed is switched on (Part 2, Step 3) and has received new unread articles since then. The extension's settings page shows how many are waiting.

**Only some new articles were summarized**
By default, at most 10 new articles per feed are queued each time feeds are refreshed. The others are skipped, not postponed. You can change this limit in the extension's settings; 0 means no limit.

**An article never got its automatic summary**
Articles you have already read are skipped. After three failed attempts, the worker gives up on an article. Look for `FetchAndSummarize` in the FreshRSS logs, and use the F&S button for that article.

**A summary is empty or cut off**
The provider may have blocked the request or run out of output tokens, including tokens used for reasoning. The extension reports known blocks and output-limit failures instead of saving a response it knows is incomplete. Try a shorter custom prompt or another model. The output limit is 4,096 tokens per request, which can increase provider costs compared with earlier versions. Some providers do not report why an answer stopped, so incomplete responses are still possible. Previously cached manual summaries are unchanged; the settings page can clear the manual summary cache if needed.

**My phone app shows the article without the summary**
The app probably downloaded the article before the summary was ready. Some apps don't download an article twice.

**F&S stops with a timeout or a "non-JSON" error**
A summary can take up to four minutes. Raise the time limits of your web server, PHP, and reverse proxy to about five minutes.

## Good to know

- **Summaries made with the F&S button** are kept while the article is unread. FreshRSS often marks an article as read when you open it, so the summary may be gone after you reload the page.
- **Automatic summaries** become part of the article and stay there. If the publisher later changes the article, FreshRSS replaces its text and the summary is lost.
- **Custom prompt:** you can write your own instructions in the settings, for example to get summaries in another language.
- **Pages that need JavaScript, a login, or a subscription** usually can't be downloaded in full.

## Using Ollama

The address must be reachable **from the FreshRSS server**, not from your own computer. Ollama normally listens on port `11434`, but this extension fills in `11435`, so you will usually need to change it:

| Where things run | API address |
| --- | --- |
| Both on the same server, no Docker | `http://127.0.0.1:11434` |
| Both in Docker, on the same network | `http://ollama:11434` (use your Ollama container's name) |
| Ollama on another machine | `http://192.168.1.50:11434` (use that machine's address) |

In a container, `127.0.0.1` means the container itself, so it won't reach Ollama elsewhere. Ollama has no password by default, so don't expose it to the internet.

## Privacy and security

- With an online provider, article text and your prompt are sent to that company. With Ollama on your own server, they stay with you.
- Your API key is stored in your FreshRSS user settings and is never shown again after saving. Changing the provider or address clears it. Protect your FreshRSS `data` folder and its backups.
- Articles are only downloaded from public internet addresses, never from your local network.
- AI output is always shown as plain text, so it can't insert code into your pages.
- Users can enter their own API address, and your server will connect to it. On a shared FreshRSS, only allow this extension for people you trust.

## Reference

Worker options:

| Option | Meaning |
| --- | --- |
| `--user=NAME` | Whose articles to process (required) |
| `--freshrss-path=DIR` | FreshRSS folder, if it isn't found automatically |
| `--max-items=N` | Stop after N articles (default: no limit) |
| `--max-seconds=N` | Don't start another article after N seconds (default: no limit) |

Default API addresses:

| Provider | Address |
| --- | --- |
| OpenAI | `https://api.openai.com/v1` |
| Anthropic | `https://api.anthropic.com` |
| Google Gemini | `https://generativelanguage.googleapis.com` |
| OpenRouter | `https://openrouter.ai/api/v1` |
| Ollama | `http://127.0.0.1:11435` |

For developers, the tests need no extra packages and never contact real websites or AI services:

```sh
php tests/run.php
node tests/frontend.test.js
```

## License

Public domain, under CC0 1.0 Universal. See `LICENSE`.
