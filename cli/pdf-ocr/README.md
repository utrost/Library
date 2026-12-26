# Local PDF OCR

Install Python 3.10 or later, Tesseract, and the language packs for your scans. On Debian or Ubuntu use `sudo apt install tesseract-ocr tesseract-ocr-eng tesseract-ocr-deu`. From this repository run `uv tool install ./cli/pdf-ocr` (or install that directory with pip in a virtual environment).

```sh
pdf-ocr magazine.pdf
pdf-ocr --in-place magazine.pdf
pdf-ocr --proofread --in-place magazine.pdf
```

The first command creates a new sibling named `magazine.searchable.pdf`. Existing siblings are protected. In-place mode validates every page's geometry, visible rendering and text before atomically replacing the original and advances its modification time. Signed, form-bearing, encrypted, rotated and already searchable or mixed PDFs are skipped with an explanation. Sparse or blank pages keep their artwork. If no words are recognized the source remains intact.

## Optional proofreading

```sh
install -d -m 700 ~/.config/pdf-ocr
install -m 600 cli/pdf-ocr/.env.example ~/.config/pdf-ocr/.env
```

Edit that private file locally, outside synced storage. Supply the key, model, base URL, intended key endpoint, prompt and OCR languages. Use `--env /private/path/.env` for another profile. The command sends only recognized nonempty page text when given `--proofread`. It posts system and user messages to `BASE_URL/chat/completions`. The user message carries physical page and line IDs. The response must have a JSON object in `choices[0].message.content`. Clear the optional reasoning-effort setting for endpoints without that field.

Four page requests can run at once. Set `OCR_CONCURRENCY=1` for sequential proofreading. Unalignable lines retain their Tesseract words. A refused, timed-out or malformed response uses local text. Explicit throttling can be retried twice. An ambiguous timeout is never replayed. Authentication and quota errors stop new requests.

The JSON report includes wall times, summed request time, accepted and fallback lines, changes, tokens and cost. Prices in the example are per million tokens, with cached input priced separately. Set your provider's prices and currency. Missing usage means the estimate covers only reported tokens. The API provider's invoice is authoritative.

For a Nextcloud SSD shelf see [Files and Library refresh](../../docs/pdf-ocr-workflow.md). Run the offline regression tests with `python -m unittest discover -s cli/pdf-ocr/tests -p contracts.py` in the installed environment. The extraction and text-layer routines are adapted from the Library Tesseract prototype under AGPL-3.0-or-later.
