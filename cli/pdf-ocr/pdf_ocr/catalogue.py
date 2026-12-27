"""Save extracted contents using the local Nextcloud Library installation."""
import json
from pathlib import Path, PurePosixPath
import re
import subprocess


class Catalogue:
    def __init__(self, config, cloud_path, local_path):
        self.container = config.get("LIBRARY_CONTAINER", "")
        self.user = config.get("LIBRARY_USER", "")
        if not re.fullmatch(r"[a-zA-Z0-9][a-zA-Z0-9_.-]*", self.container) or not self.user:
            raise ValueError("Set LIBRARY_CONTAINER and LIBRARY_USER in the private .env")
        if not cloud_path.startswith("/") or ".." in cloud_path.split("/"):
            raise ValueError("Supply the absolute Nextcloud Files path including the mount name")
        self.base = PurePosixPath(cloud_path)
        self.local = local_path

    def save(self, source, digest, description):
        remote = self.base if source == self.local else self.base / source.relative_to(self.local)
        code = Path(__file__).with_name("catalogue.php").read_text().removeprefix("<?php")
        data = {"user": self.user, "path": str(remote), "sha256": digest, "description": description}
        result = subprocess.run(["docker", "exec", "-i", "--user", "www-data", "--workdir", "/var/www/html",
                                 self.container, "php", "-r", code], input=json.dumps(data),
                                capture_output=True, text=True, timeout=300)
        if result.returncode:
            raise ValueError(result.stderr.strip() or "Library catalogue save failed")
        return json.loads(result.stdout)
