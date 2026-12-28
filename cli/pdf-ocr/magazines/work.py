from pathlib import Path
import contextlib, fcntl, hashlib, json, os, shutil, subprocess, time
from magazine_queue import ROOT, SSD, check_one, continue_changed, db, digest, lock, recheck_geometry, stamp
from pdf_ocr.paddle_backend import BackendUnavailable, engine_name, model
from pdf_ocr.cli import process


class SpaceLow(Exception):
    pass


def volume(p, needed):
    if not ROOT.is_dir() or ROOT.stat().st_dev != SSD.stat().st_dev or p.stat().st_dev != SSD.stat().st_dev:
        raise RuntimeError("Magazine SSD unavailable")
    if shutil.disk_usage(SSD).free < max(10 * 1024**3, 4 * needed + 1024**3):
        raise SpaceLow("Waiting for space on magazine SSD")


def stage(rel):
    return SSD / "staging" / hashlib.sha256(rel.encode()).hexdigest()


def fsync_dir(d):
    fd = os.open(d, os.O_RDONLY | os.O_DIRECTORY)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


def finish(con, r, p):
    rel = r["rel"]
    base = stage(rel)
    cand = base / "input.searchable.pdf"
    cmd = [
        "docker",
        "exec",
        "-i",
        "-u",
        "www-data",
        os.environ["LIBRARY_CONTAINER"],
        "php",
        "-d",
        "display_errors=stderr",
        "-r",
        Path(__file__).with_name("index.php").read_text().removeprefix("<?php"),
    ]
    helper = subprocess.Popen(
        cmd, stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True
    )
    try:
        helper.stdin.write(
            json.dumps(
                {
                    "rel": rel,
                    "user": os.environ["LIBRARY_USER"],
                    "mount": os.environ["MAGAZINE_MOUNT"],
                    "root": os.environ["MAGAZINE_CONTAINER_ROOT"],
                }
            )
            + "\n"
        )
        helper.stdin.flush()
        if helper.stdout.readline().strip() != "locked":
            raise RuntimeError("Unable to lock magazine in Nextcloud: " + helper.stderr.read()[-350:])
        with p.open("rb") as current:
            fcntl.flock(current, fcntl.LOCK_EX)
            s = stamp(p)
            sha = digest(p)
            if sha != r["after"]:
                if sha != r["before"] or s != r["stamp"]:
                    raise ValueError("Another edit changed the source before publication")
                if (
                    not cand.is_file()
                    or digest(cand) != r["after"]
                    or digest(Path(r["backup"])) != r["before"]
                ):
                    raise ValueError("Staged output or backup missing")
                if stamp(p) != s:
                    raise ValueError("Another edit changed the source during publication")
                os.replace(cand, p)
                fsync_dir(p.parent)
            con.execute("UPDATE jobs SET state='indexing' WHERE rel=?", (rel,))
            helper.stdin.write("index\n")
            helper.stdin.flush()
            if helper.stdout.readline().strip() != "indexed":
                raise RuntimeError(
                    "Nextcloud update or index read-back failed: " + helper.stderr.read()[-350:]
                )
            if digest(p) != r["after"]:
                raise ValueError("Live searchable PDF checksum differs")
            with con:
                con.execute("BEGIN IMMEDIATE")
                con.execute(
                    "INSERT OR IGNORE INTO receipts VALUES(?,?,?,?,?,?,?,?)",
                    (
                        rel,
                        r["before"],
                        r["after"],
                        r["backup"],
                        r["pages"],
                        r["recognized"],
                        r["seconds"],
                        int(time.time()),
                    ),
                )
                con.execute(
                    "UPDATE jobs SET state='done',detail='verified searchable PDF and Nextcloud index',stamp=?,size=?,retry_at=0 WHERE rel=?",
                    (stamp(p), p.stat().st_size, rel),
                )
    finally:
        with contextlib.suppress(BrokenPipeError):
            helper.stdin.close()
        try:
            helper.wait(timeout=45)
        except subprocess.TimeoutExpired:
            helper.kill()
            helper.wait()
        helper.stdout.close()
        helper.stderr.close()


def prepare(con, r, p):
    rel = r["rel"]
    base = stage(rel)
    src = base / "input.pdf"
    out = base / "input.searchable.pdf"
    if stamp(p) != r["stamp"]:
        continue_changed(con, r, p)
        return
    volume(p, r["size"])
    base.mkdir(mode=0o700, parents=True, exist_ok=True)
    for f in (src, out):
        f.unlink(missing_ok=True)
    try:
        shutil.copy2(p, src)
        if stamp(p) != r["stamp"]:
            continue_changed(con, r, p)
            return
        state, pages, msg = check_one(src)
        if state != "queued":
            con.execute("UPDATE jobs SET state=?,pages=?,detail=? WHERE rel=?", (state, pages, msg, rel))
            return
        before = digest(src)
        report = process(
            src, False, {"OCR_LANGUAGES": os.environ.get("OCR_LANGUAGES", "eng+deu")}, False, False, False
        )
        if report["status"] != "updated":
            con.execute(
                "UPDATE jobs SET state='no_words',detail=? WHERE rel=?",
                (report.get("reason", "No words found"), rel),
            )
            return
        if report["engine"] == "paddle":
            match = report["placement"]
            if not match["sampled"] or match["matched"] / match["sampled"] < 0.95:
                raise ValueError("Search highlight placement needs review")
        first = subprocess.run(
            ["pdftotext", "-q", str(out), "-"], stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=240
        )
        if (
            first.returncode
            or sum(bool(page.strip()) for page in first.stdout.split(b"\f")) < report["pages_with_words"]
        ):
            raise ValueError("Independent text extraction failed")
        old = p.stat()
        new = out.stat()
        if (new.st_uid, new.st_gid) != (old.st_uid, old.st_gid):
            os.chown(out, old.st_uid, old.st_gid)
        shutil.copystat(p, out)
        os.utime(out, ns=(old.st_atime_ns, max(time.time_ns(), (old.st_mtime_ns // 10**9 + 1) * 10**9)))
        with out.open("rb") as f:
            os.fsync(f.fileno())
        after = digest(out)
        backup = SSD / "originals" / before[:2] / (before + ".pdf")
        backup.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
        with src.open("rb") as f:
            os.fsync(f.fileno())
        try:
            os.link(src, backup)
        except FileExistsError:
            pass
        if digest(backup) != before:
            raise ValueError("Original backup checksum differs")
        fsync_dir(backup.parent)
        fsync_dir(base)
        with con:
            con.execute("BEGIN IMMEDIATE")
            if report["engine"] == "paddle":
                con.execute(
                    "INSERT OR IGNORE INTO paddle_pilot_outputs VALUES(?,?,?)",
                    (rel, after, report["wall_seconds"]),
                )
            con.execute(
                "UPDATE jobs SET state='publishing',before=?,after=?,backup=?,recognized=?,seconds=?,detail='validated staged PDF',tries=0,retry_at=0 WHERE rel=?",
                (
                    before,
                    after,
                    str(backup),
                    report["pages_with_words"],
                    report["wall_seconds"] if report["engine"] == "paddle" else report["ocr_seconds"],
                    rel,
                ),
            )
    finally:
        src.unlink(missing_ok=True)
        if con.execute("SELECT state FROM jobs WHERE rel=?", (rel,)).fetchone()[0] != "publishing":
            out.unlink(missing_ok=True)


def operation(con, rel):
    r = con.execute("SELECT * FROM jobs WHERE rel=?", (rel,)).fetchone()
    p = ROOT / rel
    try:
        if r["state"] == "running":
            prepare(con, r, p)
        r = con.execute("SELECT * FROM jobs WHERE rel=?", (rel,)).fetchone()
        if r["state"] in ("publishing", "indexing"):
            finish(con, r, p)
        if stage(rel).is_dir():
            with contextlib.suppress(OSError):
                stage(rel).rmdir()
    except BackendUnavailable:
        con.execute("UPDATE jobs SET state='queued' WHERE rel=? AND state='running'", (rel,))
        raise
    except SpaceLow as e:
        con.execute(
            "UPDATE jobs SET state='queued',retry_at=?,detail=? WHERE rel=?",
            (time.time() + 1800, str(e), rel),
        )
        return 75
    except Exception as e:
        r = con.execute("SELECT * FROM jobs WHERE rel=?", (rel,)).fetchone()
        msg = str(e)[-500:]
        if r["state"] in ("publishing", "indexing") and not isinstance(e, ValueError):
            con.execute(
                "UPDATE jobs SET detail=?,tries=tries+1,retry_at=? WHERE rel=?",
                (msg, time.time() + min(3600, 60 * 2 ** min(6, r["tries"])), rel),
            )
            return 75 if r["tries"] < 2 else 0
        con.execute("UPDATE jobs SET state='held',detail=? WHERE rel=?", (msg, rel))
    return 0


def loop():
    con = db()
    engine = engine_name({})
    if ROOT.stat().st_dev != SSD.stat().st_dev:
        raise RuntimeError("Magazine SSD unavailable")
    if engine == "paddle":
        recheck_geometry(con)
    # A stopped OCR child may leave an incomplete disposable candidate. No live write precedes publishing.
    con.execute("UPDATE jobs SET state='queued',detail='resuming interrupted OCR' WHERE state='running'")
    while True:
        r = con.execute(
            "SELECT * FROM jobs WHERE state IN ('queued','publishing','indexing') AND retry_at<=? ORDER BY CASE WHEN state='queued' THEN 1 ELSE 0 END,pages,size,rel LIMIT 1",
            (time.time(),),
        ).fetchone()
        if not r:
            return
        if r["state"] == "queued":
            if engine == "paddle":
                model(os.environ.get("OCR_MODEL_DIR", ""))
            changed = con.execute(
                "UPDATE jobs SET state='running',detail=? WHERE rel=? AND state='queued'",
                (f"{engine} OCR on a private copy", r["rel"]),
            )
            if not changed.rowcount:
                continue
        if operation(con, r["rel"]) == 75:
            return


if __name__ == "__main__":
    with lock("worker"):
        loop()
