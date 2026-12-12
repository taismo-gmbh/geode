=== GEODE – SEO & GEO by taismo ===
Contributors: taismo
Tags: seo, ai seo, llms.txt, schema, generative engine optimization
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.4.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

SEO and AI SEO for Google, ChatGPT and AI Overviews: JSON-LD schema, llms.txt, sitemaps, redirects and AI crawler control. By taismo, Munich.

== Description ==

GEODE is a free SEO plugin for Google and for AI search. It handles classic search engine optimization and AI SEO, also known as generative engine optimization (GEO), in one place: meta data, one connected JSON-LD graph, XML sitemaps, robots.txt, llms.txt, redirects and AI crawler control. Everything ChatGPT, Perplexity, Claude, Gemini and Google AI Overviews read about your site comes from one source.

GEODE is developed by [taismo](https://taismo.de/en/), an SEO agency for Google and AI search from Munich, Germany, founded in 2019 by Dominik Breitbach. We built it for our own client work, because AI systems can only cite a source they clearly understand: who is behind it, what it offers and which page answers which question. GEODE puts that method into a plugin that anyone can use for free.

**Why GEODE**

* **Built for AI SEO.** Search engines rank pages, AI systems quote sources. Both need to understand who you are. GEODE connects your organization, people, website, pages and articles in one JSON-LD graph with stable IDs, so every system sees one consistent entity. Background: [What is generative engine optimization?](https://taismo.de/en/what-is/generative-engine-optimization/)
* **llms.txt out of the box.** GEODE generates an llms.txt that gives large language models a clean overview of your most important pages, and lets you decide which AI crawlers may read your site. Background: [What is llms.txt?](https://taismo.de/en/what-is/llms-txt/)
* **Easy switch from Yoast SEO.** GEODE takes over your Yoast SEO data automatically, so you keep your titles, descriptions and settings.
* **Made for AI agents.** Claude Code and other agents can read and change your SEO data through the MCP server built into GEODE, set up with one click, with previews, a change log and one-click undo.

**Search appearance**

* **Titles and descriptions** with templates and variables for every post type, archive, taxonomy, author, date, search and 404 page, search result preview, bulk editing. Custom fields work as variables, too: `%customfield(name)%`.
* **Canonical URLs and robots:** noindex, nofollow, noimageindex, noarchive and nosnippet per page; noindex per post type, taxonomy and archive.
* **Open Graph and X cards** with social title, description and image per page and for archives.
* **Breadcrumbs** as template tag, shortcode and block, with the same path as the structured data. A breadcrumb title and a primary category per post.

**Structured data (JSON-LD schema)**

* **One JSON-LD graph per page.** Your organization or person, website, web page, breadcrumbs and articles are connected by stable IDs. Other plugins' schema can be switched off, so search engines and AI systems never see two versions of you. Background: [What is JSON-LD?](https://taismo.de/en/what-is/json-ld/)
* **`{home}` instead of a fixed address** in person URLs, additional nodes and the JSON-LD of a page, so your structured data moves with the site.
* **Entity details** that build trust: logo, profiles (sameAs), contact, founding date, tax and company identifiers (VAT, D-U-N-S, LEI, NAICS, ISO 6523), number of employees and policy pages (publishing principles, corrections, ethics and more).
* **Page and article type per page** (for example ItemPage, ContactPage, TechArticle).
* **FAQ and how-to blocks** that output FAQPage and HowTo data. FAQ and how-to blocks of Yoast SEO keep their structured data after switching.
* **Schema feed for AI agents** (optional): `/schemamap.xml` lists the structured data of all pages per post type.

To see the result on any page, use the free [schema markup checker for Chrome](https://taismo.de/en/schema-checker/) by taismo. It shows the merged schema graph, entity signals, llms.txt and AI crawler access of the open page in one click.

**Content analysis**

* SEO checks around the focus keyword: SEO title, meta description, URL, H1, introduction, subheadings, image alt texts, links, length, keyword already used elsewhere.
* Readability checks: sentence and paragraph length, subheadings, Flesch reading ease (English and German), transition words, passive voice, sentence beginnings.
* Updates while you write, in the block editor and the classic editor. Scores, cornerstone content and internal link counts (outgoing and incoming) in the post lists.
* No keyword density rule: GEODE checks where the keyword stands, not how often it is repeated.

**Crawling, AI crawlers and files**

* **XML sitemaps** at the URLs you know from Yoast SEO (`/sitemap_index.xml`). Pages set to noindex are left out automatically.
* **robots.txt and llms.txt**, generated on the fly. Pages set to noindex stay out of the llms.txt as well.
* **AI crawler control:** allow or block GPTBot, ClaudeBot, PerplexityBot, Google-Extended and other AI crawlers with one switch each.
* **Crawl optimization:** switch off author, date and format archives and attachment pages, remove the category base, switch off feeds, clean up the head, URL parameters and the internal search, add a source line to RSS items.
* **Redirects:** 301, 302, 307, 308, 410 and 451, regular expressions, a 404 log, automatic redirects when a URL changes and a check of all internal links.
* **IndexNow** (optional), **maintenance mode** with the correct 503 status, **verification codes** for Google, Bing, Baidu, Yandex, Ahrefs and Pinterest.
* **Tools:** first steps checklist, change log with one-click undo, export and import of all settings, file editor for .htaccess and robots.txt with automatic rollback.

**Analytics and tracking (optional)**

* **Plausible, Matomo, Google Analytics 4, Google Tag Manager and Google Ads** under GEODE > Connections, each off by default. Paste the snippet the service shows you, or only the ID: GEODE keeps the IDs and addresses, never the snippet itself.
* **Consent built in.** Google Analytics 4, Google Tag Manager, Google Ads and Matomo with cookies load only after the visitor agreed. GEODE asks the [WP Consent API](https://wordpress.org/plugins/wp-consent-api/) in the visitor's browser, so it works with every consent plugin that supports it, such as Complianz, CookieYes, Cookiebot or iubenda. Without it these services stay off, and GEODE says what is missing.
* **Google Consent Mode v2:** "denied" by default for visitors from the EEA, the UK and Switzerland, then the visitor's choice from the consent plugin. Google Analytics 4 and Google Ads share one gtag.js.
* **Plausible and Matomo without cookies** need no consent. Plausible: paste the snippet, the script address or your domain; outbound links, file downloads and 404 pages with one switch each (404 pages send the event "404" with the path as property); the current script (`pa-….js` with `plausible.init()`) and the older `script.js` both work, also self-hosted and behind a proxy. Matomo: Matomo Cloud or your own server.
* **Your own visits stay out:** logged-in users who can edit posts are not counted (on by default). Nothing is added in the admin area, in feeds or in previews.
* **Nothing counted twice.** If Site Kit by Google, GTM4WP, the Matomo plugins or the official Plausible Analytics plugin already add a service, GEODE leaves it out and says so.

**Search Console data (through Site Kit by Google)**

* **Clicks, impressions, CTR and average position** of the last 28 days against the 28 days before, with top search queries and top pages, on the GEODE overview; the figures of each page in the editor. Read through [Site Kit by Google](https://wordpress.org/plugins/google-site-kit/) with your login: GEODE stores no Google access and no data, and names the next step if Site Kit is not ready.

**Switching from Yoast SEO**

GEODE takes over Yoast's data automatically: titles, descriptions, canonicals, robots settings, social data, focus keywords, primary categories, breadcrumb titles and settings, schema page and article types, verification codes, templates, crawl optimization and organization details. Yoast variables are translated, custom fields (`%%cf_name%%`) included; the few that have no equivalent are listed per template and post type on the GEODE overview page. Themes that call `yoast_breadcrumb()` keep showing breadcrumbs, and URLs with `%category%` stay the same. Yoast's data stays untouched.

**Coming from Rank Math?** GEODE does not import Rank Math data yet. If it finds Rank Math data, the overview page and the first steps say so and count the entries with their own title or description in Rank Math, so you can check them before you deactivate Rank Math.

**Built for AI agents (MCP)**

GEODE brings its own MCP server (Model Context Protocol, transport Streamable HTTP) at `/wp-json/geode/v1/mcp`. Agents like Claude Code read and change your SEO data directly; no further plugin and no local helper program is needed. Under GEODE > AI access one click creates a user with the role "GEODE AI access" and an application password and shows the command for Claude Code.

* Changes are previews by default. Nothing is saved until the agent confirms.
* Every change, by a person or an agent, is logged and can be reverted with one click.
* A dedicated role "GEODE AI access" lets an agent change SEO data only, never content, plugins or users.
* Agents sign in with a WordPress application password. Anonymous requests get no data.
* Every function is also registered with the WordPress Abilities API (WordPress 6.9+), so the MCP Adapter plugin can use it as well.

**No bloat**

No keyword density, no upsell banners in your dashboard, no tracking by GEODE. Visitor statistics and Google tags only run if you switch them on yourself. GEODE never writes files on its own; the file editor changes .htaccess or robots.txt only when you save.

**About taismo**

[taismo](https://taismo.de/en/) is an SEO agency for Google and AI search from Munich, Germany, founded in 2019. Managing director and lead SEO strategist is [Dominik Breitbach](https://dominik-breitbach.de/). taismo works for companies with competitive markets and services that need explaining, mostly B2B and mid-sized businesses in Germany, Austria and Switzerland, and covers the whole range of search engine optimization: strategy, content, internal structure, technology, structured data and visibility in AI systems.

GEODE is the plugin version of the method we use in client projects. If you want to know how visible your site already is in Google and in AI answers, try the [free AI visibility check](https://taismo.de/en/seo-magazine/seo-and-ai-visibility-check/). For a full review there is the [AI visibility audit](https://taismo.de/en/ai-visibility-audit/), and for ongoing work [AI SEO by taismo](https://taismo.de/en/aeo-services/). More about the team: [About taismo](https://taismo.de/en/about-us/).

== Installation ==

1. Install and activate the plugin.
2. Work through the first steps at the top of the GEODE overview page (also under GEODE > Tools > First steps).
3. Coming from Yoast SEO? GEODE imports Yoast's data on the first visit of its admin pages. Check the result on the GEODE overview page, then deactivate Yoast SEO.

== Frequently Asked Questions ==

= What is AI SEO? =

AI SEO, also called generative engine optimization (GEO), means optimizing a website so that AI systems such as ChatGPT, Perplexity, Gemini and Google AI Overviews understand it, trust it and cite it in their answers. It builds on classic SEO: a page that does not rank is rarely cited. What AI SEO adds is a clear entity (who is behind the site), consistent structured data, citable content and open access for AI crawlers. GEODE takes care of the technical side of this. More: [how AI SEO differs from classic SEO](https://taismo.de/en/seo-magazine/aeo-vs-seo/) and [how to get cited by AI](https://taismo.de/en/seo-magazine/how-to-get-cited-by-ai/), both by taismo.

= Does GEODE create an llms.txt? =

Yes. GEODE generates `/llms.txt` on request from your published pages, groups them by page type and leaves out pages set to noindex or with a canonical elsewhere. You can add an introduction and a closing text, set how many pages appear per section, or write the whole file yourself. There is no file on your server that could get outdated.

= Can I block or allow AI crawlers? =

Yes. Under GEODE > robots.txt & llms.txt every AI crawler has its own switch (allow or block), for example GPTBot, ClaudeBot, PerplexityBot and Google-Extended; crawlers set to "block" get their own group with `Disallow: /` in your robots.txt. The button "Block AI training crawlers" sets all training crawlers except Google-Extended: Google also uses Google-Extended to ground answers in Gemini, and blocking it can keep your pages out of Gemini answers. You can still block it with its own switch. Google Search is not affected either way.

= Can GEODE take over from Yoast SEO? =

Yes. GEODE handles search appearance, structured data, sitemaps, crawl optimization, content analysis and breadcrumbs, imports your Yoast SEO data and adds redirects, a 404 log, llms.txt and AI crawler control. Search Console data comes through Site Kit by Google, like in Yoast SEO. Planned for later updates: a direct connection to Search Console and connections to SE Ranking, Semrush and SISTRIX.

= Does GEODE show Search Console data? =

Yes, through the free plugin Site Kit by Google. Install Site Kit, sign in with Google there and connect Search Console. The GEODE overview page then shows clicks, impressions, CTR and average position of the last 28 days compared with the 28 days before, the top search queries and the top pages; the GEODE box in the editor shows the figures of the page you edit. GEODE stores no Google access and no data: your browser asks Site Kit on your own site with your login, and Site Kit decides who may see the data. Users who did not sign in with Google themselves need Site Kit's dashboard sharing for Search Console. AI agents get the same data with the ability `geode/get-search-console`, as long as their user has access in Site Kit.

= Can I use GEODE together with Yoast SEO? =

Yes, during the switch. GEODE takes over Yoast's output so nothing is printed twice. After the import you can deactivate Yoast SEO.

= Can GEODE import from Rank Math? =

Not yet; an import is planned. Until then GEODE warns on its overview page and in the first steps when it finds Rank Math data (the plugin, its settings or entries with a Rank Math title or description) and shows how many entries are affected. Titles and descriptions from Rank Math are not taken over, so check them before you deactivate Rank Math. GEODE never changes Rank Math data.

= Which variables can I use in titles and descriptions? =

`%title%`, `%sitename%`, `%tagline%`, `%sep%`, `%page%`, `%excerpt%`, `%category%`, `%term%`, `%author%`, `%date%`, `%search%`, `%year%`, `%post_type%` and `%customfield(name)%`. The last one inserts the value of a custom field of the entry, for example `%customfield(_price)%`, also for fields whose name starts with an underscore. Internal WordPress fields and fields whose name suggests a secret (password, token, key and similar) stay empty, as do lists. HTML is removed and long values are shortened. Developers can change which fields are allowed with the filter `geode/meta/custom_field_allowed`.

= What happens to my Yoast FAQ and how-to blocks? =

Their content stays visible, and GEODE keeps outputting their FAQPage and HowTo data. The block editor shows them as blocks of an inactive plugin; for new content use the GEODE FAQ and how-to blocks.

= How do I check my structured data? =

Open any page and use the free [schema markup checker for Chrome](https://taismo.de/en/schema-checker/). It shows the graph GEODE outputs, merged by @id, together with entity signals and AI readability. Google's Rich Results Test works as well.

= Why is there no keyword density check? =

Repeating a keyword does not make a page better, for search engines or for AI systems. GEODE checks whether the keyword stands where it matters: title, description, URL, H1, introduction and subheadings.

= Does GEODE slow down my site? =

No. Sitemaps, robots.txt, llms.txt and the schema feed are generated on request and cached. Analyses, checks and imports run in the admin area only.

= Does GEODE work with Plausible Analytics? =

Yes. Under GEODE > Connections switch on Plausible Analytics and paste the snippet from your Plausible site settings (Site installation), or only the script address or your domain. GEODE adds the script for visitors, with switches for outbound links, file downloads and 404 pages, and leaves out logged-in users who can edit posts. It works with the current Plausible script and with the older `script.js`, on plausible.io, self-hosted and behind a proxy. For the 404 event create the goal "404" (custom event) in Plausible. Options GEODE has no field for can be passed with the filter `geode/plausible/init_options`; the filter `geode/plausible/enabled` decides per request whether the script is added. If you use the official Plausible Analytics plugin, GEODE adds nothing.

= Can GEODE add Google Analytics 4, Google Tag Manager, Google Ads or Matomo? =

Yes. Under GEODE > Connections > Analytics & tracking switch the service on and paste the measurement ID (`G-…`), the container ID (`GTM-…`), the conversion ID (`AW-…`) or the whole snippet. For Matomo paste the tracking code, or enter the Matomo URL and the site ID; Matomo Cloud and your own server both work, with or without cookies. Google Analytics 4 and Google Ads share one gtag.js. If Site Kit by Google, GTM4WP or a Matomo plugin already adds a service, GEODE leaves it out. Developers can switch each service per request with a filter, for example `geode/ga4/enabled`.

= How does GEODE handle cookie consent? =

Services that set cookies or serve advertising (Google Analytics 4, Google Tag Manager, Google Ads, Matomo with cookies) load only after the visitor agreed. GEODE asks the WP Consent API in the visitor's browser, so cached pages stay correct: Google Analytics 4 waits for the category "statistics", Google Ads for "marketing", Tag Manager for the category you choose (default "marketing"), Matomo with cookies for "statistics". If the visitor agrees later, the service loads right then. Install the WP Consent API plugin and a consent plugin that supports it. Without them, "Load only after consent" (on by default) keeps these services off and the Connections page says so; switch it off only if you obtain consent another way. GEODE also sends Google Consent Mode v2 signals: "denied" by default in the EEA, the UK and Switzerland, updated from the consent plugin. Switch them off if your consent plugin sends them itself. Plausible and Matomo without cookies need no consent. Developers can change the decision per service with the filter `geode/analytics/consent`.

= Does GEODE work with Borlabs Cookie? =

Borlabs Cookie does not report consent to the WP Consent API, so GEODE cannot ask it. Add Google Analytics 4, Google Ads and Google Tag Manager as services in Borlabs Cookie instead (its service library has ready-made services for them, and Borlabs sends the Google Consent Mode v2 signals itself) and leave them off in GEODE. GEODE recognizes an active Borlabs Cookie and says so on GEODE > Connections instead of asking for the WP Consent API. Plausible and Matomo without cookies need no consent and work in GEODE alongside Borlabs.

= Why is there a GEODE comment in my page source? =

Like other SEO plugins, GEODE marks its block in the page source with an HTML comment and a generator tag, and adds a comment line to robots.txt, llms.txt and the sitemaps. Visitors do not see it. The stylesheet that makes your XML sitemap readable in a browser names GEODE with a link to its page on taismo.de, as other SEO plugins do in their sitemap stylesheets. Developers can remove it with `add_filter( 'geode/credit', '__return_false' );`.

= How do I connect Claude Code? =

Open GEODE > AI access and click "Set up AI access". GEODE creates a user with the role "GEODE AI access" and an application password and shows the command once, for example:

`claude mcp add --transport http geode https://example.com/wp-json/geode/v1/mcp --header "Authorization: Basic …"`

No other plugin is needed. Other MCP clients connect with the same address and header (transport Streamable HTTP). Application passwords need HTTPS. If you already use the MCP Adapter plugin, GEODE's abilities appear there as well. You can revoke the access or switch MCP access off on the same page at any time.

= Who develops GEODE? =

[taismo](https://taismo.de/en/), an SEO agency for Google and AI search from Munich, Germany. GEODE is maintained by the same team that uses it in client projects every day, led by Dominik Breitbach. Questions and bug reports are welcome in the support forum of this plugin.

== Screenshots ==

1. GEODE overview: status of search appearance, structured data, files and AI crawlers at a glance.
2. Structured data: one JSON-LD graph for your organization, people, website and pages, connected by stable IDs.
3. llms.txt and robots.txt with one switch per AI crawler.
4. Content analysis while writing, with SEO and readability checks.
5. Redirects and 404 log with automatic redirects when a URL changes.
6. Import from Yoast SEO: titles, descriptions, schema settings and more, taken over automatically.

== External services ==

GEODE only uses external services that you switch on yourself.

**IndexNow** (module IndexNow, off by default). GEODE sends the URLs of new, updated or deleted pages together with your IndexNow key to https://api.indexnow.org/indexnow when content changes. No personal data is sent. IndexNow terms: https://www.indexnow.org/terms

**Plausible Analytics** (GEODE > Connections, off by default). Only after you switch it on and enter a script address, GEODE adds the Plausible script to the pages of your site. Your visitors' browsers then load the script from the address you entered (plausible.io, your own Plausible server or your proxy) and send each page view and the events you switched on (outbound link clicks, file downloads, 404 pages with their path) to Plausible: page address, referrer, event name and properties. Like every web request this includes the IP address and the browser's user agent; according to Plausible these are used to count unique visitors with an identifier that changes daily and are not stored, and no cookies are set. GEODE itself sends nothing from your server. Nothing is added in the admin area, in feeds and previews, for logged-in users who can edit posts (unless you switch that off) and while the official Plausible Analytics plugin is active. Plausible is a service of Plausible Insights OÜ: terms of service https://plausible.io/terms, privacy policy https://plausible.io/privacy, data policy https://plausible.io/data-policy

For the following four services the same applies: GEODE itself sends nothing from your server. The visitor's browser loads the service only after you switched it on and entered its ID, and, while "Load only after consent" is on (default), only after the visitor agreed through a consent plugin that supports the WP Consent API (except Matomo without cookies). Nothing is added in the admin area, in feeds and previews, for logged-in users who can edit posts (unless you switch that off) and while another plugin adds the same service. With Google Consent Mode v2 (on by default) the Google tags also receive the visitor's consent state.

**Matomo** (GEODE > Connections, off by default). The visitor's browser loads `matomo.js` from the address you entered (your own Matomo server, your proxy or, for Matomo Cloud, cdn.matomo.cloud) and sends each page view, clicks on outbound links and downloads to your Matomo tracker: page address and title, referrer, information about the browser and device such as screen resolution and language, and, like every web request, the IP address (shortened if you set this up in Matomo). With cookies, Matomo also stores a visitor ID in a cookie. A self-hosted Matomo sends data only to your own server. Matomo Cloud is a service of InnoCraft Ltd: terms of service https://matomo.org/matomo-cloud-terms-of-service/, privacy policy https://matomo.org/privacy-policy/

**Google Analytics 4** (GEODE > Connections, off by default, consent category "statistics"). The visitor's browser loads the Google tag from https://www.googletagmanager.com/gtag/js and sends page views and events to Google: page address and title, referrer, information about the browser and device, IDs stored in cookies (such as `_ga`) and, like every web request, the IP address. Google Analytics is a service of Google LLC (for the EEA and Switzerland: Google Ireland Limited): terms of service https://marketingplatform.google.com/about/analytics/terms/us/, privacy policy https://policies.google.com/privacy, how Google uses information from sites that use its services https://policies.google.com/technologies/partner-sites

**Google Tag Manager** (GEODE > Connections, off by default, consent category of your choice, default "marketing"). The visitor's browser loads your container from https://www.googletagmanager.com/gtm.js. The container then runs the tags you configured in Tag Manager, which may send data to Google and to other providers you chose there. Only if the container loads without consent, GEODE also adds the noscript iframe (https://www.googletagmanager.com/ns.html) for visitors without JavaScript. Google Tag Manager is a service of Google LLC: use policy https://marketingplatform.google.com/about/analytics/tag-manager/use-policy/, terms of service https://policies.google.com/terms, privacy policy https://policies.google.com/privacy

**Google Ads** (GEODE > Connections, off by default, consent category "marketing"). The visitor's browser loads the Google tag from https://www.googletagmanager.com/gtag/js (shared with Google Analytics 4) and sends page views and conversions to Google for conversion tracking and remarketing: page address, referrer, information about the browser and device, ad click IDs, IDs stored in cookies (such as `_gcl_au`) and, like every web request, the IP address. Google Ads is a service of Google LLC (for the EEA and Switzerland: Google Ireland Limited): terms and conditions https://support.google.com/adspolicy/answer/54818, privacy policy https://policies.google.com/privacy, how Google uses information from sites that use its services https://policies.google.com/technologies/partner-sites

**Google Search Console through Site Kit by Google** (only while Site Kit is active and connected). GEODE does not contact Google itself. When you open the Search Console data in GEODE, or an AI agent calls `geode/get-search-console`, Site Kit requests it from the Search Console API with the Google account connected there: date range, list type and, for one page, its address. GEODE stores nothing. Google terms of service https://policies.google.com/terms, privacy policy https://policies.google.com/privacy, Site Kit by Google https://sitekit.withgoogle.com/

After you save .htaccess in the file editor, GEODE requests your own home page once to check that it still answers. No other site is contacted.

The MCP server only answers requests of AI agents you connect yourself; it does not contact any external service.

== Changelog ==

= 1.4.0 =

* Search Console data through Site Kit by Google: the GEODE overview page shows clicks, impressions, CTR and average position of the last 28 days compared with the 28 days before, the top search queries and the top pages. The GEODE box in the editor has a section "Search Console" with the figures and top search queries of the page; it loads when you open it.
* GEODE reads the data through Site Kit's own interface with the login of the current user, so Site Kit's rights apply: administrators who signed in with Google, and other roles through Site Kit's dashboard sharing. GEODE stores no Google access and no data.
* If Site Kit is missing, not active, not set up or the user has no access, the overview page and GEODE > Connections say so and link the next step.
* New ability `geode/get-search-console` for AI agents (read only): the same figures for the whole site or one published post, for 1 to 240 days.
* New page GEODE > Change log: every logged change (settings, SEO data of posts and terms, redirects) with date, user, source, before and after, and an "Undo" button per entry. The undo uses the same rights as the change itself and is logged, too. Editors see the entries of the posts they may edit.
* robots.txt page: a real switch per AI crawler (allow or block) under the text, stored in the same settings the abilities and the Yoast import use. Groups in your text that only block AI crawlers are shown as these switches and move out of the text when you save. The switches now also apply when you edit the robots.txt as your own text; a crawler your text already blocks is not repeated.
* The button "Block AI training crawlers" no longer includes Google-Extended. Google also uses it to ground answers in Gemini, and blocking it can keep your pages out of Gemini answers. Google-Extended can still be blocked with its own switch, which explains this. New button "Allow all AI crawlers".
* Titles for themes without title-tag support: GEODE now also sets the title through the `wp_title` filter (priority 15, like Yoast SEO), so themes that print `<title><?php wp_title(); ?></title>` show the GEODE title without the theme's separator. Only for these themes and not in feeds; the overview page says when it applies.
* Borlabs Cookie: Borlabs does not report consent to the WP Consent API. When Borlabs Cookie is active, GEODE > Connections no longer asks for the WP Consent API but recommends adding Google Analytics 4, Google Ads and Google Tag Manager as services in Borlabs Cookie. The ability `geode/get-connections` reports it as `borlabs_cookie`.

= 1.3.0 =

* GEODE > Connections has a new section "Analytics & tracking": Plausible Analytics (unchanged) and new Matomo, Google Analytics 4, Google Tag Manager and Google Ads, each off by default. Paste the snippet or only the ID: GEODE reads the measurement ID (`G-…`), the container ID (`GTM-…`), the conversion ID (`AW-…`, also from an event snippet) or the Matomo URL, site ID, script address and `disableCookies`, and does not store the snippet. Matomo works on Matomo Cloud and on your own server, with or without cookies (default: without).
* Consent through the WP Consent API: services that need consent (Google Analytics 4: "statistics", Google Ads: "marketing", Tag Manager: category of your choice, default "marketing", Matomo with cookies: "statistics") load in the visitor's browser only after consent, also later when the visitor agrees. A service the visitor refused on its own stays off. Without the WP Consent API these services stay off while "Load only after consent" is on (default), and the page says what is missing.
* Google Consent Mode v2 (on by default): "denied" for ad_storage, ad_user_data, ad_personalization and analytics_storage for visitors from the EEA, the UK and Switzerland, updated from the consent plugin.
* Google Analytics 4 and Google Ads share one gtag.js. The noscript iframe of Tag Manager comes right after the opening body tag (in the footer for themes without `wp_body_open`), and only where the container loads without consent.
* Nothing is added for logged-in users who can edit posts (on by default), in the admin area, feeds, previews and embeds, or while Site Kit by Google (per module), GTM4WP, Matomo Analytics or Connect Matomo add the same service.
* Filters `geode/matomo/enabled`, `geode/ga4/enabled`, `geode/gtm/enabled`, `geode/google_ads/enabled`, `geode/ga4/config`, `geode/google_ads/config`, `geode/matomo/commands`, `geode/gtm/noscript`, `geode/analytics/consent` (shared consent decision), `geode/analytics/consent_mode` and `geode/analytics/other_plugin`.
* New abilities `geode/get-connections` and `geode/update-connections` for AI agents: read and change verification codes, Plausible and all analytics settings, also from pasted snippets, with preview (dry run), change log and undo.
* The new settings are part of the settings export and import, logged and can be undone.

= 1.2.0 =

* Plausible Analytics under GEODE > Connections, off by default. Paste the snippet from Plausible, or only the script address or the domain: GEODE reads script address, script version, domain and endpoint into fields and does not store the snippet. Works with the current Plausible script (`pa-….js` with `plausible.init()`, since October 2025) and the older `script.js` with `data-domain`, `data-api` and extensions in the file name, also self-hosted and behind a proxy.
* Switches for outbound links, file downloads and 404 pages (event "404" with the path as property "path"), and "Leave out editors" (on by default: logged-in users who can edit posts are not counted).
* The script is enqueued with `defer`, only in the frontend: not in the admin area, in feeds, previews or embeds. While the official Plausible Analytics plugin is active, GEODE adds nothing and shows a notice.
* Filters `geode/plausible/enabled`, `geode/plausible/init_options` and `geode/plausible/script_attributes`.
* The Plausible settings are part of the settings export and import, logged and can be undone.
* The Connections page now has two sections: verification codes and Plausible Analytics.
* New placeholder `{home}` for the address of your site in person URLs, additional schema nodes and the custom JSON-LD of a page, for example `{home}#organization` or `{home}/about-us/`. It is stored as written and replaced on output, so moving a site from a test address breaks nothing.
* Structured data: in the custom JSON-LD of a page, `#name` references to nodes of the whole site (organization or person, website, logo, persons, additional nodes on all pages) now point to the home page. All other `#name` references still point to the page itself.
* Fix: additional schema nodes resolve `#name` references at any depth (for example `"hasOfferCatalog": {"@id": "#offers"}`), not only their own @id.
* Fix: the person of an author whose archive URL already has a fragment (for example a team page `/about-us#jane`) got a second fragment in its @id (`#jane#person`). The fragment is removed first.
* Fix: a plain redirect for a path (query strings ignored) no longer swallows regex redirects that ask for a query string on the same path, such as `^/listing/\?id=123$`. Requests with a query string try these regex redirects first. Saving such a pair shows a warning that says which addresses go where.
* The description of the ability `geode/delete-redirects` says that its REST endpoint only accepts HTTP DELETE (POST answers 405).

= 1.1.0 =

* AI access without extra plugins: GEODE brings its own MCP server (Streamable HTTP, `/wp-json/geode/v1/mcp`). Tools are the GEODE abilities with the same rights, previews (dry run), change log and undo. The MCP Adapter plugin is no longer needed and keeps working.
* New page GEODE > AI access: set up the access with one click (user with the role "GEODE AI access" and an application password, shown once with the command for Claude Code), revoke it, or set it up by hand.
* Switch "MCP access enabled" on GEODE > AI access, on by default. Switched off, the MCP server does not answer at all (its address returns 404), also not to valid application passwords. "Set up AI access" switches it on. The switch is logged, can be undone and is part of the settings export and import. The filter `geode/mcp/enabled` still wins over the setting.
* No limit of MCP tool calls by default. Developers can set one with the filter `geode/mcp/rate_limit` (calls per user and minute).
* First steps at the top of the overview page while points are open, with a button to hide them for the site. They stay under Tools > First steps.
* The overview page links to AI access instead of showing the setup itself.
* New template variable `%customfield(name)%` (as in Rank Math) for titles, descriptions and social texts of entries, in the templates and per entry, with live preview. Fields with an underscore at the start work; internal WordPress fields and names that suggest a secret stay empty. Filters `geode/meta/custom_field_allowed` and `geode/meta/custom_field_value`.
* Yoast SEO import: `%%cf_name%%` becomes `%customfield(name)%`, `%%category_title%%` becomes `%term%`, `%%focuskw%%` in titles and descriptions of entries becomes the imported focus keyword. Variables without an equivalent are shown as warnings per template, post type and taxonomy, in the preview (dry run), in the import report and after the automatic import.
* Warning on the overview page and in the first steps when Rank Math data is found (plugin, settings or entries with a Rank Math title or description), with the number of affected entries. There is no Rank Math import yet.

= 1.0.0 =

First public release.

* Content analysis: SEO checks around the focus keyword and readability checks (Flesch for English and German, transition words, passive voice, sentence and paragraph length, subheadings), updated while writing. Cornerstone content, scores and filters in the post lists, internal link counter with incoming links.
* Blocks "FAQ (GEODE)" and "How-to (GEODE)" with FAQPage and HowTo data; structured data of Yoast's FAQ and how-to blocks is kept.
* Schema feed for AI agents: /schemamap.xml and one REST feed per post type, imported switch from Yoast.
* Tools: first steps checklist with a notice after activation, export and import of all settings, file editor for .htaccess and robots.txt with backup and automatic rollback.
* Breadcrumbs: template tag geode_breadcrumb(), shortcode [geode_breadcrumb], block, settings like Yoast and a breadcrumb title per page. Themes that call yoast_breadcrumb() or use [wpseo_breadcrumb] keep working when Yoast SEO is not loaded.
* Primary category per post, used for the breadcrumb and for %category% in permalinks.
* Crawl optimization: archives and attachment pages off, category base removal with 301 from old URLs, RSS additions, head and header clean-up, ten kinds of feeds off, search clean-up, robots.txt rules for search, wp-json and AdsBot, utm_ parameters behind #, removal of unknown URL parameters (click ids of ad networks always stay).
* Per page: noimageindex, noarchive, nosnippet, page type and article type. Social title, description and image for author and date archives.
* Organization: tax ID, D-U-N-S, LEI, NAICS, ISO 6523, number of employees and policy pages.
* Verification codes for Google, Bing, Baidu, Yandex, Ahrefs and Pinterest.
* Yoast SEO import extended to all of the above, including verification codes and AI crawler switches.
* Fix: no error when the Yoast option for social profiles does not exist.

= 0.2.2 =

* Notice when another SEO plugin is active (with a deactivate button), also as a Site Health test and in geode/get-status.
* Redirects: the home page cannot be redirected by mistake; warnings for ignored query strings and patterns that match the home page.
* 404 log: WordPress content parameters stay in the path ("/?p=12" instead of "/"); hidden files such as /.env are skipped; times in the ability output are UTC.
* robots.txt: no second block from Yoast SEO while GEODE serves the file.
* llms.txt: legal pages are recognised by their address; summary falls back to the home page description; a person who publishes the site is not used as its name.
* Automatic descriptions separate line breaks with commas.
* Structured data: the WebPage name is the SEO title; the home page is no longer "about" a person who publishes the site but has their own website.
* Generated files (sitemaps, llms.txt) are rebuilt after an update.

= 0.2.1 =

* Check internal links: finds broken links and links through redirects on all published pages and adds broken targets to the 404 log.

= 0.2.0 =

* Structured data: fill fields from the website, persons, opening hours, additional schema nodes, import of existing structured data.
* Yoast SEO data is taken over automatically.
* robots.txt is edited as one text; an existing file can be taken over.
* Search result preview under every title and description template; bulk editing saves single fields.
* German translation.
* Security: rights per post, change log and redirects checked per role.

= 0.1.0 =

* First development version.
