# GEODE – SEO & GEO von taismo

**Kostenloses WordPress-Plugin für SEO und GEO.** GEODE erledigt klassische Suchmaschinenoptimierung und Generative Engine Optimization für ChatGPT, Perplexity, Gemini und Googles KI-Übersichten an einem Ort: Metadaten, ein zusammenhängender JSON-LD-Graph, XML-Sitemaps, robots.txt, llms.txt, Weiterleitungen und die Steuerung von KI-Crawlern.

[Im WordPress-Plugin-Verzeichnis installieren](https://wordpress.org/plugins/geode/) · [Plugin-Seite auf taismo.de](https://taismo.de/geode/) · [English](README.md)

## Warum GEODE

Suchmaschinen bewerten Seiten, KI-Systeme zitieren Quellen. Beide müssen verstehen, wer hinter einer Website steht, was sie anbietet und welche Seite welche Frage beantwortet. GEODE verbindet Organisation, Personen, Website, Seiten und Artikel in einem JSON-LD-Graphen mit festen `@id`-Kennungen. So sieht jedes System eine einheitliche Entität.

- **Strukturierte Daten als ein Graph:** Organisation oder Person, Website, Webseite, Breadcrumbs und Artikel, über feste Kennungen verbunden, dazu Profile (sameAs), Kennnummern und Richtlinienseiten.
- **llms.txt und Steuerung von KI-Crawlern:** eine dynamische llms.txt aus den veröffentlichten Seiten und je ein Schalter pro KI-Crawler (GPTBot, ClaudeBot, PerplexityBot, Google-Extended und weitere) in der robots.txt.
- **Darstellung in der Suche:** Titel und Beschreibungen mit Vorlagen und Variablen, Canonical und Robots je Seite, Open Graph und X Cards, Breadcrumbs.
- **Inhaltsanalyse** ohne Keyword-Dichte: SEO- und Lesbarkeitsprüfungen beim Schreiben.
- **Weiterleitungen und 404-Protokoll**, automatische Weiterleitung bei geänderter URL, Prüfung aller internen Links.
- **Einfacher Umstieg von Yoast SEO:** GEODE übernimmt die Yoast-Daten automatisch.
- **Gebaut für KI-Agenten:** Ein MCP-Server ist eingebaut. Claude Code und andere Agenten lesen und ändern SEO-Daten mit Vorschau, Änderungsprotokoll und Rücknahme per Klick.
- **Analyse und Tracking (optional):** Plausible, Matomo, Google Analytics, Google Tag Manager und Google Ads, mit Einwilligung über die WP Consent API.

Alle Funktionen, die FAQ und das Änderungsprotokoll stehen in der [readme.txt](readme.txt) (Englisch).

## Voraussetzungen

WordPress 6.5 oder neuer, PHP 7.4 oder neuer.

## Installation

GEODE im WordPress-Plugin-Verzeichnis installieren (Plugins > Installieren > „GEODE“ suchen) oder die aktuelle Version bei [WordPress.org](https://wordpress.org/plugins/geode/) herunterladen. Danach die ersten Schritte auf der GEODE-Übersicht abarbeiten.

## Entwicklung

Dieses Repository enthält den Quelltext so, wie er auf WordPress.org veröffentlicht wird. Eine GitHub Action überträgt jede veröffentlichte Version in das SVN von WordPress.org (`.github/workflows/deploy.yml`). Was in `.distignore` steht, gehört nicht zum Plugin.

Übersetzungen laufen über [translate.wordpress.org](https://translate.wordpress.org/projects/wp-plugins/geode/).

Fehlermeldungen und Fragen: im [Support-Forum auf WordPress.org](https://wordpress.org/support/plugin/geode/) oder als Issue hier.

## Über taismo

GEODE wird von [taismo](https://taismo.de/) entwickelt, der SEO- und GEO-Agentur aus München, gegründet 2019 von [Dominik Breitbach](https://dominik-breitbach.de/). Wir haben GEODE für unsere eigene Kundenarbeit gebaut und stellen es kostenlos zur Verfügung.

## Lizenz

GPLv2 oder später, siehe [LICENSE](LICENSE).
