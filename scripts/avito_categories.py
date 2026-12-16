"""Получает категории вакансий Avito из встроенных данных страницы выдачи."""
import argparse
import json
import os
import re
from time import monotonic
from urllib.parse import urlsplit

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


def parse_categories(content):
    text = content.replace('\\"', '"')
    found = {}
    for match in re.finditer(r'"categoryId"\s*:\s*111\b', text):
        start = text.rfind("{", max(0, match.start() - 400), match.start())
        if start == -1:
            continue
        depth = 0
        end = None
        for index in range(start, min(len(text), start + 4000)):
            char = text[index]
            if char == "{":
                depth += 1
            elif char == "}":
                depth -= 1
                if depth == 0:
                    end = index + 1
                    break
        if end is None:
            continue
        try:
            obj = json.loads(text[start:end])
        except Exception:
            continue
        category_id = obj.get("id")
        name = obj.get("name")
        if not isinstance(category_id, int) or not isinstance(name, str):
            continue
        if name.strip().lower() == "ищу работу":
            continue
        url_path = obj.get("url") if isinstance(obj.get("url"), str) else None
        slug = None
        if url_path:
            slug_match = re.search(r"/vakansii/([a-z0-9_~-]+?)(?:-[A-Za-z0-9_~-]+)?(?:[/?]|$)", url_path)
            if slug_match:
                slug = slug_match.group(1)
        filters = obj.get("params") if isinstance(obj.get("params"), dict) else None
        found[category_id] = {
            "avito_category_id": category_id,
            "parent_avito_category_id": obj.get("categoryId") if isinstance(obj.get("categoryId"), int) else 111,
            "name": name.strip(),
            "slug": slug,
            "url_path": url_path,
            "filter_params": filters,
            "level": obj.get("level") if isinstance(obj.get("level"), int) else None,
        }
    return list(found.values())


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


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--headless", action="store_true")
    args = parser.parse_args()
    result = {"ok": False, "categories": [], "message": None}
    try:
        from playwright.sync_api import sync_playwright

        proxy = proxy_from_env()
        with sync_playwright() as pw:
            browser = pw.chromium.launch(proxy=proxy, headless=args.headless)
            try:
                context = browser.new_context(locale="ru-RU", timezone_id="Europe/Moscow", viewport={"width": 1366, "height": 900})
                page = context.new_page()
                session_ip = context_ip(context)
                page.goto("https://www.avito.ru/rossiya/vakansii", wait_until="commit", timeout=30000)
                end = monotonic() + 30
                loaded = False
                while monotonic() < end:
                    try:
                        title = page.title()
                        if "проблема с IP" in title or "много запросов" in title:
                            raise RuntimeError("Страница вакансий недоступна с текущего IP.")
                        if title and not PENDING_TEXT.search(title) and page.locator('[data-marker="item"]').count() > 0:
                            loaded = True
                            break
                    except RuntimeError:
                        raise
                    except Exception:
                        pass
                    page.wait_for_timeout(250)
                if not loaded:
                    raise RuntimeError("Страница вакансий не загрузилась.")
                categories = parse_categories(page.content())
                current_ip = context_ip(context)
                if session_ip and current_ip and session_ip != current_ip:
                    raise RuntimeError(f"IP шлюза изменился внутри сессии ({session_ip} -> {current_ip}).")
                result["ok"] = True
                result["categories"] = categories
            finally:
                browser.close()
    except Exception as exc:
        result["message"] = f"{type(exc).__name__}: {exc}"[:300]
    emit(result)


if __name__ == "__main__":
    main()
