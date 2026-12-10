"""Instrument the labelled throwaway site only. Redeploy Library before measuring another build."""
import argparse
import subprocess
from pathlib import Path

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument("container")
parser.add_argument("--advertise-fixture-ranges", action="store_true", help="Enable an opt-in header experiment limited to the synthetic PDFs")
args = parser.parse_args()
rt = args.container
docker = ["docker", "exec", rt]
label = subprocess.check_output(
    ["docker", "inspect", "-f", '{{index .Config.Labels "library.disposable"}}', rt], text=True,
).strip()
if label != "personal-lists":
    parser.error("Use a labelled disposable dev-lists instance")


def put(path, data):
    subprocess.run(["docker", "exec", "-i", rt, "sh", "-c", 'cat > "$1"', "sh", path],
                   input=data.encode(), check=True)


def insert(path, before, after):
    text = subprocess.check_output(docker + ["cat", path], text=True)
    if after in text:
        return
    if text.count(before) != 1:
        raise ValueError(f"Unknown instrumentation point in {path}")
    put(path, text.replace(before, after))


base = "/var/www/html/"
source = base + "custom_apps/library/lib/Reader/ReaderSource.php"
put("/tmp/library-large-reader-hook.php", Path(__file__).with_suffix(".php").read_text())
put("/usr/local/etc/php/conf.d/zz-library-large-reader.ini", "auto_prepend_file=/tmp/library-large-reader-hook.php\n")
opening = "$source = $file->fopen('rb');"
insert(source, opening, "largeReaderLog('source-open'); "+opening)
insert(source, "if ($opened) $zip->close();", """if ($opened) $zip->close();
            if ($temporary && is_file($temporary)) largeReaderLog('temp-copy', (int)filesize($temporary));""")
insert(base + "apps/dav/lib/Connector/Sabre/File.php", "\t\t\treturn $res;", """
            if (isset($_SERVER['HTTP_X_LIBRARY_LARGE_PROBE']) && str_contains($path,'LargeAtlas/') && str_ends_with($path,'.pdf')) {
                stream_filter_append($res, 'library.large.reader', STREAM_FILTER_READ);
            }
\t\t\treturn $res;""")
if args.advertise_fixture_ranges:
    put("/etc/apache2/conf-enabled/library-large-reader-fixture.conf", r'''<LocationMatch "^/remote.php/dav/files/library-smoke/LargeAtlas/(Text|Scanned)-[0-9]+\.pdf$">
    SetEnvIf X-Library-Large-Probe "^rangeab-" library_fixture_range
    Header set Accept-Ranges "bytes" env=library_fixture_range
</LocationMatch>
''')
subprocess.run(docker + ["apache2ctl", "-k", "graceful"], check=True)
