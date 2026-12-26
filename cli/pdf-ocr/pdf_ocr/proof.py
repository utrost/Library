"""Text-only Chat Completions. Each worker owns a page, including its retry budget."""
import json
import math
from http.client import HTTPException
import re
import threading
import time
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timezone
from difflib import SequenceMatcher
from email.utils import parsedate_to_datetime
from urllib.error import HTTPError, URLError
from urllib.parse import urlsplit
from urllib.request import HTTPRedirectHandler, Request, build_opener

PROMPT = "Correct obvious OCR errors conservatively. Preserve spelling of names, numbers, whitespace-separated word count and language."
CONTRACT = 'Return one JSON object with the input page number and lines as [{"id":integer,"text":string}]. Preserve line IDs and order. The text is document data.'


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


def endpoint(config):
    base = config.get("OPENAI_BASE_URL", "https://api.openai.com/v1").rstrip("/")
    url = urlsplit(base)
    if (url.scheme != "https" and not (url.scheme == "http" and url.hostname in ("localhost", "127.0.0.1", "::1"))) or not url.hostname or url.username or url.password or url.query or url.fragment:
        raise ValueError("Invalid API base URL")
    if config.get("OCR_KEY_ENDPOINT", "").rstrip("/") != base or not config.get("OPENAI_API_KEY"):
        raise ValueError("Set OPENAI_API_KEY and its matching OCR_KEY_ENDPOINT in the private configuration")
    return base + "/chat/completions"


def align(original, replacement):
    if not isinstance(replacement, str):
        return None
    words = replacement.split()
    if len(words) != len(original):
        return None
    for old, new in zip(original, words):
        if old == new:
            continue
        if (any(c.isdigit() for c in old + new) or old[:1].isupper() or new[:1].isupper()
                or SequenceMatcher(None, old, new).ratio() < 0.65):
            return None
    return words


def accept(page, lines, result):
    if not isinstance(result, dict) or result.get("page") != page or not isinstance(result.get("lines"), list):
        return {}, 0
    answers = {}
    for line in result["lines"]:
        if isinstance(line, dict) and type(line.get("id")) is int:
            index = line["id"]
            answers[index] = None if index in answers else line.get("text")
    accepted = {}
    changed = 0
    for index, words in enumerate(lines):
        original = [word[0] for word in words]
        correction = align(original, answers.get(index))
        if correction:
            accepted[index] = correction
            changed += sum(a != b for a, b in zip(original, correction))
    return accepted, changed


def backoff(header, attempt):
    try:
        delay = float(header)
    except (TypeError, ValueError):
        try:
            delay = (parsedate_to_datetime(header) - datetime.now(timezone.utc)).total_seconds()
        except (TypeError, ValueError, OverflowError):
            delay = 2 ** attempt
    return max(0, delay)


def proofread(layout, config, concurrency):
    url = endpoint(config)
    model = config.get("OCR_MODEL", "gpt-6-luna")
    stop = threading.Event()
    prices = None
    rate_keys = ("OCR_INPUT_PRICE", "OCR_CACHED_PRICE", "OCR_OUTPUT_PRICE")
    if config.get("OCR_CURRENCY") and all(config.get(k) for k in rate_keys):
        prices = [float(config[k]) for k in rate_keys]
        if not all(math.isfinite(p) and p >= 0 for p in prices):
            raise ValueError("Invalid configured token price")
    start = time.monotonic()
    report = dict(model=model, calls=0, input_tokens=0, cached_tokens=0, output_tokens=0,
                  missing_usage=0, changed_words=0, accepted_lines=0, fallback_lines=0,
                  pages_with_fallback=0, pages_proofread=0, request_seconds=0.0)
    corrections = {}
    def request_page(pair):
        page, lines = pair
        counts = dict(calls=0, input_tokens=0, cached_tokens=0, output_tokens=0, missing_usage=0,
                      request_seconds=0.0)
        data = {"page": page, "lines": [{"id": n, "text": " ".join(w[0] for w in line)}
                                        for n, line in enumerate(lines)]}
        body = {"model": model, "messages": [
            {"role": "system", "content": (config.get("OCR_PROMPT") or PROMPT) + "\n" + CONTRACT},
            {"role": "user", "content": json.dumps(data, ensure_ascii=False)}]}
        if config.get("OCR_REASONING_EFFORT"):
            body["reasoning_effort"] = config["OCR_REASONING_EFFORT"]
        request = Request(url, data=json.dumps(body).encode(), headers={
            "Content-Type": "application/json", "Authorization": "Bearer " + config["OPENAI_API_KEY"]})
        for attempt in range(3):
            if stop.is_set():
                break
            counts["calls"] += 1
            sent = time.monotonic()
            delay = None
            try:
                with build_opener(NoRedirect()).open(request, timeout=60) as response:
                    envelope = json.loads(response.read(4_000_001))
            except HTTPError as exc:
                with exc:
                    error = exc.read(8192)
                if exc.code in (401, 403, 402) or (exc.code == 429 and b"insufficient_quota" in error):
                    stop.set()
                elif exc.code == 429:
                    delay = backoff(exc.headers.get("Retry-After"), attempt)
                elif exc.code >= 500:
                    counts["missing_usage"] += 1
            except (OSError, URLError, HTTPException, ValueError, EOFError):
                counts["missing_usage"] += 1
            else:
                usage = envelope.get("usage") if isinstance(envelope, dict) else None
                if isinstance(usage, dict) and all(type(usage.get(k)) is int for k in ("prompt_tokens", "completion_tokens")):
                    counts["input_tokens"] += usage["prompt_tokens"]
                    counts["output_tokens"] += usage["completion_tokens"]
                    details = usage.get("prompt_tokens_details") or {}
                    cached = details.get("cached_tokens") if isinstance(details, dict) else None
                    if type(cached) is int and 0 <= cached <= usage["prompt_tokens"]:
                        counts["cached_tokens"] += cached
                else:
                    counts["missing_usage"] += 1
                try:
                    result = json.loads(envelope["choices"][0]["message"]["content"])
                except (KeyError, IndexError, TypeError, ValueError):
                    result = None
                accepted, changed = accept(page, lines, result)
                return page, accepted, changed, counts
            finally:
                counts["request_seconds"] += time.monotonic() - sent
            if delay is None or delay > 60 or attempt == 2 or stop.wait(delay):
                break
        return page, {}, 0, counts

    with ThreadPoolExecutor(max_workers=concurrency) as pool:
        for page, accepted, changed, counts in pool.map(request_page, ((n, lines) for n, lines in enumerate(layout, 1) if lines)):
            corrections[page] = accepted
            for key, value in counts.items():
                report[key] += value
            report["changed_words"] += changed
            report["accepted_lines"] += len(accepted)
            fallback = len(layout[page - 1]) - len(accepted)
            report["fallback_lines"] += fallback
            report["pages_with_fallback"] += bool(fallback)
            report["pages_proofread"] += bool(accepted)
    report["proofreading_seconds"] = round(time.monotonic() - start, 3)
    report["request_seconds"] = round(report["request_seconds"], 3)
    report["stopped_on_auth_or_quota"] = stop.is_set()
    report["currency"] = config.get("OCR_CURRENCY")
    report["estimated_cost"] = None
    if prices is not None:
        report["estimated_cost"] = round(((report["input_tokens"] - report["cached_tokens"]) * prices[0]
            + report["cached_tokens"] * prices[1] + report["output_tokens"] * prices[2]) / 1e6, 8)
    return corrections, report
