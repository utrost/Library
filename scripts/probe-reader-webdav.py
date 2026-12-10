"""Rehearse read-only transport on synthetic data. Requires a disposable lists instance."""
import hashlib
import http.client
import os
import secrets
import subprocess
from base64 import b64encode
from urllib.parse import urlsplit
from xml.etree import ElementTree

container = os.environ["LIBRARY_LISTS_CONTAINER"]
origin = urlsplit(os.environ["PW_BASE_URL"])
if origin.scheme != "http" or origin.hostname != "127.0.0.1" or not origin.port:
    raise SystemExit("Use the explicit loopback address of a disposable test instance")
label = subprocess.check_output(
    ["docker", "inspect", "--format", '{{index .Config.Labels "library.disposable"}}', container],
    text=True,
).strip()
if label != "personal-lists":
    raise SystemExit("Expected a labelled disposable instance")

user = "library-dav-fixture-" + secrets.token_hex(6)
password = secrets.token_urlsafe(24)
base = "/remote.php/dav/files/" + user + "/"
headers = {"Authorization": "Basic " + b64encode((user + ":" + password).encode()).decode()}
fixtures = {
    "device-a/place.bin": b"synthetic unknown locator v1",
    "device-b/place.bin": b"synthetic unknown locator v2",
    "device-b/incomplete.bin": b"\x00\xff\x01",
}
max_bytes = 16384


def request(method, path, body=None, extra=None):
    connection = http.client.HTTPConnection(origin.hostname, origin.port, timeout=10)
    try:
        connection.request(method, base + path, body=body, headers={**headers, **(extra or {})})
        response = connection.getresponse()
        data = response.read(max_bytes + 1)
        if len(data) > max_bytes:
            raise ValueError("Fixture response exceeds the inspection limit")
        return response.status, data, response.getheader("ETag")
    finally:
        connection.close()


def snapshot():
    manifest = {}
    for folder in ("device-a", "device-b"):
        path = "Sync fixture/" + folder
        path = path.replace(" ", "%20")
        status, listing, _ = request("PROPFIND", path + "/", extra={"Depth": "1"})
        assert status == 207
        entries = ElementTree.fromstring(listing).findall("{DAV:}response")
        assert len(entries) <= 4
        for key in fixtures:
            if key.startswith(folder + "/"):
                status, content, tag = request("GET", "Sync%20fixture/" + key)
                assert status == 200 and tag
                manifest[key] = (tag, hashlib.sha256(content).hexdigest())
    return manifest


occ = ["docker", "exec", "-u", "www-data"]
subprocess.run(occ + ["-e", "OC_PASS", container, "php", "occ", "user:add", "--password-from-env", user],
               env={**os.environ, "OC_PASS": password}, check=True, stdout=subprocess.DEVNULL)
try:
    for folder in ("Sync%20fixture", "Sync%20fixture/device-a", "Sync%20fixture/device-b"):
        assert request("MKCOL", folder)[0] == 201
    for name, value in fixtures.items():
        assert request("PUT", "Sync%20fixture/" + name, value)[0] == 201
    before = snapshot()
    assert before == snapshot()
    for name, value in fixtures.items():
        assert before[name][1] == hashlib.sha256(value).hexdigest()
    # Simulate another device returning online and replacing its own state.
    path = "Sync%20fixture/device-b/place.bin"
    assert request("PUT", path, b"synthetic later offline state")[0] in (201, 204)
    assert request("GET", path, extra={"If-Match": before["device-b/place.bin"][0]})[0] == 412
    after = snapshot()
    assert after["device-a/place.bin"] == before["device-a/place.bin"]
    assert after["device-b/place.bin"] != before["device-b/place.bin"]
    assert after == snapshot()
    print("DAV transport passed: bounded listings and reads, duplicate names, opaque bytes, stale ETag, unchanged readbacks.")
finally:
    subprocess.run(occ + [container, "php", "occ", "user:delete", user], check=True, stdout=subprocess.DEVNULL)
