"""Read raw contents entries from positioned words, keeping print and PDF numbering distinct."""
import re
from collections import Counter

import pymupdf as pdf

HEADING = re.compile(r"^(?:(?:table of )?contents|in this issue|inhalt(?:sverzeichnis)?|sommaire)(?:\s*[(]?(?:continued|fortsetzung)[)]?)?(?:\s+\d+)?$", re.I)
PAGE = re.compile(r"^[0-9]{1,4}(?:[–-][0-9]{1,4})?$")
LEADERS = re.compile(r"(?:[.…·_]\s*){2,}")
ILLUSTRATIONS = re.compile(r"^(?:with\s+)?\d+\s+(?:(?:natural|color|colour)\s+)*(?:illustrations?|photographs?)\b", re.I)


def rows(words):
    """Group by vertical centers independently of PDF extraction/column order."""
    result = []
    center = height = 0
    for word in sorted(words, key=lambda w: (w[1] + w[3]) / 2):
        cy = (word[1] + word[3]) / 2
        h = word[3] - word[1]
        if not result or cy - center > max(2, min(h, height) * .46):
            result.append([])
            center, height = cy, h
        result[-1].append(word)
    return [sorted(row, key=lambda w: w[0]) for row in result]


def label(words):
    return " ".join(w[4] for w in words).strip()


def numbered(words):
    candidates = []
    for row in rows(words):
        if PAGE.fullmatch(row[-1][4]):
            page, title, edge, side = row[-1][4], label(row[:-1]), row[-1][2], "right"
        elif PAGE.fullmatch(row[0][4]):
            page, title, edge, side = row[0][4], label(row[1:]), row[0][0], "left"
        else:
            # PDF producers sometimes join a title, leaders and number in one text span.
            match = re.fullmatch(r"(.+?)[.…·_]{2,}\s*(\d{1,4})", label(row))
            if not match:
                continue
            title, page = match.groups()
            edge, side = row[-1][2], "right"
        if any(b[0] - a[2] > 28 for a, b in zip(row[1:-1], row[2:-1])):
            continue
        title = LEADERS.sub(" ", title).strip(" .·_")
        if len(re.findall(r"[^\W\d_]", title)) >= 3 and len(title) <= 160:
            candidates.append((title, page, edge, side))
    # A stable column of page references distinguishes contents from incidental numbers.
    entries = [(t, p) for t, p, x, side in candidates
               if sum(other == side and abs(x - xx) <= 12 for _, _, xx, other in candidates) >= 3]
    return entries if len({p for _, p in entries}) >= 2 else []


def native_prefixes(page, top):
    """Keep the PDF producer's line boundaries across neighbouring columns."""
    lines = []
    for block in page.get_text("dict", flags=0)["blocks"]:
        for line in block.get("lines", []):
            spans = [s for s in line["spans"] if s["text"].strip()]
            box = pdf.Rect(line["bbox"]) * page.rotation_matrix
            if spans and box.y0 >= top:
                if page.rotation:
                    spans = [{**s, "bbox": pdf.Rect(s["bbox"]) * page.rotation_matrix} for s in spans]
                lines.append((tuple(box), spans, "".join(s["text"] for s in line["spans"]).strip()))
    columns = []
    for box, spans, title in sorted(lines, key=lambda line: line[0]):
        match = re.fullmatch(r"(\d{1,4})\s+(\S.*)", title)
        if box[1] > .94 * page.rect.height or not match or not re.search(r"[^\W\d_]{3}", match[2]):
            continue
        page_no, title = match.groups()
        # A scan can contain a whole physical row as one line across two columns.
        if any(b["bbox"][0] - a["bbox"][2] > 28 for a, b in zip(spans, spans[1:])):
            continue
        column = next((items for items in columns if abs(items[0][0] - box[0]) <= 8), None)
        if column is None:
            column = []
            columns.append(column)
        indent = next((s["bbox"][0] for s in spans if not s["text"].strip().isdigit()), box[0])
        last = spans[-1]
        bottom = box[3]
        for other, following, extra in sorted(lines, key=lambda l: l[0][1]):
            if abs(other[0] - indent) > 3 or other[1] < bottom - 2:
                continue
            if (other[1] > bottom + 3 or following[0]["font"] != last["font"]
                    or abs(following[0]["size"] - last["size"]) > 1 or re.match(r"\d+\s", extra)):
                break
            title += " " + extra
            bottom = other[3]
        column.append((box[0], box[1], title, page_no))
    entries = [(title, ref) for col in columns if len(col) >= 2
               for _, _, title, ref in sorted(col, key=lambda row: row[1])]
    return entries if len(entries) >= 3 else []


def separate_references(words):
    """Recognize a separate page-number column between article titles and a sidebar."""
    numbers = [w for w in words if PAGE.fullmatch(w[4])]
    for anchor in numbers:
        group = sorted([w for w in numbers if abs(w[0] - anchor[0]) <= 3], key=lambda w: w[1])
        if len(group) < 3 or len({w[4] for w in group}) != len(group):
            continue
        centers = [(w[1] + w[3]) / 2 for w in group]
        distances = [b-a for a, b in zip(centers, centers[1:])]
        if min(distances) < 12 or max(distances) > 1.6 * min(distances):
            continue
        entries = []
        for i, ref in enumerate(group):
            gap = min(distances)
            left = [w for w in words if w[2] <= ref[0]-5 and
                    centers[i]-gap*.5 < (w[1]+w[3])/2 < centers[i]+gap*.5]
            parts = rows(left)
            if not 1 <= len(parts) <= 2 or any(abs(row[0][0]-parts[0][0][0]) > 8 for row in parts):
                break
            title = " ".join(label(row) for row in parts)
            if not re.search(r"[^\W\d_]{3}", title):
                break
            entries.append((title, ref[4]))
        if len(entries) == len(group):
            return entries
    return []



def printed(page, words):
    lines = rows(words)
    head = next((row for row in lines if HEADING.fullmatch(label(row).strip(" .:-–—"))
                 or (len(row) == 2 and HEADING.fullmatch(row[0][4].strip(" .:-–—"))
                     and len(row[1][4]) == 1)), None)
    if head is None:
        if page.number != 0:
            return []
        # Some historic issues print an article list on the cover without a contents heading.
        if sum(bool(ILLUSTRATIONS.match(label(row))) for row in lines) < 3:
            return []
    if head is not None:
        top = min(w[1] for w in head)
        words = [w for w in words if w[1] > top + 2]
    if not words:
        return []
    if head is not None:
        native = native_prefixes(page, top + 2)
        if native:
            return native
    # Try a real gap between two independently numbered columns before combining rows.
    width = page.rect.width
    for fraction in (.50, .46, .54, .42, .58):
        cut = width * fraction
        if sum(w[0] < cut < w[2] for w in words) > 1:
            continue
        left = numbered([w for w in words if w[2] <= cut])
        right = numbered([w for w in words if w[0] >= cut])
        if left and right:
            return left + right
    separate = separate_references(words)
    if separate:
        return separate
    entries = numbered(words)
    if entries:
        return entries
    if page.number == 0:
        lines = rows(words)
        titles = [(label(lines[i-1]), "") for i, row in enumerate(lines) if i and ILLUSTRATIONS.match(label(row))]
        if len(titles) >= 3:
            return titles
    if head is not None:
        # A compact, consistently indented contents list may omit all references.
        listing = [row for row in rows(words) if label(row) and not PAGE.fullmatch(label(row))]
        if (len(listing) >= 3
                and all(abs(row[0][0] - listing[0][0][0]) <= 4 for row in listing)
                and all(2 <= len(row) <= 12 and not re.search(
                    r"[!?]|https?://|www\.|\b(?:subscribe|advertisement|anzeige|impressum)\b",
                    label(row), re.I) for row in listing)):
            return [(label(row), "") for row in listing]
    return []


def bookmark_entries(doc):
    labels = [(name.strip(), p) for _, name, p in doc.get_toc() if 1 <= p <= len(doc)]
    # Repeated image/scan labels are common even in image-only PDFs.
    stems = Counter(re.sub(r"\d+", "#", name.casefold()) for name, _ in labels)
    result = []
    for name, page in labels:
        if (not re.search(r"[^\W\d_]{3}", name) or re.search(r"\.(?:indd|jpe?g|png|pdf|tiff?)$", name, re.I)
                or re.fullmatch(r"(?:page|seite|scan|img|chapter|kapitel|bookmark)[\s_\-.]*\d+", name, re.I)
                or re.match(r"^(?:C\d\s+)?(?:front |back )?cover\b", name, re.I)
                or HEADING.fullmatch(name) or stems[re.sub(r"\d+", "#", name.casefold())] >= 3):
            continue
        result.append((name, f"PDF p. {page}"))
    return result if len(set(result)) >= 3 else []


def extract(doc, layout):
    entries = []
    source_pages = []
    for i in range(min(len(doc), 8)):
        page = doc[i]
        words = list(page.get_text("words"))
        for line in layout[i] if layout else ():
            for word in line:
                token, x, y, w, h = word[:5]
                words.append((x, y, x+w, y+h, token))
        if page.rotation:
            words = [(*(pdf.Rect(w[:4]) * page.rotation_matrix), w[4]) for w in words]
        found = printed(page, words)
        if found:
            entries.extend(found)
            source_pages.append(i + 1)
    method = "printed"
    if not entries:
        entries = bookmark_entries(doc)
        method = "bookmarks"
    text = "\n".join(f"{title} — {page}" if page else title for title, page in dict.fromkeys(entries))
    return {"method": method if text else "none", "pages": source_pages, "description": text}
