"""Разовая проверка страницы в Chromium, локальный стенд или анализ HAR."""
import argparse
import json
import os
import re
from email.utils import parsedate_to_datetime
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from tempfile import NamedTemporaryFile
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


def retry_hint(value):
    if not value:
        return "отсутствует"
    if re.fullmatch(r"[0-9]{1,12}", value):
        return f"{value} с"
    try:
        return parsedate_to_datetime(value).isoformat()
    except (ValueError, TypeError, OverflowError):
        return "не удалось разобрать"


CAPTCHA_SELECTOR = 'iframe[src*="captcha" i], [data-marker*="captcha" i]'


def report_denial(tab):
    from playwright.sync_api import Error

    # Во время диагностики блокируем последующие загрузки страницы.
    tab.route("**/*", lambda route: route.abort())
    # Печатаем только известные фразы, чтобы URL и данные страницы не попали в журнал.
    phrases = re.compile(
        r"страница не загрузилась из-за проблем с IP|с него ид[её]т очень много запросов|"
        r"доступ (?:временно )?ограничен|слишком много запросов|попробуйте позже|"
        r"подтвердите,? что вы не робот|проверка безопасности|captcha|too many requests|access denied",
        re.I,
    )
    try:
        tab.wait_for_load_state("domcontentloaded", timeout=1500)
    except Error:
        pass
    try:
        title = phrases.search(tab.title())
        body = " ".join(tab.locator("body").inner_text(timeout=800).split())
        messages = dict.fromkeys(phrases.findall(body))
        captcha = tab.locator(CAPTCHA_SELECTOR).count()
        print("Заголовок страницы —", title.group() if title else "нет известной фразы")
        print("Текст страницы —", ". ".join(messages) or "нет известной фразы")
        print("Элементы CAPTCHA —", "обнаружены" if captcha else "не обнаружены")
    except Error:
        print("Не удалось прочитать страницу отказа.")
    try:
        image = tab.screenshot(timeout=2500)
        folder = Path(__file__).resolve().parents[1] / "storage/app/private/avito"
        folder.mkdir(parents=True, exist_ok=True, mode=0o700)
        with NamedTemporaryFile(dir=folder, prefix="denial-", suffix=".png", delete=False) as output:
            output.write(image)
        print("Снимок страницы сохранён в", output.name)
    except (Error, OSError):
        print("Не удалось сохранить снимок страницы отказа.")
    return 1


def observe_page(tab):
    from time import monotonic

    list_status = []
    denied = False

    def observe(response):
        nonlocal denied
        url = urlsplit(response.url)
        is_list = url.hostname == "app.avito.ru" and url.path == "/api/11/items"
        if is_list:
            list_status.append(response.status)
            print(f"Список /api/11/items: HTTP {response.status}")
        if (url.hostname == "avito.ru" or (url.hostname or "").endswith(".avito.ru")) and response.status in (403, 429):
            is_main = response.request.is_navigation_request() and response.request.frame == tab.main_frame
            if not is_list and not is_main:
                return
            denied = True
            retry_after = response.headers.get("retry-after")
            source = "список вакансий" if is_list else "основная страница"
            print(f"Отказ HTTP {response.status} ({source}). Retry-After — {retry_hint(retry_after)}.")

    tab.on("response", observe)
    page = tab.goto("https://www.avito.ru/rossiya/vakansii", wait_until="commit", timeout=20000)
    if page is None:
        print("Основная страница не вернула HTTP-ответ.")
        return 1
    print(f"Страница вакансий: HTTP {page.status}")
    if denied:
        return report_denial(tab)
    if not page.ok and page.status != 439:
        return 1

    cards = tab.locator('[data-marker="item"]')
    pending = tab.get_by_text(re.compile(r"нужна небольшая проверка браузера|доступ ограничен:?\s*проверка безопасности", re.I))
    challenge = tab.get_by_text(
        re.compile(r"подтвердите,? что вы не робот|доступ ограничен|пройдите проверку безопасности", re.I)
    )
    deadline = monotonic() + 8
    checked = False
    while monotonic() < deadline:
        if denied:
            return report_denial(tab)
        if pending.first.is_visible():
            if not checked:
                print("Страница выполняет проверку браузера, ожидаем завершения.")
                checked = True
                deadline = monotonic() + 20
        elif challenge.first.is_visible() or tab.locator(CAPTCHA_SELECTOR).first.is_visible():
            print("Страница запросила проверку доступа.")
            return report_denial(tab)
        if list_status and cards.count():
            break
        tab.wait_for_timeout(250)
    if denied:
        return report_denial(tab)
    count = cards.count()
    if not list_status:
        print("Запрос /api/11/items за время наблюдения не обнаружен.")
    print(f"Элементов карточек в DOM: {count}")
    return 0 if count or any(200 <= status < 300 for status in list_status) else 1


def gateway_proxy():
    entries = re.split(r"[,\n]", os.getenv("SCRAPER_PROXY_URLS", ""))
    first = next((entry.strip() for entry in entries if entry.strip()), "")
    gateway = os.getenv("AVITO_GATEWAY_URL", "").strip() or first
    message = "Нужен HTTP- или SOCKS5-шлюз без авторизации в AVITO_GATEWAY_URL или первой записи SCRAPER_PROXY_URLS."
    try:
        url = urlsplit(gateway)
        if (url.scheme not in ("http", "socks5", "socks5h") or not url.hostname or not url.port or url.username is not None
                or url.password is not None or url.path not in ("", "/") or url.query or url.fragment):
            raise ValueError
        scheme = "http" if url.scheme == "http" else "socks5"
        return {"server": f"{scheme}://{url.netloc}"}
    except ValueError:
        raise ValueError(message) from None


def live_test(route, headful=False):
    from playwright.sync_api import Error, TimeoutError, sync_playwright

    try:
        proxy = gateway_proxy() if route == "gateway" else None
    except ValueError as exc:
        print(f"Проверка остановлена. {exc}")
        return 1

    print(f"Маршрут — {route}.", flush=True)
    stage = "запуск Playwright"
    try:
        with sync_playwright() as pw:
            stage = "запуск Chromium"
            browser = pw.chromium.launch(proxy=proxy, headless=not headful)
            try:
                stage = "создание вкладки"
                tab = browser.new_page()
                stage = "загрузка и проверка страницы"
                return observe_page(tab)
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
    parser.add_argument("--headful", action="store_true", help="Запустить Chromium с видимым окном для --live")
    args = parser.parse_args()
    if args.route and not args.live:
        parser.error("--route применяется только вместе с --live")
    if args.headful and not args.live:
        parser.error("--headful применяется только вместе с --live")
    if args.live:
        result = live_test(args.route or "direct", args.headful)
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
