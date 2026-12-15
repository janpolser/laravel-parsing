"""Загружает публичную страницу вакансий Avito через Chromium и сохраняет HTML."""
import argparse
import json
import os
import re
from pathlib import Path
from time import monotonic
from urllib.parse import urlsplit

CAPTCHA_SELECTOR = 'iframe[src*="captcha" i], [data-marker*="captcha" i]'
PENDING_TEXT = re.compile(r"нужна небольшая проверка браузера|доступ ограничен:?\s*проверка безопасности", re.I)
HARD_TEXT = re.compile(
    r"страница не загрузилась из-за проблем с IP|с него ид[её]т очень много запросов|"
    r"проблема с IP|подтвердите,? что вы не робот|доступ (?:временно )?ограничен|"
    r"попробуйте позже|слишком много запросов|too many requests|access denied",
    re.I,
)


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


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--page", type=int, default=1)
    parser.add_argument("--html-output", type=Path)
    parser.add_argument("--headless", action="store_true")
    args = parser.parse_args()
    if args.page < 1:
        parser.error("Номер страницы должен быть положительным.")

    result = {
        "ok": False,
        "http_status": None,
        "denial_status": None,
        "retry_after": None,
        "cards": 0,
        "title": "",
        "message": None,
    }
    url = "https://www.avito.ru/rossiya/vakansii" + (f"?p={args.page}" if args.page > 1 else "")

    try:
        from playwright.sync_api import Error, sync_playwright

        proxy = proxy_from_env()
        with sync_playwright() as pw:
            browser = pw.chromium.launch(proxy=proxy, headless=args.headless)
            try:
                context = browser.new_context(locale="ru-RU", timezone_id="Europe/Moscow", viewport={"width": 1366, "height": 900})
                tab = context.new_page()
                state = {"http_status": None, "denied": None, "retry_after": None}

                def observe(response):
                    parsed = urlsplit(response.url)
                    host = (parsed.hostname or "").lower()
                    if not (host == "avito.ru" or host.endswith(".avito.ru")):
                        return
                    is_main = response.request.is_navigation_request() and response.request.frame == tab.main_frame
                    is_list = host == "app.avito.ru" and parsed.path == "/api/11/items"
                    if is_main:
                        state["http_status"] = response.status
                    if (is_main or is_list) and response.status in (403, 429):
                        state["denied"] = response.status
                        state["retry_after"] = response.headers.get("retry-after")

                tab.on("response", observe)
                try:
                    response = tab.goto(url, wait_until="commit", timeout=30000)
                    if response is not None:
                        state["http_status"] = response.status
                except Error as exc:
                    operation = re.match(r"[A-Za-z]+\.[A-Za-z_]+(?=:)", str(exc))
                    result["message"] = operation.group() if operation else type(exc).__name__
                    emit(result)

                deadline = monotonic() + 10
                pending_seen = False
                while monotonic() < deadline:
                    if state["denied"] is not None:
                        break
                    try:
                        if tab.locator('[data-marker="item"]').count() > 0:
                            break
                        if tab.get_by_text(PENDING_TEXT).first.is_visible():
                            if not pending_seen:
                                pending_seen = True
                                deadline = monotonic() + 25
                        elif tab.get_by_text(HARD_TEXT).first.is_visible() or tab.locator(CAPTCHA_SELECTOR).first.is_visible():
                            if state["denied"] is None:
                                state["denied"] = state["http_status"] if state["http_status"] in (403, 429) else 429
                            break
                    except Error:
                        pass
                    tab.wait_for_timeout(250)

                result["http_status"] = state["http_status"]
                result["denial_status"] = state["denied"]
                result["retry_after"] = state["retry_after"]
                try:
                    result["title"] = tab.title()[:200]
                    result["cards"] = tab.locator('[data-marker="item"]').count()
                except Error:
                    pass
                if state["denied"] is not None:
                    result["message"] = f"Отказ Avito HTTP {state['denied']}."
                elif result["cards"] > 0:
                    html = tab.content()
                    if args.html_output is not None:
                        args.html_output.write_text(html, encoding="utf-8")
                    result["ok"] = True
                else:
                    result["message"] = "Карточки вакансий не найдены."
            finally:
                browser.close()
    except Exception as exc:
        result["message"] = f"{type(exc).__name__}: {exc}"[:300]
    emit(result)


if __name__ == "__main__":
    main()
