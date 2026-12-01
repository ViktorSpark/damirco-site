#!/usr/bin/env python3
"""Build cross-links between catalog products/categories and knowledge base articles.

Reads:
  - site/catalog/data/catalog.json
  - mvp-agent-exchange/data/db/catalog_2002.db

Writes:
  - site/catalog/data/kb_links.json

The mapping is intentionally conservative: product pages get 1-3 relevant KB
articles only when the title match is strong; otherwise they get a link to the
relevant KB category. KB articles always get a link to the relevant catalog
category and, when available, up to 6 matching products.
"""
from __future__ import annotations

import json
import re
import sqlite3
from collections import defaultdict
from pathlib import Path

ROOT = Path(__file__).resolve().parents[3]  # damirco/
SITE = ROOT / "site"
WORKSPACE = Path(__file__).resolve().parents[4]  # Default Project
DB = WORKSPACE / "mvp-agent-exchange" / "data" / "db" / "catalog_2002.db"
CATALOG = SITE / "catalog" / "data" / "catalog.json"
OUT = SITE / "catalog" / "data" / "kb_links.json"

# Catalog category slug -> knowledge base category slugs.
CATALOG_TO_KB = {
    "anker-shurup-po-betonu-muaf": ["ankery-metallicheskie", "vinty"],
    "bury": ["instrumenty"],
    "fasadnye-dyubeli": ["dyubeli"],
    "himicheskie-ankery": ["ankery-metallicheskie"],
    "mehanicheskie-ankery": ["ankery-metallicheskie"],
    "prinadlezhnosti-dlya-himicheskih-ankerov": ["ankery-metallicheskie", "instrumenty"],
    "samosverlyaschie-vinty": ["vinty", "samorezy"],
    "shpilki": ["shpilki", "shpilki-rezbovye"],
    "sverla": ["instrumenty"],
    "tarelchatye-dyubeli": ["dyubeli"],
    "vinty-dlya-sendvich-paneley": ["vinty", "samorezy"],
    "zaklepki": ["zaklepki"],
    "dyubeli": ["dyubeli"],
    "samorezy": ["samorezy", "samorezy-shurupy"],
    "bystryy-montazh": ["dyubeli", "vinty"],
    "derevyannoe-domostroenie": ["samorezy", "samorezy-shurupy"],
}

KB_TO_CATALOG = {
    "ankery-metallicheskie": "mehanicheskie-ankery",
    "dyubeli": "dyubeli",
    "vinty": "samosverlyaschie-vinty",
    "instrumenty": "bury",
    "samorezy": "samorezy",
    "samorezy-shurupy": "samorezy",
    "shpilki": "shpilki",
    "shpilki-rezbovye": "shpilki",
    "zaklepki": "zaklepki",
}

STOP = set(
    "для по с и в на из от до мм шт штук уп упаковка серия тип сталь стальной "
    "стальная оцинкованный оцинкованная нержавеющая нержавеющий черный желтый "
    "белый серый купить оптом цена размер длина диаметр крепление крепёж метизы "
    "изделие товар арт артикул".split()
)
WEAK = set(
    "анкер анкеры анкерный дюбель дюбели саморез саморезы винт винты болт болты "
    "гайка гайки шайба шайбы заклепка заклепки шпилька шпильки сверло сверла "
    "бур буры хомут хомуты".split()
)


def slugify(s: str, maxlen: int = 80) -> str:
    s = (s or "").strip().lower().replace("ё", "е")
    tr = {
        "а": "a", "б": "b", "в": "v", "г": "g", "д": "d", "е": "e", "ж": "zh",
        "з": "z", "и": "i", "й": "y", "к": "k", "л": "l", "м": "m", "н": "n",
        "о": "o", "п": "p", "р": "r", "с": "s", "т": "t", "у": "u", "ф": "f",
        "х": "h", "ц": "ts", "ч": "ch", "ш": "sh", "щ": "sch", "ъ": "", "ы": "y",
        "ь": "", "э": "e", "ю": "yu", "я": "ya",
    }
    out = []
    for ch in s:
        if ch in tr:
            out.append(tr[ch])
        elif ch.isalnum():
            out.append(ch)
        elif ch in " -_/.,()":
            out.append("-")
    slug = re.sub(r"-+", "-", "".join(out)).strip("-")
    return (slug[:maxlen].strip("-") or "item")


def norm_tokens(text: str) -> set[str]:
    text = (text or "").lower().replace("ё", "е")
    text = re.sub(r"[^a-zа-я0-9]+", " ", text)
    return {t for t in text.split() if len(t) >= 3 and t not in STOP}


def match_score(product_title: str, kb_name: str) -> float:
    p = norm_tokens(product_title)
    k = norm_tokens(kb_name)
    if not p or not k:
        return 0.0
    score = sum(0.4 if t in WEAK else 1.0 for t in (p & k))
    pl, kl = product_title.lower(), kb_name.lower()
    if kl in pl or pl in kl:
        score += 3.0
    return score


def load_kb() -> tuple[list[dict], dict[str, str], dict[str, str]]:
    con = sqlite3.connect(f"file:{DB}?mode=ro", uri=True)
    con.row_factory = sqlite3.Row
    cats = [dict(r) for r in con.execute("SELECT id, name FROM categories ORDER BY name")]
    types = [dict(r) for r in con.execute("SELECT * FROM product_types ORDER BY category_id, name")]

    cat_slug: dict[str, str] = {}
    cat_names: dict[str, str] = {}
    used = set()
    for c in cats:
        s = slugify(c["name"])
        base, i = s, 2
        while s in used:
            s = f"{base}-{i}"
            i += 1
        used.add(s)
        cat_slug[c["id"]] = s
        cat_names[s] = c["name"]

    type_slug: dict[int, str] = {}
    used = set()
    for t in types:
        s = slugify(t["name"])
        base, i = s, 2
        while s in used:
            s = f"{base}-{i}"
            i += 1
        used.add(s)
        type_slug[t["id"]] = s

    for t in types:
        t["slug"] = type_slug[t["id"]]
        t["category_slug"] = cat_slug.get(t["category_id"], "")
    return types, cat_slug, cat_names


def main() -> None:
    catalog = json.loads(CATALOG.read_text(encoding="utf-8"))
    products = catalog["products"]
    kb_items, kb_cat_slug, kb_cat_names = load_kb()

    kb_by_cat: dict[str, list[dict]] = defaultdict(list)
    for item in kb_items:
        kb_by_cat[item["category_slug"]].append(item)

    product_links: dict[str, list[dict]] = {}
    kb_products: dict[str, list[dict]] = defaultdict(list)

    for p in products:
        allowed_cats = CATALOG_TO_KB.get(p["category_slug"], [])
        candidates = []
        for cat in allowed_cats:
            candidates.extend(kb_by_cat.get(cat, []))
        if not candidates:
            candidates = kb_items

        ranked = []
        for item in candidates:
            s = match_score(p["title"], item["name"])
            if s >= 1.4:
                ranked.append((s, item))
        ranked.sort(key=lambda x: (-x[0], x[1]["name"]))
        chosen = ranked[:3]

        if chosen:
            product_links[p["slug"]] = [
                {
                    "slug": item["slug"],
                    "name": item["name"],
                    "category": item.get("category_slug", ""),
                }
                for _, item in chosen
            ]
            for score, item in chosen:
                kb_products[item["slug"]].append(
                    {
                        "slug": p["slug"],
                        "title": p["title"],
                        "category": p["category"],
                        "price": p.get("price") or "",
                        "score": round(score, 2),
                    }
                )

    # Limit reverse links to 6 products per article.
    for slug in list(kb_products):
        kb_products[slug].sort(key=lambda x: (-x["score"], x["title"]))
        kb_products[slug] = kb_products[slug][:6]

    catalog_categories = {}
    for cat in catalog["meta"]["categories"]:
        slug = cat["slug"]
        kb_cats = CATALOG_TO_KB.get(slug, [])
        items = []
        for kb_cat in kb_cats:
            items.extend(kb_by_cat.get(kb_cat, []))
        items.sort(key=lambda x: x["name"])
        catalog_categories[slug] = {
            "name": cat["name"],
            "kb_categories": [
                {"slug": kb_cat, "name": kb_cat_names.get(kb_cat, kb_cat)}
                for kb_cat in kb_cats
            ],
            "kb_items": [
                {"slug": x["slug"], "name": x["name"]}
                for x in items[:6]
            ],
        }

    kb_categories = {}
    for slug, name in kb_cat_names.items():
        cat_slug = KB_TO_CATALOG.get(slug)
        kb_categories[slug] = {
            "name": name,
            "catalog_category": (
                {"slug": cat_slug, "name": next((c["name"] for c in catalog["meta"]["categories"] if c["slug"] == cat_slug), cat_slug)}
                if cat_slug else None
            ),
        }

    data = {
        "products": product_links,
        "kb_items": kb_products,
        "catalog_categories": catalog_categories,
        "kb_categories": kb_categories,
    }
    OUT.write_text(json.dumps(data, ensure_ascii=False, indent=2), encoding="utf-8")

    print(f"products with KB links: {len(product_links)} / {len(products)}")
    print(f"KB items with product links: {len(kb_products)} / {len(kb_items)}")
    print(f"catalog categories mapped: {sum(1 for c in catalog_categories.values() if c['kb_items'])} / {len(catalog_categories)}")
    print(f"wrote {OUT}")


if __name__ == "__main__":
    main()
