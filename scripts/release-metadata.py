#!/usr/bin/env python3
"""Build the release metadata for an already built ZIP."""
import hashlib
import json
from pathlib import Path
import re
import sys
import xml.etree.ElementTree as ET

ROOT = Path(__file__).resolve().parents[1]
GITHUB = "https://github.com/camera-obscura-gmbh/CMSManager-Connector-WordPress"
CMS = "wordpress"


def build_metadata(output):
    archive, = output.glob(f"cmsmanager-{CMS}-*.zip")
    version = archive.stem.rsplit("-", 1)[-1]
    if not re.fullmatch(r"[0-9]+\.[0-9]+\.[0-9]+", version):
        raise SystemExit("Expected a stable three-part version")
    package = f"{GITHUB}/releases/download/v{version}/{archive.name}"
    digest = hashlib.sha256(archive.read_bytes()).hexdigest()
    (output / "SHA256SUMS").write_text(f"{digest}  {archive.name}\n", encoding="ascii")
    if CMS == "wordpress":
        source = (ROOT / "cmsmanager-connector" / "cmsmanager-connector.php").read_text(encoding="utf-8")
        headers = dict(re.findall(r"^ \* (Version|Requires at least|Requires PHP|Tested up to): ([^\r\n]+)$", source, re.M))
        if headers["Version"] != version:
            raise SystemExit("The WordPress version and package name differ")
        metadata = {
            "schema": 1, "version": version, "package": package, "sha256": digest,
            "requires": headers["Requires at least"], "requires_php": headers["Requires PHP"],
            "tested": headers["Tested up to"],
        }
        (output / "update.json").write_text(json.dumps(metadata, indent=2) + "\n", encoding="ascii")
    else:
        manifest = ET.parse(ROOT / "pkg_cmsmanager.xml").getroot()
        if manifest.findtext("version") != version or manifest.findtext("updateservers/server") != f"{GITHUB}/releases/latest/download/updates.xml":
            raise SystemExit("The Joomla manifest and release metadata differ")
        updates = ET.Element("updates")
        for cms_version, php in (("5.4", "8.1"), ("6.2", "8.3")):
            item = ET.SubElement(updates, "update")
            fields = {
                "name": "CMSManager Connector", "description": "Read-only CMS and extension inventory",
                "element": "pkg_cmsmanager", "type": "package", "version": version,
                "client": "site", "php_minimum": php, "sha256": digest,
            }
            for key, value in fields.items():
                ET.SubElement(item, key).text = value
            downloads = ET.SubElement(item, "downloads")
            ET.SubElement(downloads, "downloadurl", type="full", format="zip").text = package
            ET.SubElement(item, "targetplatform", name="joomla", version=rf"^{re.escape(cms_version)}(?:\.|$)")
        ET.indent(updates)
        ET.ElementTree(updates).write(output / "updates.xml", encoding="utf-8", xml_declaration=True)


if __name__ == "__main__":
    build_metadata(Path(sys.argv[1]))
