from pathlib import Path
import fcntl, hashlib, json, os, sqlite3, stat, subprocess, sys
import pymupdf as pdf
from pdf_ocr.cli import check, UnsupportedPdf

from pdf_ocr.paddle_backend import engine_name

ROOT = Path(os.environ["MAGAZINE_ROOT"]).resolve()
WORK = Path(os.environ.get("MAGAZINE_STATE", Path.home() / ".local/share/pdf-ocr/magazine-text"))
SSD = Path(os.environ.get("MAGAZINE_SCRATCH", ROOT.parent / "prep/magazine-text-ocr"))
GEOMETRY_HOLDS = ("Rotated PDFs are unsupported", "Page exceeds the raster size limit")


def recheck_geometry(con):
    if engine_name({}) != "paddle":
        return 0
    return con.execute(
        "UPDATE jobs SET state='queued',detail='Pending Paddle geometry recheck',retry_at=0,tries=0 WHERE state='held' AND detail IN (?,?)",
        GEOMETRY_HOLDS,
    ).rowcount


def db():
    con = sqlite3.connect(WORK / "queue.sqlite", timeout=30, isolation_level=None)
    con.row_factory = sqlite3.Row
    con.execute("PRAGMA journal_mode=WAL")
    con.execute(
        "CREATE TABLE IF NOT EXISTS paddle_pilot_outputs(rel TEXT,sha256 TEXT,seconds REAL,PRIMARY KEY(rel,sha256))"
    )
    con.execute(
        'CREATE TABLE IF NOT EXISTS jobs(rel TEXT PRIMARY KEY,stamp TEXT NOT NULL,state TEXT NOT NULL,pages INTEGER DEFAULT 0,detail TEXT DEFAULT "",backup TEXT,before TEXT,after TEXT,recognized INTEGER DEFAULT 0,seconds REAL DEFAULT 0,tries INTEGER DEFAULT 0,retry_at INTEGER DEFAULT 0,size INTEGER NOT NULL)'
    )
    con.execute(
        "CREATE TABLE IF NOT EXISTS receipts(rel TEXT,original_sha256 TEXT,searchable_sha256 TEXT,backup TEXT,pages INTEGER,recognized INTEGER,seconds REAL,completed INTEGER,PRIMARY KEY(rel,searchable_sha256))"
    )
    return con


def stamp(p):
    st = p.lstat()
    if not stat.S_ISREG(st.st_mode) or p.resolve() != p:
        raise ValueError("not a regular file at its indexed path")
    return ":".join(str(v) for v in (st.st_dev, st.st_ino, st.st_size, st.st_mtime_ns, st.st_ctime_ns))


def digest(p):
    with p.open("rb") as f:
        value = hashlib.sha256()
        for chunk in iter(lambda: f.read(1024 * 1024), b""):
            value.update(chunk)
        return value.hexdigest()


def check_one(p):
    with pdf.open(p) as d:
        n = len(d)
        if not d.is_pdf or not n:
            return ["held", n, "not a readable PDF"]
        if d.needs_pass or d.is_encrypted:
            return ["held", n, "encrypted PDF"]
        for page in d:
            if page.get_text("words"):
                return ["has_text", n, "existing text on page " + str(page.number + 1)]
        if d.metadata.get("encryption") or not (d.permissions & pdf.PDF_PERM_MODIFY):
            return ["held", n, "encrypted or modification restricted"]
        if d.is_repaired:
            return ["held", n, "damaged cross-reference table"]
        if d.get_sigflags() > 0 or any(
            d.xref_get_key(d.pdf_catalog(), k)[0] != "null" for k in ("DSS", "Perms")
        ):
            return ["held", n, "signed or restricted PDF"]
        try:
            check(d, engine_name({}))
        except UnsupportedPdf as e:
            return ["held", n, str(e)]
        return ["queued", n, "no words on any page"]


def discover(con):
    if not ROOT.is_dir() or ROOT.stat().st_dev != SSD.stat().st_dev:
        raise RuntimeError("Magazine SSD unavailable")
    seen = set()
    rows = []
    for base, dirs, files in os.walk(ROOT):
        dirs[:] = [
            v
            for v in dirs
            if not v.startswith(".")
            and not v.casefold().startswith("ocr verification")
            and not (Path(base) / v).is_symlink()
        ]
        for name in files:
            if name.startswith(".") or Path(name).suffix.casefold() != ".pdf":
                continue
            p = Path(base) / name
            try:
                s = stamp(p)
                size = p.stat().st_size
            except (ValueError, OSError):
                continue
            rel = str(p.relative_to(ROOT))
            seen.add(rel)
            rows.append((rel, s, size))
    with con:
        con.execute("BEGIN IMMEDIATE")
        con.executemany(
            """INSERT INTO jobs(rel,stamp,size,state) VALUES(?,?,?,'unexamined') ON CONFLICT(rel) DO UPDATE SET stamp=excluded.stamp,size=excluded.size,state='unexamined',detail='',tries=0,retry_at=0 WHERE (jobs.stamp!=excluded.stamp OR jobs.state='missing') AND jobs.state NOT IN ('running','publishing','indexing')""",
            rows,
        )
        for item in con.execute(
            "SELECT rel FROM jobs WHERE state NOT IN ('running','publishing','indexing','missing')"
        ).fetchall():
            if item[0] not in seen:
                con.execute("UPDATE jobs SET state='missing' WHERE rel=?", item)
    while True:
        r = con.execute("SELECT * FROM jobs WHERE state='unexamined' ORDER BY size,rel LIMIT 1").fetchone()
        if not r:
            break
        p = ROOT / r["rel"]
        try:
            result = subprocess.run(
                [sys.executable, __file__, "check-one", str(p)], capture_output=True, timeout=240
            )
            if result.returncode:
                raise ValueError(
                    (
                        result.stderr.decode(errors="replace")[-350:]
                        or "reader exited " + str(result.returncode)
                    )
                )
            state, pages, msg = json.loads(result.stdout)
            if stamp(p) != r["stamp"]:
                continue_changed(con, r, p)
                continue
        except Exception as e:
            state, pages, msg = "held", 0, str(e)[:350]
        con.execute(
            "UPDATE jobs SET state=?,pages=?,detail=? WHERE rel=? AND state='unexamined' AND stamp=?",
            (state, pages, msg, r["rel"], r["stamp"]),
        )


def continue_changed(con, r, p):
    try:
        s = stamp(p)
    except (FileNotFoundError, ValueError):
        con.execute("UPDATE jobs SET state='missing' WHERE rel=?", (r["rel"],))
        return
    con.execute(
        "UPDATE jobs SET state='unexamined',stamp=?,size=?,tries=0,detail='source changed' WHERE rel=?",
        (s, p.stat().st_size, r["rel"]),
    )


def status(con):
    counts = dict(con.execute("SELECT state,count(*) FROM jobs GROUP BY state"))
    labels = {
        "unexamined": "Awaiting text-layer check",
        "has_text": "Already has text",
        "queued": "Queued for OCR",
        "running": "Recognizing",
        "publishing": "Awaiting publication",
        "indexing": "Awaiting index verification",
        "done": "Published and verified",
        "held": "Held for review",
        "no_words": "No words recognized",
        "missing": "Source missing",
    }
    print("Magazine PDFs tracked:", sum(counts.values()))
    for key, title in labels.items():
        if counts.get(key):
            print(f"  {title}: {counts[key]:,}")
    for r in con.execute(
        "SELECT rel,state,pages,detail FROM jobs WHERE state IN ('running','publishing','indexing')"
    ):
        print(f"{labels[r['state']]}: {r['rel']} ({r['pages']} pages). {r['detail']}")
    match = "EXISTS(SELECT 1 FROM paddle_pilot_outputs p WHERE p.rel=r.rel AND p.sha256=r.searchable_sha256)"
    remaining = con.execute(
        "SELECT coalesce(sum(pages),0) FROM jobs WHERE state IN ('queued','running')"
    ).fetchone()[0]
    for engine, condition in (("paddle", match), ("tesseract", "NOT " + match)):
        total, pages, seconds, words = con.execute(
            "SELECT count(*),sum(r.pages),sum(r.seconds),sum(r.recognized) FROM receipts r WHERE " + condition
        ).fetchone()
        if total:
            print(
                f"{engine}: {total:,} published PDFs, {words:,} searchable pages, {seconds / 60:.1f} processing minutes."
            )
            if engine == engine_name({}) and pages and seconds and remaining:
                print(
                    f"Estimated {engine} time for queued pages: {remaining * seconds / pages / 3600:.1f} worker-hours."
                )


def lock(name):
    f = (WORK / (name + ".lock")).open("a")
    fcntl.flock(f, fcntl.LOCK_EX | fcntl.LOCK_NB)
    return f


if __name__ == "__main__":
    op = sys.argv[1]
    if op == "check-one":
        pdf.TOOLS.mupdf_display_warnings(False)
        pdf.TOOLS.mupdf_display_errors(False)
        print(json.dumps(check_one(Path(sys.argv[2]))))
    elif op == "discover":
        with lock("discover"):
            discover(db())
    elif op == "status":
        status(db())
    elif op == "recheck-geometry":
        with lock("worker"), lock("discover"):
            print(recheck_geometry(db()))
