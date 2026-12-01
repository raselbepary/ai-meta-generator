# AI Meta Generator for WordPress

Generate SEO meta titles and meta descriptions with AI, using **your own API key**.

Works with **posts, pages, WooCommerce products, categories, tags and product categories**, and saves straight into **Yoast SEO**, **Rank Math** or **SEOPress**. If none of those is installed, the plugin outputs its own `<title>` and meta description tags.

## Supported AI providers

| Provider | Default model |
|---|---|
| OpenRouter | `deepseek/deepseek-chat` |
| DeepSeek | `deepseek-chat` |
| Anthropic (Claude) | `claude-haiku-5-5` |
| OpenAI | `gpt-4o-mini` |
| Custom (any OpenAI-compatible API: Groq, Together, Mistral, local LLMs…) | you set it |

You can override the model with any model ID your provider supports.

## Features

- **Editor box** on posts, pages and products, with focus keyword, live character counters, Generate and Save buttons. Reads unsaved editor content (Gutenberg and Classic).
- **Quick Edit** generator on post and category lists.
- **Choose what to generate**: title only, description only, or both. The dropdown pre-selects whatever is missing.
- **Bulk actions**: *AI meta: title + description*, *title only*, *description only*. Bulk never overwrites an existing value; it only fills empty fields (20 items per run).
- **AI Meta column** on list screens showing current meta, with missing items in red.
- **Categories & tags**: the AI sees the term name, description, parent and up to 15 item titles, and writes meta for an archive page.
- **Consistent pairs**: when keeping one field, the AI sees it so the new one fits with it.
- Settings for length limits, output language and extra instructions (brand voice, suffix, etc.).

## Installation

1. Download this repository as a ZIP (**Code → Download ZIP**), or download a release.
2. In WordPress go to **Plugins → Add New → Upload Plugin** and upload the ZIP.
   - If you downloaded the repository ZIP, make sure the folder inside is named `ai-meta-generator`.
3. Activate, then open **Settings → AI Meta Generator**.
4. Pick a provider, paste your API key, save, and click **Test connection**.

## How the AI writes the meta

**Posts / pages / products:** title, excerpt, and the content with HTML and shortcodes removed (first ~6,000 characters), plus site name and content type.

**Categories / tags:** term name, description, parent, and titles of up to 15 items in it.

Rules sent to the model: title within your limit (default 60 characters) with the main keyword near the start; description 120–155 characters explaining the page's value with a soft call to action; no clickbait, all caps or emojis; only claims the content supports. Over-length results are trimmed at a word boundary.

## Where meta is stored

| SEO plugin | Posts | Terms |
|---|---|---|
| Yoast SEO | `_yoast_wpseo_title`, `_yoast_wpseo_metadesc` | `wpseo_taxonomy_meta` option |
| Rank Math | `rank_math_title`, `rank_math_description` | term meta (same keys) |
| SEOPress | `_seopress_titles_title`, `_seopress_titles_desc` | term meta (same keys) |
| None | `_aimg_title`, `_aimg_description` | term meta (same keys) |

A backup copy is always kept in `_aimg_title` / `_aimg_description`.

## Notes

- Your API key is stored in the WordPress options table and is never shown in full after saving.
- All in One SEO is not supported yet (it uses a custom table).
- After saving from the editor box, reload the editor before clicking Update so your SEO plugin's panel doesn't overwrite the new values. Quick Edit and bulk actions don't have this issue.

## Requirements

WordPress 5.8+, PHP 7.4+.

## License

GPL-2.0-or-later
