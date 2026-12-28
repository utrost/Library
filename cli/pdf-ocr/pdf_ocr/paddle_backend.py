"""Offline Latin PP-OCRv5 recognition with bounded rendering and positioned words."""
from contextlib import redirect_stdout
from functools import lru_cache
import os
from pathlib import Path
import re
import sys
import unicodedata

import pymupdf as pdf

DETECTOR = "PP-OCRv5_mobile_det"
RECOGNIZER = "latin_PP-OCRv5_mobile_rec"


def engine_name(config):
    engine = config.get("OCR_ENGINE") or os.environ.get("OCR_ENGINE", "tesseract")
    if engine not in ("paddle", "tesseract"):
        raise ValueError(f"Unknown OCR engine: {engine}")
    return engine


class BackendUnavailable(RuntimeError):
    """Configuration or device failure affecting the whole batch."""


@lru_cache(maxsize=1)
def model(directory):
    root = Path(directory)
    if not directory or not all((root / name / "inference.yml").is_file() for name in (DETECTOR, RECOGNIZER)):
        raise BackendUnavailable("Set OCR_MODEL_DIR to the local Paddle detector and Latin recognizer directory")
    os.environ.setdefault("PADDLE_PDX_DISABLE_MODEL_SOURCE_CHECK", "True")
    try:
        with redirect_stdout(sys.stderr):
            import paddle
            from paddleocr import PaddleOCR
            paddle.set_device("gpu:0")
            if not paddle.to_tensor([1]).place.is_gpu_place():
                raise RuntimeError("CUDA device unavailable")
            return PaddleOCR(
                device="gpu:0", text_detection_model_name=DETECTOR, text_detection_model_dir=str(root / DETECTOR),
                text_recognition_model_name=RECOGNIZER, text_recognition_model_dir=str(root / RECOGNIZER),
                use_doc_orientation_classify=False, use_doc_unwarping=False, use_textline_orientation=False,
                text_det_limit_type="max", text_det_limit_side_len=2400,
                text_rec_score_thresh=0.5, text_recognition_batch_size=16,
            )
    except Exception as exc:
        raise BackendUnavailable(f"Could not initialize local PaddleOCR on GPU: {exc}") from exc


def render_matrix(page, dpi):
    scale = min(dpi / 72, 3200 / max(page.rect.width, page.rect.height))
    return pdf.Matrix(scale, scale)


def positioned_line(text, quad, font):
    """Divide the detected line at the advances of the same font used for insertion."""
    start, end, lower_end, lower_start = quad
    if min(abs(end - start), abs(lower_start - start)) < 0.01:
        return []
    width = font.text_length(text)
    if not width:
        return []
    line = []
    offset = 0
    for part in re.findall(r"\s+|\S+", text):
        advance = font.text_length(part)
        left, right = offset / width, (offset + advance) / width
        offset += advance
        if part.isspace() or not advance:
            continue
        a = start + (end - start) * left
        b = start + (end - start) * right
        d = lower_start + (lower_end - lower_start) * left
        c = lower_start + (lower_end - lower_start) * right
        box = pdf.Quad(a, b, d, c).rect
        line.append((part, box.x0, box.y0, box.width, box.height, (a, b, d)))
    return line


def recognize(page, config, font):
    engine = model(config.get("OCR_MODEL_DIR") or os.environ.get("OCR_MODEL_DIR", ""))
    import numpy as np
    matrix = render_matrix(page, 300)
    pix = page.get_pixmap(matrix=matrix, colorspace=pdf.csRGB, annots=False, alpha=False)
    rgb = np.frombuffer(pix.samples_mv, dtype=np.uint8).reshape(pix.height, pix.width, 3)
    try:
        with redirect_stdout(sys.stderr):
            result = engine.predict(rgb[:, :, ::-1].copy())[0]
    except (MemoryError, RuntimeError) as exc:
        raise BackendUnavailable(f"Paddle inference stopped: {exc}") from exc
    lines = []
    for text, quad in zip(result["rec_texts"], result["rec_polys"], strict=True):
        points = [pdf.Point((float(x) + pix.x) / matrix.a, (float(y) + pix.y) / matrix.d)
                  * page.derotation_matrix for x, y in quad]
        line = positioned_line(text, points, font)
        if line:
            lines.append(line)
    return lines


def tokens(text):
    return re.findall(r"[^\W_]+", unicodedata.normalize("NFKC", text).casefold())


def placement_sample(lines, extracted):
    """Count sampled tokens found within the corresponding detected line, as in the pilot."""
    matched = sampled = 0
    for line in lines[::max(1, len(lines) // 10)]:
        area = pdf.Rect()
        for word in line:
            _, x, y, w, h = word[:5]
            area |= pdf.Rect(x, y, x + w, y + h)
        area += (-2, -2, 2, 2)
        found = {token for w in extracted if area.contains(pdf.Point((w[0]+w[2])/2, (w[1]+w[3])/2))
                 for token in tokens(w[4])}
        wanted = [token for word in line for token in tokens(word[0])]
        sampled += len(wanted)
        matched += sum(token in found for token in wanted)
    return matched, sampled
