"""Instrument one labelled disposable Nextcloud for the reader resource benchmark."""
import argparse
import os
from pathlib import Path
import secrets
import subprocess

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument("container")
parser.add_argument("output", type=Path)
args = parser.parse_args()
label = subprocess.check_output(["docker","inspect","--format",'{{index .Config.Labels "library.disposable"}}',args.container],text=True).strip()
if label != "personal-lists":
    raise SystemExit("A dev-lists-instance.sh disposable container is required")
args.output.mkdir(mode=0o700,parents=True,exist_ok=True)
root = "/var/www/html/custom_apps/library/"

def put(path, content):
    subprocess.run(["docker","exec","-i","-u","www-data",args.container,"sh","-c",'cat > "$1" && chmod 0600 "$1"',"sh",path],input=content,check=True)

def instrument(name, before, after):
    path = root + name
    source = subprocess.check_output(["docker","exec",args.container,"cat",path]).decode()
    if after in source:
        return
    if source.count(before) != 1:
        raise SystemExit("Instrumentation point changed: "+name)
    put(path,source.replace(before,after).encode())

key = secrets.token_hex(24)
key_file = args.output / "profiler-key"
with os.fdopen(os.open(key_file,os.O_WRONLY|os.O_CREAT|os.O_TRUNC,0o600),"w") as stream:
    stream.write(key)
put("/tmp/library-performance-secret",key.encode())
put("/tmp/library-performance-sql-profiler.php",Path("scripts/performance/sql-profiler.php").read_bytes())
hook = Path("scripts/performance/http-hook.php").read_text().replace("'peakMemoryBytes'=>",
    "'route'=>basename(parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH)), 'zipEntryBytes'=>$GLOBALS['syntheticZipBytes']??0, 'sourceStreams'=>$GLOBALS['syntheticStreams']??0, 'peakMemoryBytes'=>").replace(
    "$logger->summary($connection,true)","$logger->summary($connection,str_ends_with($id,'-plan'))")
put("/tmp/library-performance-http-hook.php",hook.encode())
instrument("lib/AppInfo/Application.php","void {}","void { require '/tmp/library-performance-http-hook.php'; }")
read = "$this->archives->readZipEntryBounded($this->zip, $path, $limit,$this->deadline)"
instrument("lib/Service/EpubResources.php","return "+read+";",
    "$bytes="+read+"; $GLOBALS['syntheticZipBytes']=($GLOBALS['syntheticZipBytes']??0)+strlen($bytes??''); return $bytes;")
opening = "$source = $file->fopen('rb');"
instrument("lib/Reader/ReaderSource.php",opening,"$GLOBALS['syntheticStreams']=($GLOBALS['syntheticStreams']??0)+1; "+opening)
subprocess.run(["docker","exec",args.container,"apache2ctl","-k","graceful"],check=True)
