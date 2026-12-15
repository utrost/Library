"""Create ten original, redistributable PDF fixtures for a local desktop OCR pilot."""
import argparse
import io
import sys
import zipfile
from pathlib import Path

import cairo
from PIL import Image, ImageDraw, ImageFont

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(next((ROOT / "lib/Metadata/reader").glob("pypdf-*.whl"))))
from pypdf import PdfReader, PdfWriter
from pypdf.annotations import Text
from pypdf.generic import DecodedStreamObject, NameObject

CASES = ["digital-control", "english-scan", "german-scan", "bilingual", "mixed-pages",
         "bad-text-layer", "columns-footnotes", "enriched-scan", "illustrations", "sparse-divider"]
FONT = "/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf"


def make_case(out, case):
    buf = io.BytesIO()
    surface = cairo.PDFSurface(buf, 595, 842)
    ctx = cairo.Context(surface)
    for page in range(1, 4):
        lines = ["The orchard keeper marked seven silver gates.", "A footnote names the river and the old bridge."]
        if case in {"german-scan", "bilingual"}:
            lines[0] = "Über sieben Brücken führt der Weg zum Obstgarten."
        if case == "german-scan":
            lines[1] = "Am Fluss stehen Kirschbäume vor der alten Mühle."
        lines = [f"Library OCR pilot {page}", *lines]
        if case == "digital-control" or case == "mixed-pages" and page == 1:
            ctx.set_font_size(15)
            for i, line in enumerate(lines):
                ctx.move_to(36, 90 + 28 * i)
                ctx.show_text(line)
        else:
            image = Image.new("RGB", (1190, 1684), "white")
            draw = ImageDraw.Draw(image)
            font = ImageFont.truetype(FONT, 30)
            if case == "illustrations":
                draw.ellipse((250, 350, 750, 850), fill="green")
            elif case == "sparse-divider":
                draw.text((120, 420), "III", font=font, fill="black")
            elif case == "columns-footnotes":
                for k, x in enumerate([60, 620]):
                    for y in range(4):
                        draw.text((x,160+y*60),f"Column {k+1}, passage {y+1}",font=font,fill="black")
                draw.text((60,990),"1. See the silver gates.",font=font,fill="black")
            else:
                for i, line in enumerate(lines):
                    draw.text((65,150+68*i),line,font=font,fill="black")
            png = io.BytesIO()
            image.save(png, "PNG")
            png.seek(0)
            if case == "bad-text-layer":
                ctx.set_font_size(14)
                ctx.move_to(40,130)
                ctx.show_text("(cid:51)(cid:52)(cid:53)(cid:54)")
            ctx.save()
            ctx.scale(.5,.5)
            ctx.set_source_surface(cairo.ImageSurface.create_from_png(png))
            ctx.paint()
            ctx.restore()
            ctx.set_source_rgb(0,0,0)
        ctx.show_page()
    surface.finish()
    writer = PdfWriter(clone_from=PdfReader(buf))
    writer.add_metadata({"/Title": case, "/Author": "Library pilot"})
    if case == "enriched-scan":
        writer.add_outline_item("Pilot chapter",0)
        writer.add_annotation(0,Text(rect=(40,40,55,55),text="Pilot note"))
        stream = DecodedStreamObject()
        stream.set_data(b'<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description rdf:about="" xmlns:e="urn:ebook-sorter:metadata:" xmlns:dc="http://purl.org/dc/elements/1.1/"><e:bibliography>{"dewey_decimal_class":["401"],"lc_classifications":["P132"]}</e:bibliography><dc:identifier>urn:isbn:9780262134989</dc:identifier></rdf:Description></rdf:RDF></x:xmpmeta>')
        stream.update({NameObject("/Type"): NameObject("/Metadata"),NameObject("/Subtype"):NameObject("/XML")})
        writer.root_object[NameObject("/Metadata")] = writer._add_object(stream)
    writer.write(out / (case+".pdf"))


def make_review_cases(folder):
    review = folder / "review"
    review.mkdir()
    # Same bibliographic fields and physical pages, now with searchable text.
    scanned = PdfReader(folder / "english-scan.pdf")
    searchable = PdfWriter(clone_from=folder / "digital-control.pdf")
    searchable.add_metadata(scanned.metadata)
    searchable.write(review / "searchable.pdf")
    original = folder / "enriched-scan.pdf"

    def variant(name, info_value, xmp_value, *, malformed=False):
        writer = PdfWriter(clone_from=original)
        writer.add_metadata({"/FixtureLabel": info_value})
        stream = writer.root_object["/Metadata"]
        packet = stream.get_data()
        stream.set_data(b"<unclosed-xmp" if malformed else packet.replace(
            b"</rdf:Description>",
            b"<e:fixture_label>" + xmp_value + b"</e:fixture_label></rdf:Description>",
        ))
        writer.write(review / f"{name}.pdf")

    variant("source", "Original Info value", b"Original XMP value")
    variant("info-changed", "New Info value", b"Original XMP value")
    variant("xmp-changed", "Original Info value", b"New XMP value")
    variant("incomplete-xmp", "Original Info value", b"", malformed=True)

    writer = PdfWriter()
    writer.append(original, pages=(0, 2), import_outline=False)
    writer.write(review / "short.pdf")


if __name__ == "__main__":
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument("destination",type=Path)
    parser.add_argument("--review-fixtures", action="store_true", help="Also generate synthetic OCR comparison cases")
    args = parser.parse_args()
    folder=args.destination
    folder.mkdir(parents=True,exist_ok=False)
    for case in CASES:
        make_case(folder,case)
    with zipfile.ZipFile(folder.with_suffix(".zip"),"x",zipfile.ZIP_DEFLATED) as archive:
        for path in sorted(folder.glob("*.pdf")):
            archive.write(path,folder.name+"/"+path.name)
    if args.review_fixtures:
        make_review_cases(folder)
