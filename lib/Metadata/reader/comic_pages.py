"""Index a comic or send one literal member to stdout. Descriptor 3 is a locked source file."""
import base64
import collections
import json
import os
import re
import resource
import shutil
import stat
import subprocess
import sys
import zipfile

SOURCE = "/proc/self/fd/3"
MAX_ENTRY = 10 * 1024**2
MAX_LIST = 2 * 1024**2
MAX_SOLID = 32 * 1024**2
MAX_COUNT = 10000
MAX_TOTAL = 4 * 1024**3


class Limit(Exception):
    pass


def command(args, maximum):
    with subprocess.Popen(args, stdin=subprocess.DEVNULL, stdout=subprocess.PIPE,
                          stderr=subprocess.DEVNULL, pass_fds=(3,)) as proc:
        try:
            data = proc.stdout.read(maximum + 1)
            if len(data) > maximum:
                raise Limit()
            if proc.wait() != 0:
                raise ValueError("archive")
            return data
        finally:
            if proc.poll() is None:
                proc.kill()


def safe(name):
    return (0 < len(name.encode("utf-8")) <= 1024 and not re.search(r"[\x00-\x1f\x7f\\:*?\[\]]", name)
            and all(part not in ("", ".", "..") and not part.startswith(("-", "@")) for part in name.split("/")))


def natural(entry):
    return ([int(token) if token.isascii() and token.isdigit() else token.casefold()
             for token in re.split("([0-9]+)", entry["name"])], entry["name"])


def seven_command():
    for tool in ("7z", "7zz", "7za"):
        if shutil.which(tool):
            return tool
    raise FileNotFoundError("7zip")


def seven_headers():
    listing = command([seven_command(), "l", "-slt", "-sccUTF-8", "--", SOURCE], MAX_LIST)
    head, sep, body = listing.decode("utf-8", "strict").replace("\r\n", "\n").partition("\n----------\n")
    if not sep or "Type = 7z" not in head:
        raise ValueError("archive")
    solid = "\nSolid = +" in head
    for block in body.strip("\n").split("\n\n"):
        fields = {}
        for line in block.splitlines():
            key, delim, value = line.partition(" = ")
            if not delim or key in fields:
                raise ValueError("ambiguous listing")
            fields[key] = value
        name = fields["Path"]
        attr = fields.get("Attributes", "")
        excluded = (fields.get("Folder") == "+" or attr.startswith("D") or " l" in attr or
                    bool(fields.get("Symbolic Link") or fields.get("Hard Link")) or fields.get("Encrypted") == "+")
        group = fields.get("Block", "0") if solid else None
        yield name, int(fields["Size"]), not excluded, group


def headers(kind):
    if kind == "zip":
        with zipfile.ZipFile(SOURCE) as archive:
            for info in archive.infolist():
                mode = stat.S_IFMT(info.external_attr >> 16)
                regular = not info.is_dir() and not info.flag_bits & 1 and mode in (0, stat.S_IFREG)
                yield info.filename, info.file_size, regular, None
    elif kind == "rar":
        import rarfile
        count = 0

        def check(_):
            nonlocal count
            count += 1
            if count > MAX_COUNT:
                raise Limit()

        with rarfile.RarFile(SOURCE, errors="strict", part_only=True, info_callback=check) as archive:
            if archive.needs_password() or len(archive.volumelist()) > 1:
                raise ValueError("protected or split")
            solid = archive.is_solid()
            for info in archive.infolist():
                regular = info.is_file() and not info.is_symlink() and not info.file_redir
                regular = regular and not info.flags & (rarfile.RAR_FILE_SPLIT_BEFORE | rarfile.RAR_FILE_SPLIT_AFTER)
                yield info.filename, info.file_size, regular, "rar" if solid else None
    else:
        yield from seven_headers()


def index(kind, source_size):
    names = collections.Counter()
    blocks = collections.Counter()
    pages = []
    total = name_bytes = 0
    for count, (name, size, regular, block) in enumerate(headers(kind), 1):
        name_bytes += len(name.encode("utf-8"))
        total += size
        if count > MAX_COUNT or name_bytes > MAX_LIST or size < 0 or total > min(MAX_TOTAL, 200 * source_size):
            raise Limit()
        if block is not None:
            blocks[block] += size
        names[name] += 1
        if not regular or not safe(name) or not name.lower().endswith((".jpg", ".jpeg", ".png", ".webp")):
            continue
        pages.append({"name": name, "size": size, "block": block})
    result = []
    for page in sorted(pages, key=natural):
        block = page.pop("block")
        if names[page["name"]] != 1:
            continue
        if page["size"] < 1 or page["size"] > MAX_ENTRY:
            page["skip"] = "page-size"
        elif block is not None and blocks[block] > MAX_SOLID:
            page["skip"] = "solid-block"
        result.append(page)
    return {"kind": kind, "pages": result}


def extract(kind, member):
    name, size = member["name"], member["size"]
    if not safe(name) or member.get("skip") or not 0 < size <= MAX_ENTRY:
        raise Limit()
    if kind == "zip":
        with zipfile.ZipFile(SOURCE) as archive, archive.open(name) as part:
            data = part.read(size + 1)
    elif kind == "rar":
        data = command(["unrar", "p", "-inul", "-p-", SOURCE, name], size)
    else:
        data = command([seven_command(), "x", "-so", "-spd", "-ssc", "--", SOURCE, name], size)
    if len(data) != size:
        raise ValueError("incomplete")
    return data


def main():
    resource.setrlimit(resource.RLIMIT_AS, (384 << 20, 384 << 20))
    resource.setrlimit(resource.RLIMIT_CPU, (7, 7))
    resource.setrlimit(resource.RLIMIT_FSIZE, (0, 0))
    st = os.fstat(3)
    if not stat.S_ISREG(st.st_mode) or not 0 < st.st_size <= 2**31:
        raise Limit()
    sig = os.pread(3, 8, 0)
    if sig.startswith(b"PK\x03\x04"):
        kind = "zip"
    elif sig.startswith(b"Rar!\x1a\x07"):
        kind = "rar"
    elif sig.startswith(b"7z\xbc\xaf\x27\x1c"):
        kind = "7z"
    else:
        raise ValueError("unsupported")
    if len(sys.argv) == 1:
        data = json.dumps(index(kind, st.st_size), ensure_ascii=False, separators=(",", ":")).encode()
        if len(data) > MAX_LIST:
            raise Limit()
    else:
        data = extract(kind, json.loads(base64.b64decode(sys.argv[1])))
    sys.stdout.buffer.write(data)


if __name__ == "__main__":
    try:
        main()
    except (Limit, MemoryError):
        sys.exit(3)
    except (FileNotFoundError, ImportError):
        sys.exit(4)
    except Exception:
        sys.exit(2)
