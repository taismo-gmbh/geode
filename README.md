# GEODE – SEO & GEO by taismo

**Free WordPress plugin for SEO and AI SEO.** GEODE handles classic search engine optimization and AI SEO for ChatGPT, Perplexity, Gemini and Google AI Overviews in one place: meta data, one connected JSON-LD graph, XML sitemaps, robots.txt, llms.txt, redirects and AI crawler control.

[Install from WordPress.org](https://wordpress.org/plugins/geode/) · [Plugin page on taismo.de](https://taismo.de/en/geode/) · [Deutsch](README.de.md)

## Why GEODE

Search engines rank pages, AI systems quote sources. Both need to understand who is behind a website, what it offers and which page answers which question. GEODE connects your organization, people, website, pages and articles in one JSON-LD graph with stable `@id`s, so every system sees one consistent entity.

- **Structured data as one graph:** organization or person, website, web page, breadcrumbs and articles, connected by stable IDs. Entity details such as profiles (sameAs), identifiers and policy pages.
- **llms.txt and AI crawler control:** a dynamic llms.txt built from your published pages, and one switch per AI crawler (GPTBot, ClaudeBot, PerplexityBot, Google-Extended and more) in robots.txt.
- **Search appearance:** titles and descriptions with templates and variables, canonicals and robots per page, Open Graph and X cards, breadcrumbs.
- **Content analysis** without keyword density: SEO and readability checks while you write.
- **Redirects and 404 log**, automatic redirects when a URL changes, check of all internal links.
- **Easy switch from Yoast SEO:** GEODE takes over your Yoast SEO data automatically.
- **Built for AI agents:** an MCP server is built in. Claude Code and other agents read and change SEO data with previews, a change log and one-click undo.
- **Analytics and tracking (optional):** Plausible, Matomo, Google Analytics, Google Tag Manager and Google Ads, with consent handling through the WP Consent API.

The full feature list, FAQ and changelog are in [readme.txt](readme.txt).

## Requirements

WordPress 6.5 or newer, PHP 7.4 or newer.

## Installation

Install GEODE from the WordPress plugin directory (Plugins > Add New > search for "GEODE"), or download the latest release from [WordPress.org](https://wordpress.org/plugins/geode/). Then work through the first steps on the GEODE overview page.

## Development

This repository holds the plugin source as it is published on WordPress.org. Releases are deployed to the WordPress.org SVN repository by a GitHub Action when a release is published (see `.github/workflows/deploy.yml`); files listed in `.distignore` stay out of the plugin.

Translations are managed on [translate.wordpress.org](https://translate.wordpress.org/projects/wp-plugins/geode/).

Bug reports and questions: use the [support forum on WordPress.org](https://wordpress.org/support/plugin/geode/) or open an issue here.

## About taismo

GEODE is developed by [taismo](https://taismo.de/en/), an SEO agency for Google and AI search from Munich, Germany, founded in 2019 by [Dominik Breitbach](https://dominik-breitbach.de/). We built GEODE for our own client work and publish it for free.

## License

GPLv2 or later, see [LICENSE](LICENSE).
