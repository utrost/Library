"""Generate two original, illustrated EPUBs for the disposable reader browser test."""
import argparse
import zipfile
from pathlib import Path

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument("output", type=Path)
parser.add_argument("--image-openings", action="store_true", help="Generate variants with a single illustration in the opening chapter")
args = parser.parse_args()
output = args.output
name = "Illustration" if args.image_openings else "Reader"
output.mkdir(parents=True, exist_ok=True)
png = Path(__file__).with_name("reader-bridge.png").read_bytes()
container = '<container xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="Book/package.opf" media-type="application/oebps-package+xml"/></rootfiles></container>'
for version in (2, 3):
    with zipfile.ZipFile(output / f"{name}-{version}.epub", "w") as archive:
        archive.writestr("mimetype", "application/epub+zip")
        archive.writestr("META-INF/container.xml", container)
        archive.writestr("Book/Art/cover.png", png)
        nav = '<item id="nav" href="contents.ncx" media-type="application/x-dtbncx+xml"/>' if version == 2 else '<item id="nav" href="contents.xhtml" properties="nav" media-type="application/xhtml+xml"/>'
        archive.writestr("Book/package.opf", f'''<package xmlns="http://www.idpf.org/2007/opf" version="{version}.0" unique-identifier="uid">
            <metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:identifier id="uid">test-{name.lower()}-{version}</dc:identifier><dc:title>{name} {version}</dc:title><dc:language>en</dc:language></metadata>
            <manifest>{nav}<item id="one" href="Text/one.xhtml" media-type="application/xhtml+xml"/><item id="two" href="Text/two.xhtml" media-type="application/xhtml+xml"/><item id="img" href="Art/cover.png" media-type="image/png"/></manifest>
            <spine toc="nav"><itemref idref="one"/><itemref idref="two"/></spine></package>''')
        pages = [("one", "Opening"), ("two", "The river")]
        if version == 2:
            points = ''.join(f'<navPoint><navLabel><text>{label}</text></navLabel><content src="Text/{key}.xhtml"/></navPoint>' for key, label in pages)
            archive.writestr("Book/contents.ncx", f'<ncx xmlns="http://www.daisy.org/z3986/2005/ncx/"><navMap>{points}</navMap></ncx>')
        else:
            links = ''.join(f'<li><a href="Text/{key}.xhtml">{label}</a></li>' for key, label in pages)
            archive.writestr("Book/contents.xhtml", f'<html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops"><body><nav epub:type="toc"><ol>{links}</ol></nav></body></html>')
        text = ''.join(f'<p>Passage {i}. The river turned beneath the old stone bridge.</p>' for i in range(120))
        long_passage = " ".join(f"Stone {n} marked a turning in the river." for n in range(220))
        text += f"<p>Long passage. {long_passage}</p><p>After the bend.</p>" + text.replace("Passage ", "Return ")
        for key, label in pages:
            body = ('<img alt="River illustration" src="../Art/cover.png"/><a href="two.xhtml#bridge">Cross the bridge</a>'
                    if key == "one" else f'<h2 id="bridge">Bridge</h2><p dir="rtl" lang="ar">النهر تحت الجسر</p>{text}')
            body = f'<h1>{label}</h1>{body}'
            if args.image_openings and key == "one":
                if version == 2:
                    body = '<img alt="River illustration" src="../Art/cover.png"/>'
                else:
                    body = ('<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink">'
                            '<title>River illustration</title><image xlink:href="../Art/cover.png"/></svg>')
            archive.writestr(f"Book/Text/{key}.xhtml", f'<html xmlns="http://www.w3.org/1999/xhtml"><head><title>{label}</title></head><body>{body}</body></html>')
