#!/usr/bin/env python3
"""Generate and validate the metadata of a Connector release package."""
import argparse
import hashlib
import io
import json
from pathlib import Path
import re
from urllib.error import HTTPError, URLError
from urllib.parse import urlsplit
from urllib.request import HTTPRedirectHandler, ProxyHandler, Request, build_opener
import zipfile


REPOSITORY = "https://github.com/camera-obscura-gmbh/CMSManager-Connector-WordPress"
FEED = "update.json"


def build_metadata(package, version, url, digest):
    with zipfile.ZipFile(io.BytesIO(package)) as archive:
        source = archive.read("cmsmanager-connector/cmsmanager-connector.php").decode()
        changelog = archive.read("cmsmanager-connector/CHANGELOG.md").decode()
    sections = re.split(r"^## ", changelog, flags=re.M)[1:6]
    if not sections or sections[0].split()[:1] != [version]:
        raise ValueError("The changelog must start with the packaged version")
    headers = dict(re.findall(
        r"^ \* (Version|Requires at least|Requires PHP|Tested up to|Update URI): ([^\r\n]+)$",
        source, re.M,
    ))
    if headers["Version"] != version or f"const VERSION = '{version}';" not in source:
        raise ValueError("The installed WordPress version and package name differ")
    if headers["Update URI"] != REPOSITORY:
        raise ValueError("Unexpected WordPress Update URI in the ZIP")
    metadata = {
        "schema": 1, "version": version, "package": url, "sha256": digest,
        "requires": headers["Requires at least"], "requires_php": headers["Requires PHP"],
        "tested": headers["Tested up to"],
        "changelog": "".join("## " + section for section in sections).strip(),
    }
    feed = (json.dumps(metadata, indent=2, ensure_ascii=False) + "\n").encode("utf-8")
    if len(feed) > 16 * 1024:
        raise ValueError("Shorten the changelog to fit the 16 KiB update feed limit")
    return feed


class ReleaseRedirects(HTTPRedirectHandler):
    max_redirections = 2
    max_repeats = 1

    def __init__(self, release_url):
        self.release_url = release_url

    def redirect_request(self, req, fp, code, msg, headers, newurl):
        target = urlsplit(newurl)
        asset = (
            target.scheme == "https"
            and target.netloc == "release-assets.githubusercontent.com"
            and target.path.startswith("/github-production-release-asset/")
            and not target.fragment
        )
        if newurl != self.release_url and not asset:
            raise ValueError("Unexpected GitHub release redirect")
        return super().redirect_request(req, fp, code, msg, headers, newurl)


def verify_download(url, expected, release_url):
    opener = build_opener(ProxyHandler({}), ReleaseRedirects(release_url))
    request = Request(url, headers={"Accept": "application/octet-stream"})
    try:
        with opener.open(request, timeout=10) as response:
            if response.status != 200 or response.read(len(expected) + 1) != expected:
                raise ValueError("Published file does not match the tested artifact")
    except HTTPError as exc:
        raise ValueError(f"GitHub release download returned HTTP {exc.code}") from None
    except URLError:
        raise ValueError("GitHub release download failed") from None


def verify_or_write(directory, tag, published):
    archives = sorted(directory.glob("cmsmanager-wordpress-*.zip"))
    if len(archives) != 1:
        raise ValueError("Expected exactly one Connector ZIP")
    archive, = archives
    match = re.fullmatch(r"cmsmanager-wordpress-([0-9]+\.[0-9]+\.[0-9]+)\.zip", archive.name)
    if not match:
        raise ValueError("Expected a stable three-part package version")
    version = match[1]
    if tag is not None and tag != f"v{version}":
        raise ValueError("The tag and package version differ")
    url = f"{REPOSITORY}/releases/download/v{version}/{archive.name}"
    package = archive.read_bytes()
    digest = hashlib.sha256(package).hexdigest()
    metadata = build_metadata(package, version, url, digest)
    files = {FEED: metadata, "SHA256SUMS": f"{digest}  {archive.name}\n".encode("ascii")}
    for name, expected in files.items():
        path = directory / name
        if tag is None:
            path.write_bytes(expected)
        elif path.read_bytes() != expected:
            raise ValueError(f"{name} does not match the reviewed ZIP, version or release URL")
    if published:
        versioned_feed = f"{REPOSITORY}/releases/download/{tag}/{FEED}"
        verify_download(f"{REPOSITORY}/releases/latest/download/{FEED}", metadata, versioned_feed)
        verify_download(url, package, url)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("directory", type=Path)
    parser.add_argument("--verify-tag", help="Validate the packaged release for this tag")
    parser.add_argument("--published", action="store_true", help="Also compare the public feed and ZIP")
    args = parser.parse_args()
    if args.published and not args.verify_tag:
        parser.error("--published requires --verify-tag")
    try:
        verify_or_write(args.directory, args.verify_tag, args.published)
    except (OSError, ValueError, KeyError, zipfile.BadZipFile) as exc:
        parser.exit(1, f"Release validation failed: {exc}\n")


if __name__ == "__main__":
    main()
