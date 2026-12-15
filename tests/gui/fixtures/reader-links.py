"""Create a three-page PDF with selectable passages and both kinds of link."""
import sys
from pathlib import Path

root = Path(__file__).resolve().parents[3]
sys.path.insert(0, str(next((root / "lib/Metadata/reader").glob("pypdf-*.whl"))))

from pypdf import PdfReader, PdfWriter
from pypdf.annotations import Link
from pypdf.generic import DecodedStreamObject, DictionaryObject, NameObject

output = Path(sys.argv[1]) / "Audit.pdf"
writer = PdfWriter()
font = DictionaryObject({
    NameObject("/Type"): NameObject("/Font"),
    NameObject("/Subtype"): NameObject("/Type1"),
    NameObject("/BaseFont"): NameObject("/Helvetica"),
})
pages = [
    ["Reader audit first page", "Jump to final page", "Visit example.org", "Select this ordinary passage."],
    ["Second page for bookmarks", "A searchable lighthouse stands here."],
    ["Final chapter destination", "This is the last page."],
]
for lines in pages:
    page = writer.add_blank_page(350, 550)
    page[NameObject("/Resources")] = DictionaryObject({
        NameObject("/Font"): DictionaryObject({NameObject("/F"): font}),
    })
    content = " T* ".join(f"({line}) Tj" for line in lines)
    stream = DecodedStreamObject()
    stream.set_data(f"BT /F 14 Tf 20 495 Td 26 TL {content} ET".encode())
    page[NameObject("/Contents")] = writer._add_object(stream)

writer.add_outline_item(title="Final chapter", page_number=2)
writer.add_annotation(0, Link(rect=(18, 466, 160, 484), target_page_index=2))
writer.add_annotation(0, Link(rect=(18, 439, 155, 458), url="https://example.org/"))
writer.write(output)
document = PdfReader(output)
assert len(document.outline) == 1 and len(document.pages[0]["/Annots"]) == 2
