"""Run against the installed Library helper and synthetic archives in the disposable worker."""
import os
import struct
import subprocess
import sys
import tempfile
from pathlib import Path
from zlib import crc32

import rarfile

HELPER = "/var/www/html/custom_apps/library/lib/Metadata/reader/rar_comicinfo.py"
XML = b"<ComicInfo><Writer>Doe, Jane</Writer><Custom>preserved</Custom></ComicInfo>"


def run(action, source, xml, target, env=None):
    return subprocess.run([sys.executable, HELPER, action, source, xml, target, "134217728"],
                          env=env, capture_output=True).returncode


with tempfile.TemporaryDirectory() as work:
    folder = Path(work)
    xml, result = folder / "member.xml", folder / "result.cbr"
    for filename in ("/tmp/credit-fixture.cbr", "/tmp/credit-fixture5.cbr"):
        src = Path(filename)
        assert run("inspect", src, xml, result) == 0
        xml.write_bytes(XML)
        assert run("write", src, xml, result) == 0
        with rarfile.RarFile(src) as old, rarfile.RarFile(result) as new:
            assert old.namelist() == new.namelist()
            assert new.read("ComicInfo.xml") == XML
            a, b = old.getinfo("001.png"), new.getinfo("001.png")
            assert src.read_bytes()[a.header_offset:a.data_offset+a.compress_size] == result.read_bytes()[b.header_offset:b.data_offset+b.compress_size]
            assert old.read(a) == new.read(b)
    src = Path("/tmp/credit-fixture.cbr")
    with rarfile.RarFile(src) as archive:
        entry = archive.getinfo("ComicInfo.xml")
        source = src.read_bytes()
        empty = folder / "empty.cbr"
        empty.write_bytes(source[:entry.header_offset] + source[entry.data_offset+entry.compress_size:])
    assert run("inspect", empty, xml, result) == 0 and xml.read_bytes() == b"<ComicInfo/>"
    xml.write_bytes(XML)
    assert run("write", empty, xml, result) == 0
    with rarfile.RarFile(result) as archive:
        assert archive.namelist() == ["001.png", "ComicInfo.xml"] and archive.read("ComicInfo.xml") == XML

    assert run("inspect", src, xml, result, dict(os.environ, PATH=work)) == 3
    # A locked RAR and a signed/trailing payload both require an unsupported preview.
    locked = bytearray(source)
    locked[10] |= rarfile.RAR_MAIN_LOCK
    locked[7:9] = struct.pack("<H", crc32(locked[9:20]) & 0xffff)
    for data in (locked, source+b"signed trailer"):
        sample = folder / "unsupported.cbr"
        sample.write_bytes(data)
        assert run("inspect", sample, xml, result) != 0 and sample.read_bytes() == data

print("RAR member bytes, page order, missing XML, absent writer and unsupported variants verified")
