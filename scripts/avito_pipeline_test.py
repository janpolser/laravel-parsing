"""Проверка цепочки на локальном стенде или исследование сохранённого HAR."""
import argparse
import json
import os
import re
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from subprocess import PIPE, Popen
from threading import Thread
from urllib.error import HTTPError
from urllib.parse import parse_qs, urlsplit
from urllib.request import ProxyHandler, build_opener


def inspect_har(path):
    data = json.loads(path.read_text(encoding="utf-8-sig"))
    log = data.get("log") if isinstance(data, dict) else None
    if not isinstance(log, dict) or not isinstance(log.get("entries"), list):
        raise KeyError("log.entries")
    entries = log["entries"]
    found = 0
    for entry in entries:
        url = urlsplit(entry["request"]["url"])
        if (url.scheme, url.hostname, url.path) != ("https", "app.avito.ru", "/api/11/items"):
            continue
        params = parse_qs(url.query)
        page = params.get("page", [""])[0]
        status = int(entry["response"]["status"])
        has_key = bool(params.get("key"))
        print(f"Страница {page if page.isascii() and page.isdigit() else '?'}: "
              f"HTTP {status}, параметр key {'есть' if has_key else 'отсутствует'}.")
        found += 1
    print(f"Запросов списка в HAR: {found}. HAR показывает только браузерную часть проверки.")
    return 0 if found else 1


def observe_page(tab, record):
    from time import monotonic

    list_status = []
    denied = []

    def observe(response):
        url = urlsplit(response.url)
        is_list = url.hostname == "app.avito.ru" and url.path == "/api/11/items"
        if is_list:
            list_status.append(response.status)
            print(f"Список /api/11/items: HTTP {response.status}")
        if (url.hostname == "avito.ru" or (url.hostname or "").endswith(".avito.ru")) and response.status in (403, 429):
            denied.append(response.status)
            record(response.status, response.headers.get("retry-after"))

    tab.on("response", observe)
    page = tab.goto("https://www.avito.ru/rossiya/vakansii", wait_until="commit", timeout=20000)
    if page is None:
        print("Основная страница не вернула HTTP-ответ.")
        return 1
    print(f"Страница вакансий: HTTP {page.status}")
    if not page.ok or denied:
        return 1

    cards = tab.locator('[data-marker="item"]')
    challenge = tab.get_by_text(
        re.compile(r"подтвердите,? что вы не робот|доступ ограничен|пройдите проверку безопасности", re.I)
    )
    deadline = monotonic() + 8
    while monotonic() < deadline:
        if denied:
            return 1
        if challenge.first.is_visible() or tab.locator('iframe[src*="captcha" i]').first.is_visible():
            print("Страница запросила проверку доступа.")
            return 1
        if list_status and cards.count():
            break
        tab.wait_for_timeout(250)
    if denied:
        return 1
    count = cards.count()
    if not list_status:
        print("Запрос /api/11/items за время наблюдения не обнаружен.")
    print(f"Элементов карточек в DOM: {count}")
    return 0 if count or any(200 <= status < 300 for status in list_status) else 1


def gateway_proxy():
    entries = re.split(r"[,\n]", os.getenv("SCRAPER_PROXY_URLS", ""))
    first = next((entry.strip() for entry in entries if entry.strip()), "")
    gateway = os.getenv("AVITO_GATEWAY_URL", "").strip() or first
    message = "Нужен SOCKS5-шлюз без авторизации в AVITO_GATEWAY_URL или первой записи SCRAPER_PROXY_URLS."
    try:
        url = urlsplit(gateway)
        if (url.scheme not in ("socks5", "socks5h") or not url.hostname or not url.port or url.username is not None
                or url.password is not None or url.path not in ("", "/") or url.query or url.fragment):
            raise ValueError
        return {"server": f"socks5://{url.netloc}"}
    except ValueError:
        raise ValueError(message) from None


def guarded_live(route):
    helper = Path(__file__).with_name("avito_browser_guard.php")
    try:
        with Popen(["php", str(helper)], stdin=PIPE, stdout=PIPE, text=True) as guard:
            try:
                if guard.stdout.readline().strip() != "ready":
                    return 1

                def record(status, retry_after):
                    guard.stdin.write(json.dumps({"status": status, "retry_after": retry_after}) + "\n")
                    guard.stdin.flush()
                    if guard.stdout.readline().strip() != "saved":
                        raise RuntimeError("Ограничитель не подтвердил сохранение ответа.")

                proxy = gateway_proxy() if route == "gateway" else None
                result = live_test(proxy, record)
            finally:
                guard.stdin.close()
            return result if guard.wait() == 0 else 1
    except (OSError, ValueError, RuntimeError) as exc:
        print(f"Проверка остановлена. {exc}")
        return 1


def live_test(proxy, record):
    from playwright.sync_api import Error, TimeoutError, sync_playwright

    stage = "запуск Playwright"
    try:
        with sync_playwright() as pw:
            stage = "запуск Chromium"
            browser = pw.chromium.launch(proxy=proxy)
            try:
                stage = "создание вкладки"
                tab = browser.new_page()
                stage = "загрузка и проверка страницы"
                return observe_page(tab, record)
            finally:
                browser.close()
    except TimeoutError:
        print(f"Истекло время ожидания. Этап — {stage}.")
    except Error as exc:
        # Полный журнал Playwright может содержать URL с параметрами.
        operation = re.match(r"[A-Za-z]+\.[A-Za-z_]+(?=:)", str(exc))
        network = re.search(r"\bnet::ERR_[A-Z0-9_]+\b", str(exc))
        details = [m.group() for m in (operation, network) if m]
        reason = ", ".join(details) or type(exc).__name__
        print(f"Сбой на этапе «{stage}» ({reason}).")
    return 1


def local_test(status):
    from playwright.sync_api import sync_playwright

    calls = []

    class Handler(BaseHTTPRequestHandler):
        def log_message(self, *args):
            pass

        def do_GET(self):
            if self.path == "/":
                self.send_response(200)
                self.send_header("Content-Type", "text/html")
                self.end_headers()
                self.wfile.write(b'<script>fetch("/fixture/page/1")</script>')
                return
            pages = {"/fixture/page/1": 1, "/fixture/page/2": 2, "/fixture/page/3": 3}
            page = pages.get(self.path)
            if page is None:
                self.send_error(404)
                return
            calls.append(page)
            # Метка тестового набора создана стендом и не является секретом.
            if page > 1 and self.headers.get("X-Fixture-Set") != "sample":
                code = 400
            else:
                code = status if page == 2 else 200
            self.send_response(code)
            self.send_header("Content-Type", "application/json")
            self.end_headers()
            self.wfile.write(json.dumps({"set": "sample", "items": [page]}).encode())

    with ThreadingHTTPServer(("127.0.0.1", 0), Handler) as server:
        Thread(target=server.serve_forever, daemon=True).start()
        root = f"http://127.0.0.1:{server.server_port}"
        try:
            with sync_playwright() as pw:
                browser = pw.chromium.launch()
                tab = browser.new_page()
                with tab.expect_response(root + "/fixture/page/1", timeout=10000) as event:
                    tab.goto(root)
                first = event.value.json()
                browser.close()

            items = list(first["items"])
            opener = build_opener(ProxyHandler({}))
            opener.addheaders = [("X-Fixture-Set", first["set"])]
            for page in (2, 3):
                try:
                    with opener.open(f"{root}/fixture/page/{page}", timeout=5) as response:
                        items.extend(json.load(response)["items"])
                except HTTPError as exc:
                    if exc.code != status or exc.code not in (403, 429):
                        raise
                    print(f"HTTP {exc.code} на странице {page}, сбор остановлен.")
                    break
            expected_calls, expected_items = (([1, 2, 3], [1, 2, 3]) if status == 200
                                              else ([1, 2], [1]))
            if calls != expected_calls or items != expected_items:
                raise ValueError("Последовательность запросов или данные отличаются от ожидаемых.")
            print(f"Локальный стенд: страницы {calls}, получены ID {items}.")
            return 0
        finally:
            server.shutdown()


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    mode = parser.add_mutually_exclusive_group()
    mode.add_argument("--live", action="store_true", help="Однократно открыть публичную страницу вакансий в Chromium")
    mode.add_argument("--har", type=Path, help="Проверить локальный HAR без сетевых запросов")
    mode.add_argument("--status", type=int, choices=[200, 403, 429], default=200,
                      help="Ответ второй страницы локального стенда")
    parser.add_argument("--route", choices=("direct", "gateway"), help="Маршрут для --live (по умолчанию direct)")
    args = parser.parse_args()
    if args.route and not args.live:
        parser.error("--route применяется только вместе с --live")
    if args.live:
        result = guarded_live(args.route or "direct")
    elif args.har:
        try:
            result = inspect_har(args.har)
        except FileNotFoundError:
            parser.exit(2, f"Файл не найден: {args.har}. Укажите путь на компьютере, где запущен скрипт.\n")
        except OSError as exc:
            parser.exit(2, f"Не удалось открыть {args.har}: {exc.strerror}.\n")
        except (json.JSONDecodeError, UnicodeDecodeError):
            parser.exit(2, "Файл не содержит читаемый JSON. Экспортируйте HAR из вкладки Network.\n")
        except (KeyError, TypeError, ValueError):
            parser.exit(2, "Неверная структура HAR: проверьте массив log.entries и записи запросов.\n")
    else:
        result = local_test(args.status)
    raise SystemExit(result)
