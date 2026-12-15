"""Получает локации Avito через Playwright-сессию и веб-API slocations."""
import argparse
import json
import os
import re
from time import monotonic
from urllib.parse import quote, urlsplit

PENDING_TEXT = re.compile(r"проверка безопасности|нужна небольшая проверка браузера", re.I)


def proxy_from_env():
    entries = re.split(r"[,\n]", os.getenv("SCRAPER_PROXY_URLS", ""))
    first = next((entry.strip() for entry in entries if entry.strip()), "")
    gateway = os.getenv("AVITO_GATEWAY_URL", "").strip() or first
    if not gateway:
        return None
    url = urlsplit(gateway)
    if (url.scheme not in ("http", "socks5", "socks5h") or not url.hostname or not url.port
            or url.username is not None or url.password is not None
            or url.path not in ("", "/") or url.query or url.fragment):
        raise ValueError("Некорректный адрес HTTP- или SOCKS5-шлюза.")
    scheme = "http" if url.scheme == "http" else "socks5"
    return {"server": f"{scheme}://{url.netloc}"}


def emit(result):
    print(json.dumps(result, ensure_ascii=False), flush=True)
    raise SystemExit(0)


def fetch_json(page, url):
    script = """async (url) => {
        const response = await fetch(url, {
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-Source': 'client-browser'
            },
            credentials: 'include'
        });
        return {status: response.status, text: await response.text()};
    }"""
    end = monotonic() + 25
    last_status = None
    while monotonic() < end:
        result = page.evaluate(script, url)
        last_status = result["status"]
        text = result["text"]
        if last_status == 200:
            return json.loads(text)
        if last_status == 439 and "pow_challenge" in text:
            page.wait_for_timeout(500)
            continue
        if last_status in (403, 429):
            raise RuntimeError(f"slocations HTTP {last_status}")
        page.wait_for_timeout(500)
    raise RuntimeError(f"slocations не ответил, последний HTTP {last_status}")


def fetch_locations(page, location_id, query, limit):
    url = (
        "https://www.avito.ru/web/1/slocations"
        f"?locationId={location_id}&limit={limit}&q={quote(query, safe='')}"
    )
    payload = fetch_json(page, url)
    result = payload.get("result") if isinstance(payload, dict) else None
    locations = result.get("locations") if isinstance(result, dict) else None
    return locations if isinstance(locations, list) else []


def discover_region_queries(page, max_queries):
    page.goto("https://www.avito.ru/regions", wait_until="commit", timeout=30000)
    end = monotonic() + 25
    while monotonic() < end:
        try:
            cards = page.locator("a[href]").count()
            if cards > 0 and not PENDING_TEXT.search(page.title()):
                break
        except Exception:
            pass
        page.wait_for_timeout(250)

    links = page.evaluate(
        "() => Array.from(document.querySelectorAll('a[href]')).map(a => ({href: a.getAttribute('href') || '', text: (a.innerText || '').trim()}))"
    )
    queries = []
    seen = set()
    excluded = {"all", "regions", "rossiya"}
    for item in links:
        href = item.get("href", "").strip()
        text = " ".join(item.get("text", "").split())
        if not re.fullmatch(r"/[a-z0-9_-]+/?", href) or not text or len(text) > 80:
            continue
        slug = href.strip("/")
        if slug in excluded or text in seen:
            continue
        seen.add(text)
        queries.append(text)
        if len(queries) >= max_queries:
            break
    return queries


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--location-id", type=int, default=621540)
    parser.add_argument("--query", action="append", default=[])
    parser.add_argument("--limit", type=int, default=100)
    parser.add_argument("--discover-regions", action="store_true")
    parser.add_argument("--max-queries", type=int, default=300)
    parser.add_argument("--headless", action="store_true")
    args = parser.parse_args()

    result = {"ok": False, "locations": [], "message": None, "queries": 0}
    try:
        from playwright.sync_api import sync_playwright

        proxy = proxy_from_env()
        with sync_playwright() as pw:
            browser = pw.chromium.launch(proxy=proxy, headless=args.headless)
            try:
                context = browser.new_context(locale="ru-RU", timezone_id="Europe/Moscow", viewport={"width": 1366, "height": 900})
                page = context.new_page()
                if args.discover_regions or not args.query:
                    queries = discover_region_queries(page, args.max_queries)
                else:
                    page.goto("https://www.avito.ru/all/vakansii", wait_until="commit", timeout=30000)
                    queries = args.query

                if not queries:
                    result["message"] = "Не найдено запросов для импорта локаций."
                    emit(result)

                seen = {}
                for query in queries:
                    for location in fetch_locations(page, args.location_id, query, args.limit):
                        if not isinstance(location, dict):
                            continue
                        location_id = location.get("id")
                        if not isinstance(location_id, int) or location_id < 1:
                            continue
                        names = location.get("names") if isinstance(location.get("names"), dict) else {}
                        name = names.get("1") or next((value for value in names.values() if value), str(location_id))
                        parent = location.get("parent") if isinstance(location.get("parent"), dict) else None
                        parent_id = parent.get("id") if parent else None
                        seen[location_id] = {
                            "avito_location_id": location_id,
                            "parent_avito_location_id": parent_id if isinstance(parent_id, int) and parent_id > 0 else None,
                            "name": str(name),
                        }
                result["ok"] = True
                result["locations"] = list(seen.values())
                result["queries"] = len(queries)
            finally:
                browser.close()
    except Exception as exc:
        result["message"] = f"{type(exc).__name__}: {exc}"[:300]
    emit(result)


if __name__ == "__main__":
    main()
