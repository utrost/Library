import re
from pathlib import Path
from xml.etree import ElementTree

from release_metadata import CURRENT_VERSION, STABLE_VERSION

ROOT = Path(__file__).resolve().parents[1]


def link_targets(document):
    return {link.partition("#")[0] for link in re.findall(r"\[[^\]]+\]\(([^)]+)\)", document)}


def test_roadmaps_remain_discoverable():
    for source, target in [("README.md", "docs/post-v0.1-roadmap.md"), ("docs/roadmap.md", "post-v0.1-roadmap.md")]:
        assert target in link_targets((ROOT / source).read_text())


def test_release_record_links_and_version():
    handbook = (ROOT / "docs/human-test-handbook.md").read_text()
    targets = link_targets(handbook)
    assert f"https://github.com/utrost/Library/releases/tag/v{STABLE_VERSION}" in targets
    assert {"release-verification.md", "human-test-handbook-v0.1-archive.md"} <= targets
    assert ElementTree.parse(ROOT / "appinfo/info.xml").findtext("version") == CURRENT_VERSION


def test_handbook_has_one_result_per_ordered_case():
    handbook = (ROOT / "docs/human-test-handbook.md").read_text()
    cases = re.findall(r"^###\s+(H03-\d+)\b", handbook, re.M)
    results = re.findall(r"^\|\s*(H03-\d+)\s*\|", handbook, re.M)
    assert cases == [f"H03-{i:02d}" for i in range(1, 27)]
    assert results == cases
