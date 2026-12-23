#!/usr/bin/env python3
"""Генерирует sitemap.xml для статического сайта damirco.ru."""
from __future__ import annotations

import html
import os
from datetime import datetime, timezone
from pathlib import Path

ROOT = Path(__file__).resolve().parent
BASE = "https://damirco.ru"
SKIP_DIRS = {".git", "agent", "sales-school", "vendor", "node_modules", "feed", "quiz"}
SKIP_PREFIXES = {
    ("catalog", "build"),
    ("knowledge", "build"),
    ("knowledge", "tools"),
}
SKIP_FILES = {"tests.html", "catalog.html", "404.html"}


def is_skipped(path: Path) -> bool:
    rel = path.relative_to(ROOT)
    parts = rel.parts
    if any(part in SKIP_DIRS for part in parts[:-1]):
        return True
    if any(parts[:len(prefix)] == prefix for prefix in SKIP_PREFIXES):
        return True
    if rel.name in SKIP_FILES:
        return True
    return False


def page_url(path: Path) -> str:
    rel = path.relative_to(ROOT)
    if rel.name == "index.html":
        parent = rel.parent
        if str(parent) == ".":
            return BASE + "/"
        return f"{BASE}/{parent.as_posix().strip('/')}/"
    return f"{BASE}/{rel.as_posix()}"


def lastmod(path: Path) -> str:
    ts = datetime.fromtimestamp(path.stat().st_mtime, tz=timezone.utc)
    return ts.strftime("%Y-%m-%d")


def main() -> None:
    urls: dict[str, str] = {}
    for path in ROOT.rglob("*.html"):
        if is_skipped(path):
            continue
        url = page_url(path)
        urls[url] = lastmod(path)

    lines = [
        '<?xml version="1.0" encoding="UTF-8"?>',
        '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">',
    ]
    for url in sorted(urls):
        lines.append("  <url>")
        lines.append(f"    <loc>{html.escape(url)}</loc>")
        lines.append(f"    <lastmod>{urls[url]}</lastmod>")
        lines.append("  </url>")
    lines.append("</urlset>")
    (ROOT / "sitemap.xml").write_text("\n".join(lines) + "\n", encoding="utf-8")
    print(f"sitemap.xml: {len(urls)} URLs")


if __name__ == "__main__":
    main()
