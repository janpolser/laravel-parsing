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
        try:
            result = page.evaluate(script, url)
        except Exception:
            page.wait_for_timeout(500)
            continue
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


def location_names(location):
    names = location.get("names") if isinstance(location.get("names"), dict) else {}
    name = names.get("1") or next((value for value in names.values() if value), str(location.get("id")))
    parent = location.get("parent") if isinstance(location.get("parent"), dict) else None
    parent_id = parent.get("id") if parent else None
    return str(name), parent_id if isinstance(parent_id, int) and parent_id > 0 else None


def wait_regions_page(page):
    page.goto("https://www.avito.ru/regions", wait_until="commit", timeout=30000)
    end = monotonic() + 30
    while monotonic() < end:
        try:
            title = page.title()
            if "проблема с IP" in title or "много запросов" in title:
                raise RuntimeError("Страница регионов недоступна с текущего IP.")
            if title and not PENDING_TEXT.search(title) and page.locator('a[data-marker^="city("]').count() > 100:
                return
        except RuntimeError:
            raise
        except Exception:
            pass
        page.wait_for_timeout(250)
    raise RuntimeError("Страница регионов не загрузилась.")


def fetch_regions_cities(page):
    wait_regions_page(page)
    links = page.evaluate(
        "() => Array.from(document.querySelectorAll('a[data-marker^=\"city(\"]')).map(a => ({href: a.getAttribute('href') || '', text: (a.innerText || '').trim()}))"
    )
    seen = {}
    for item in links:
        href = item.get("href", "").strip()
        name = " ".join(item.get("text", "").split())
        if not re.fullmatch(r"/[a-z0-9_-]+/?", href) or not name:
            continue
        slug = href.strip("/")
        seen.setdefault(slug, {"slug": slug, "name": name})
    return list(seen.values())


def context_ip(context):
    try:
        response = context.request.get("https://api.ipify.org/?format=json", timeout=10000)
        if response.ok:
            payload = response.json()
            if isinstance(payload, dict) and payload.get("ip"):
                return str(payload["ip"])
    except Exception:
        pass
    return None


def fetch_queries_file(page, queries, delay_ms, session_ip=None):
    page.goto("https://www.avito.ru/all/vakansii", wait_until="commit", timeout=30000)
    page.wait_for_timeout(1500)
    results = []
    processed = 0
    message = None
    if session_ip is None:
        session_ip = context_ip(page.context)
    for query_index, query in enumerate(queries):
        if processed > 0 and (processed % 10 == 0):
            current_ip = context_ip(page.context)
            if session_ip and current_ip and current_ip != session_ip:
                message = f"IP шлюза изменился внутри сессии ({session_ip} -> {current_ip}); сессия остановлена."
                break
        try:
            raw = fetch_locations(page, 621540, query, 100)
        except Exception as exc:
            message = str(exc)[:200]
            break
        locations = []
        for location in raw:
            if not isinstance(location, dict):
                continue
            location_id = location.get("id")
            if not isinstance(location_id, int) or location_id < 1:
                continue
            name, parent_id = location_names(location)
            locations.append({
                "id": location_id,
                "name": name,
                "parent_avito_location_id": parent_id,
            })
        results.append({"query": query, "locations": locations})
        processed += 1
        if query_index == 0:
            current_ip = context_ip(page.context)
            if session_ip and current_ip and current_ip != session_ip:
                message = f"IP шлюза изменился внутри сессии ({session_ip} -> {current_ip}); сессия остановлена."
                break
        if delay_ms > 0:
            page.wait_for_timeout(delay_ms)
    return results, processed, message


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--from-regions", action="store_true")
    parser.add_argument("--queries-file")
    parser.add_argument("--query", action="append", default=[])
    parser.add_argument("--limit", type=int, default=100)
    parser.add_argument("--delay-ms", type=int, default=500)
    parser.add_argument("--headless", action="store_true")
    args = parser.parse_args()

    result = {"ok": False, "locations": [], "results": [], "message": None, "queries": 0}
    try:
        from playwright.sync_api import sync_playwright

        proxy = proxy_from_env()
        with sync_playwright() as pw:
            browser = pw.chromium.launch(proxy=proxy, headless=args.headless)
            try:
                context = browser.new_context(locale="ru-RU", timezone_id="Europe/Moscow", viewport={"width": 1366, "height": 900})
                page = context.new_page()
                session_ip = context_ip(context)
                if args.from_regions:
                    result["locations"] = fetch_regions_cities(page)
                    current_ip = context_ip(context)
                    if session_ip and current_ip and session_ip != current_ip:
                        raise RuntimeError(f"IP шлюза изменился внутри сессии ({session_ip} -> {current_ip}).")
                    result["ok"] = True
                elif args.queries_file:
                    queries = json.loads(open(args.queries_file, encoding="utf-8").read())
                    if not isinstance(queries, list):
                        raise ValueError("Файл запросов должен содержать JSON-массив.")
                    queries = [str(query) for query in queries if str(query).strip() != ""]
                    results, processed, message = fetch_queries_file(page, queries, max(0, args.delay_ms), session_ip)
                    result["results"] = results
                    result["queries"] = processed
                    result["message"] = message
                    result["ok"] = True
                else:
                    queries = [str(query) for query in args.query if str(query).strip() != ""]
                    page.goto("https://www.avito.ru/all/vakansii", wait_until="commit", timeout=30000)
                    results, processed, message = fetch_queries_file(page, queries, max(0, args.delay_ms), session_ip)
                    result["results"] = results
                    result["queries"] = processed
                    result["message"] = message
                    result["ok"] = True
            finally:
                browser.close()
    except Exception as exc:
        result["message"] = f"{type(exc).__name__}: {exc}"[:300]
    emit(result)


if __name__ == "__main__":
    main()
