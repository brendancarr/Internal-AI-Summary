# Internal AI Summary

Internal AI Summary is a WordPress plugin that generates short page summaries with Nebius, saves them to post meta, and displays them where the `[internal_ai_summary]` shortcode is placed.

It is intended for internal/content-team use on article and page content, including Avada/Fusion shortcode content that WordPress can render through `the_content`.

## What It Does

- Renders post content server-side by post ID.
- Sends the rendered text to a Nebius OpenAI-compatible chat completions endpoint.
- Generates a one or two sentence summary.
- Saves the summary to the `internal_ai_summary` custom field.
- Displays the saved summary via shortcode.
- Auto-generates a missing summary on the front end when the shortcode is present.
- Shows `img/loading.gif` while a front-end summary is being generated.
- Provides an admin meta box for manual edits and one-click generation.

## Setup

1. Activate the plugin in WordPress.
2. Go to **Settings > Internal AI Summary**.
3. Add your Nebius API key.
4. Confirm the API URL, model, token limit, and system prompt.
5. Add the shortcode where the summary should appear:

```text
[internal_ai_summary]
```

Optional class:

```text
[internal_ai_summary class="event-summary"]
```

## Settings

### Nebius API Key

Stored in the `ias_nebius_api_key` option.

The plugin also checks older option names as a fallback:

- `ai_api_key`
- `nebius_api_key`

### Nebius API URL

Default:

```text
https://api.tokenfactory.nebius.com/v1/chat/completions
```

Stored in `ias_nebius_api_url`.

### Model

Default:

```text
nvidia/NVIDIA-Nemotron-3-Nano-30B-A3B
```

Stored in `ias_nebius_model`.

Theoretically, you should be able to summarize around 8,000 to 18,000 articles per $1 spent using this model.

### Max Output Tokens

Default: `220`

Stored in `ias_max_tokens`.

If Nebius returns `finish_reason: length`, the plugin retries once with a larger token limit, up to `600`.

### System Prompt

Stored in `ias_system_prompt`.

Default prompt asks for a clear, plain-language summary in one or two complete sentences.

## Custom Field

Generated summaries are saved to:

```text
internal_ai_summary
```

This is a visible custom field, so editors can inspect or reuse it if needed.

## Ways to Generate a Summary

### Shortcode Auto-Generation

When `[internal_ai_summary]` is rendered on a published singular post/page:

1. The plugin checks `internal_ai_summary`.
2. If a summary exists, it displays immediately.
3. If no summary exists, it shows `img/loading.gif`.
4. JavaScript calls the public AJAX endpoint with only the post ID and nonce.
5. The server renders content from the post ID.
6. Nebius generates the summary.
7. The summary is saved to `internal_ai_summary`.
8. The loader is replaced with the summary.

### Admin Meta Box

On edit screens for public post types, the **AI Summary** meta box includes:

- A textarea for manual editing.
- A **Generate from rendered content** button.
- Debug output for administrators if Nebius returns an unexpected response.

### Front-End Admin Bar

Logged-in users who can edit the current post see a **Generate AI Summary** admin bar item.

That path reads the browser-rendered page text, which can be useful for content that is modified by client-side JavaScript.

## Security Notes

The public shortcode generation path is intentionally constrained:

- Accepts only `post_id` and a WordPress nonce.
- Does not accept submitted content from the browser.
- Renders content server-side from the post ID.
- Only works on published posts.
- Only works publicly when the post contains `[internal_ai_summary]`.
- Uses a per-post transient lock to avoid duplicate simultaneous generations.
- Uses a per-IP transient rate limit of 10 generation attempts per 10 minutes.
- Returns existing saved summaries without calling Nebius again.

The admin generation path requires `edit_post` capability.

## Files

```text
ai_summary.php
css/ai.css
js/ai.js
img/loading.gif
```

## Notes

- This plugin does not automatically prepend summaries to all content. Placement is controlled by the shortcode.
- Website builder shortcode content should work when it renders through WordPress' `the_content` filter.
- Content is stripped to plain text and capped at 12,000 characters before being sent to Nebius.
- Debug information is logged with `error_log()` when Nebius returns an unexpected response.
