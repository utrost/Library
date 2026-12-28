# Local PDF OCR

Install Python 3.10 or later, Tesseract, and the language packs for your scans. On Debian or Ubuntu use `sudo apt install tesseract-ocr tesseract-ocr-eng tesseract-ocr-deu`. From this repository run `uv tool install ./cli/pdf-ocr` (or install that directory with pip in a virtual environment).

```sh
pdf-ocr magazine.pdf
pdf-ocr --in-place magazine.pdf
pdf-ocr --proofread --in-place magazine.pdf
pdf-ocr "/path/to/Magazines"
pdf-ocr --proofread "/path/to/Magazines"
```

The first command creates a new sibling named `magazine.searchable.pdf`. Existing siblings are protected. In-place mode validates every page's geometry, visible rendering and text before atomically replacing the original and advances its modification time. Both engines skip signed, form-bearing and encrypted PDFs. Tesseract also skips rotated and oversized pages.

A folder argument recursively processes regular PDFs in place, including uppercase extensions. It ignores other files and symlinks. Files run one at a time. The selected engine checks pages without text and pages with a substantial scanned image whose only native words are marginal headers, footers or numbers. Positioned native words are kept. Interior body text counts as searchable, so pages with incomplete interior OCR can still be skipped. A blank or illustration may yield no words and be checked again on a later run. A run that finds no new words skips the write and makes no API requests.

Folder mode prints one JSON line per PDF with its path and status, followed by updated, skipped and failed counts. Unsupported documents are skipped. A damaged or unreadable file is reported as a failure and the run continues, then exits nonzero. If the provider rejects authentication or reports a quota limit, the remaining files use local OCR only.

## Table of contents and Library

```sh
pdf-ocr --contents magazine.pdf
pdf-ocr --catalogue-path "/Magazines/2025/April.pdf" "/mnt/ssd/Magazines/2025/April.pdf"
pdf-ocr --catalogue-path "/Magazines" "/mnt/ssd/Magazines"
```

`--contents` adds the detected entries to the normal OCR report. The CLI reads the first eight physical pages, including the cover, and reuses the native text or the same OCR pass. A printed list takes priority. Named outline entries can supply a fallback, with destinations labelled `PDF p.`. Original spelling, including OCR mistakes, is retained. Complex layouts can yield partial or empty lists.

`--catalogue-path` also fills a matching blank Library description and processes the local PDF in place. Supply the corresponding Nextcloud Files path, including the shelf mount name. For a folder, the CLI appends each PDF’s relative path. Set `LIBRARY_CONTAINER` and `LIBRARY_USER` in the private dotenv file on the Nextcloud Docker host. The account running the CLI needs access to that container. No model or API key is required for either feature.

The catalogue save uses Library’s metadata editor service. An existing description is preserved. If Files still has different bytes after OCR, let the file sync or refresh it and rerun the same command. A catalogue failure is reported separately from the PDF result and gives a nonzero exit status. Catalogue mode updates the description in Library only.

## Optional proofreading

```sh
install -d -m 700 ~/.config/pdf-ocr
install -m 600 cli/pdf-ocr/.env.example ~/.config/pdf-ocr/.env
```

Edit that private file locally, outside synced storage. Supply the key, model, base URL, intended key endpoint, prompt and OCR languages. Use `--env /private/path/.env` for another profile. The command sends only recognized nonempty page text when given `--proofread`. It posts system and user messages to `BASE_URL/chat/completions`. The user message carries physical page and line IDs. The response must have a JSON object in `choices[0].message.content`. Clear the optional reasoning-effort setting for endpoints without that field.

Four page requests can run at once. Set `OCR_CONCURRENCY=1` for sequential proofreading. Unalignable lines retain their Tesseract words. A refused, timed-out or malformed response uses local text. Explicit throttling can be retried twice. An ambiguous timeout is never replayed. Authentication and quota errors stop new requests.

The JSON report includes wall times, summed request time, accepted and fallback lines, changes, tokens and cost. Prices in the example are per million tokens, with cached input priced separately. Set your provider's prices and currency. Missing usage means the estimate covers only reported tokens. The API provider's invoice is authoritative.

For a Nextcloud SSD shelf see [Files and Library refresh](../../docs/pdf-ocr-workflow.md). Run the offline regression tests with `python -m unittest discover -s cli/pdf-ocr/tests -p contracts.py` in the installed environment. The extraction and text-layer routines are adapted from the Library Tesseract prototype under AGPL-3.0-or-later.

## Offline GPU recognition

Use `pdf-ocr --engine paddle issue.pdf` or `pdf-ocr --engine paddle /path/to/magazines`.
A folder loads the detector and recognizer once. Choose a default with `OCR_ENGINE` in
the private CLI profile or the environment. The command-line flag overrides both.
An unconfigured install uses Tesseract. Use `--engine tesseract` for CPU processing.

The tested Linux runtime uses Python 3.12, PaddlePaddle GPU 3.2.2 (CUDA 12.6),
PaddleOCR 3.3.2 and PaddleX 3.3.13. Install the matching PaddlePaddle GPU wheel
and CUDA runtime libraries for the host, then install `./cli/pdf-ocr[paddle]`.
Set `OCR_MODEL_DIR` to a local directory containing the unpacked
`PP-OCRv5_mobile_det` and `latin_PP-OCRv5_mobile_rec` model directories.
Make the CUDA libraries available to the loader before starting Python. Set
`OCR_FONT` to a Unicode font such as DejaVu Sans. This backend uses the Latin
recognizer for English and German. `OCR_LANGUAGES` selects Tesseract language packs.

Paddle renders at up to 300 dpi with a 3,200-pixel longest edge. Word positions
follow the detected line and the PDF page rotation. The output appends an invisible
text layer to a copy and validates visible rendering, metadata and original text.
The JSON report includes the engine, recognition time and a sampled word-placement
count. Missing models or an unavailable GPU stop the batch.

## Magazine publication worker

The scripts under `magazines/` run on the Nextcloud Docker host using the same
Python environment as the CLI. Configure `OCR_ENGINE`, `OCR_MODEL_DIR`, `OCR_FONT`,
`MAGAZINE_ROOT` (host shelf), `MAGAZINE_SCRATCH` (private staging and original
backups on the same filesystem), `MAGAZINE_STATE` (private SQLite and lock directory),
`MAGAZINE_MOUNT` (Nextcloud shelf path), `MAGAZINE_CONTAINER_ROOT` (container shelf
path), `LIBRARY_CONTAINER` and `LIBRARY_USER`. The two private directories must exist.

Run `magazine_queue.py discover` with that Python to inventory the shelf,
`magazine_queue.py status` for counts and throughput, and `work.py` to process
eligible documents. `magazine_queue.py recheck-geometry` queues only legacy size and
rotation holds when Paddle is selected. It does not start processing. The worker
rechecks the current source, preserves a checksum-verified original, checks
independent text extraction and PDF appearance, and validates the Nextcloud index
under the existing exclusive lock. Its sampled Paddle placement threshold is 95%.
Existing publication receipts and completed pilot issues are retained.
